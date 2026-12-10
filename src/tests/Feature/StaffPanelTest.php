<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\Product;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class StaffPanelTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function employee(): array
    {
        $tenant = Tenant::create(['name' => 'Don Mario', 'slug' => 'don-mario', 'primary_color' => '#C2410C', 'background_color' => '#FFF7ED', 'surface_color' => '#FFFFFF', 'text_color' => '#292016']);
        $user = User::create(['tenant_id' => $tenant->id, 'name' => 'Empleado Demo', 'email' => 'empleado@don-mario.test', 'password' => 'password', 'role' => UserRole::Empleado]);

        return [$tenant, $user];
    }

    public function test_staff_pages_render_without_tenant_information_in_the_url(): void
    {
        $this->withoutVite();

        $this->get('/panel/login')
            ->assertOk()
            ->assertViewIs('panel.login')
            ->assertSee('Inicia sesión')
            ->assertSee('type="password"', false);

        $this->get('/panel')
            ->assertOk()
            ->assertViewIs('panel.index')
            ->assertSee('staffPanel()', false)
            ->assertSee('Productos', false)
            ->assertSee('x-if="isAdmin"', false)
            ->assertSee('Categoría', false)
            ->assertDontSee('x-html', false);
    }

    public function test_employee_cannot_write_admin_only_products_through_the_api(): void
    {
        [$tenant, $employee] = $this->employee();
        $token = auth('api')->login($employee);
        $product = Product::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $tenant->id,
            'name' => 'Pizza demo',
            'description' => null,
            'price' => '9.00',
            'available' => true,
        ]);

        $this->withToken($token)
            ->postJson('/api/products', ['name' => 'No autorizado', 'price' => 1])
            ->assertForbidden();

        $this->withToken($token)
            ->patchJson('/api/products/'.$product->id, ['available' => false])
            ->assertForbidden();

        $this->withToken($token)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('role', 'empleado')
            ->assertJsonPath('restaurant.name', 'Don Mario')
            ->assertJsonPath('restaurant.colors.primary', '#C2410C');
    }

    public function test_staff_order_detail_uses_the_same_public_number_as_the_customer_receipt(): void
    {
        [$tenant, $employee] = $this->employee();
        $product = Product::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $tenant->id,
            'name' => 'Pizza demo',
            'description' => null,
            'price' => '9.00',
            'available' => true,
        ]);
        $token = auth('api')->login($employee);

        $created = $this->postJson('/api/public/restaurants/don-mario/orders', [
            'customer_name' => 'Cliente invitado',
            'customer_phone' => '0991234567',
            'payment_method' => 'efectivo',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $publicNumber = $created->json('order_number');
        $this->assertMatchesRegularExpression('/\A[A-Z0-9]{12}\z/', $publicNumber);
        $orderId = Order::withoutGlobalScope(TenantScope::class)->where('public_number', $publicNumber)->value('id');

        $this->withToken($token)->getJson('/api/orders/'.$orderId)
            ->assertOk()
            ->assertJsonPath('data.order_number', $publicNumber)
            ->assertJsonPath('data.status_history.0.changed_by', null);
    }
}
