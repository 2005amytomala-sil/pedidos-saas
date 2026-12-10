<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductIsolationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_each_restaurant_lists_only_its_products_across_sequential_requests(): void
    {
        $restaurantA = $this->createRestaurant('La Perla', 'la-perla-test', 'Ceviche');
        $restaurantB = $this->createRestaurant('Don Mario', 'don-mario-test', 'Pizza', UserRole::Empleado);

        $this->withToken(auth('api')->login($restaurantA['user']))
            ->getJson('/api/products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Ceviche')
            ->assertJsonPath('data.0.image_url', null);

        $this->withToken(auth('api')->login($restaurantB['user']))
            ->getJson('/api/products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Pizza')
            ->assertJsonPath('data.0.image_url', null);

        $this->withToken(auth('api')->login($restaurantB['user']))
            ->getJson('/api/products/'.$restaurantB['product']->id)
            ->assertOk()
            ->assertJsonPath('data.name', 'Pizza');

        $this->withToken(auth('api')->login($restaurantA['user']))
            ->getJson('/api/products/'.$restaurantA['product']->id)
            ->assertOk()
            ->assertJsonPath('data.name', 'Ceviche');
    }

    public function test_route_model_binding_hides_another_restaurants_product_with_404(): void
    {
        $restaurantA = $this->createRestaurant('La Perla', 'la-perla-cross', 'Ceviche');
        $restaurantB = $this->createRestaurant('Don Mario', 'don-mario-cross', 'Pizza');

        $this->withToken(auth('api')->login($restaurantA['user']))
            ->getJson('/api/products/'.$restaurantB['product']->id)
            ->assertNotFound();
    }

    public function test_employee_cannot_create_a_product(): void
    {
        $restaurant = $this->createRestaurant('La Perla', 'la-perla-employee', 'Ceviche', UserRole::Empleado);

        $this->withToken(auth('api')->login($restaurant['user']))
            ->postJson('/api/products', [
                'name' => 'Producto no permitido',
                'price' => 5.00,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('products', ['name' => 'Producto no permitido']);
    }

    public function test_admin_product_creation_validates_a_positive_price(): void
    {
        $restaurant = $this->createRestaurant('La Perla', 'la-perla-validation', 'Ceviche');

        $this->withToken(auth('api')->login($restaurant['user']))
            ->postJson('/api/products', ['name' => 'Precio inválido', 'price' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['price', 'category']);

        $this->assertDatabaseMissing('products', ['name' => 'Precio inválido']);
    }

    public function test_product_creation_ignores_a_forged_tenant_id_and_uses_the_authenticated_tenant(): void
    {
        $restaurantA = $this->createRestaurant('La Perla', 'la-perla-create', 'Ceviche');
        $restaurantB = $this->createRestaurant('Don Mario', 'don-mario-create', 'Pizza');

        $this->withToken(auth('api')->login($restaurantA['user']))
            ->postJson('/api/products', [
                'name' => 'Producto de La Perla',
                'category' => 'Entradas',
                'description' => 'Descripción de prueba',
                'price' => 7.50,
                'tenant_id' => $restaurantB['tenant']->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Producto de La Perla')
            ->assertJsonPath('data.category', 'Entradas');

        $this->assertDatabaseHas('products', [
            'name' => 'Producto de La Perla',
            'tenant_id' => $restaurantA['tenant']->id,
        ]);
        $this->assertDatabaseMissing('products', [
            'name' => 'Producto de La Perla',
            'tenant_id' => $restaurantB['tenant']->id,
        ]);
    }

    public function test_product_queries_without_tenant_context_return_no_rows(): void
    {
        $this->createRestaurant('La Perla', 'la-perla-no-context', 'Ceviche');
        $this->createRestaurant('Don Mario', 'don-mario-no-context', 'Pizza');

        $this->assertSame(0, Product::query()->count());
    }

    public function test_token_with_a_tenant_id_that_differs_from_the_user_returns_401(): void
    {
        $restaurantA = $this->createRestaurant('La Perla', 'la-perla-claim', 'Ceviche');
        $restaurantB = $this->createRestaurant('Don Mario', 'don-mario-claim', 'Pizza');
        $token = auth('api')->claims(['tenant_id' => $restaurantB['tenant']->id])
            ->login($restaurantA['user']);

        $this->withToken($token)->getJson('/api/products')->assertUnauthorized();
    }

    public function test_role_middleware_uses_the_current_database_role_not_the_token_claim(): void
    {
        $restaurant = $this->createRestaurant('La Perla', 'la-perla-current-role', 'Ceviche', UserRole::Empleado);
        $token = auth('api')->login($restaurant['user']);

        DB::table('users')->where('id', $restaurant['user']->id)->update(['role' => UserRole::Admin->value]);
        Auth::forgetGuards();

        $this->withToken($token)
            ->postJson('/api/products', ['name' => 'Producto actualizado', 'category' => 'Entradas', 'price' => 8.25])
            ->assertCreated();

        $this->assertDatabaseHas('products', [
            'name' => 'Producto actualizado',
            'tenant_id' => $restaurant['tenant']->id,
        ]);
    }

    public function test_demo_seeder_remains_idempotent_without_request_tenant_context(): void
    {
        $this->seed();
        $this->seed();

        $this->assertDatabaseCount('tenants', 2);
        $this->assertDatabaseCount('products', 8);
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('order_items', 4);
        $this->assertSame(0, Product::query()->count());
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
    }

    /**
     * @return array{tenant: Tenant, user: User, product: Product}
     */
    private function createRestaurant(
        string $name,
        string $slug,
        string $productName,
        UserRole $role = UserRole::Admin,
    ): array {
        $tenant = Tenant::create(['name' => $name, 'slug' => $slug]);
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => $role,
        ]);
        $product = Product::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $tenant->id,
            'name' => $productName,
            'description' => 'Producto de prueba',
            'price' => '6.50',
            'available' => true,
        ]);

        return compact('tenant', 'user', 'product');
    }
}
