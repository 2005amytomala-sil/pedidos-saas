<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PublicMenuTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function restaurant(string $slug = 'la-perla'): Tenant
    {
        return Tenant::create([
            'name' => 'La Perla',
            'slug' => $slug,
            'primary_color' => '#0B2A4A',
            'background_color' => '#F2F6FA',
            'surface_color' => '#FFFFFF',
            'text_color' => '#172033',
        ]);
    }

    private function product(Tenant $tenant, string $name, bool $available = true): Product
    {
        return Product::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'description' => 'Descripción de prueba',
            'price' => '6.25',
            'available' => $available,
        ]);
    }

    public function test_public_menu_returns_only_available_products_and_public_theme(): void
    {
        $tenant = $this->restaurant();
        $available = $this->product($tenant, 'Ceviche');
        $this->product($tenant, 'Agotado', false);

        $this->getJson('/api/public/restaurants/la-perla/menu')
            ->assertOk()
            ->assertJsonPath('restaurant.name', 'La Perla')
            ->assertJsonPath('restaurant.colors.primary', '#0B2A4A')
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.id', $available->id)
            ->assertJsonMissingPath('products.0.tenant_id');
    }

    public function test_guest_order_uses_slug_tenant_and_server_prices_without_exposing_order_data(): void
    {
        $tenant = $this->restaurant();
        $other = $this->restaurant('don-mario');
        $product = $this->product($tenant, 'Ceviche');
        $foreignProduct = $this->product($other, 'Pizza');

        $response = $this->postJson('/api/public/restaurants/la-perla/orders', [
            'tenant_id' => $other->id,
            'customer_name' => 'Ana',
            'customer_phone' => '0991234567',
            'total' => '0.01',
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => '0.01']],
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['message', 'order_number'])
            ->assertJsonMissingPath('id')
            ->assertJsonMissingPath('total')
            ->assertJsonMissingPath('customer_phone');

        $number = $response->json('order_number');
        $this->assertMatchesRegularExpression('/\A[A-Z0-9]{12}\z/', $number);
        $this->assertDatabaseHas('orders', [
            'tenant_id' => $tenant->id,
            'customer_name' => 'Ana',
            'total' => '12.50',
            'public_number' => $number,
        ]);
        $this->assertDatabaseHas('order_items', [
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'unit_price' => '6.25',
        ]);
        $this->assertDatabaseHas('order_status_histories', [
            'tenant_id' => $tenant->id,
            'changed_by' => null,
            'to_status' => 'recibido',
        ]);

        $this->postJson('/api/public/restaurants/la-perla/orders', [
            'customer_name' => 'Ana', 'customer_phone' => '0991234567',
            'items' => [['product_id' => $foreignProduct->id, 'quantity' => 1]],
        ])->assertUnprocessable();
        $this->postJson('/api/public/restaurants/la-perla/orders', [
            'customer_name' => 'Ana', 'customer_phone' => '0991234567',
            'items' => [['product_id' => $product->id, 'quantity' => 0]],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_public_menu_and_page_return_not_found_for_unknown_restaurants(): void
    {
        $this->withoutVite();
        $this->getJson('/api/public/restaurants/no-existe/menu')->assertNotFound();
        $this->get('/no-existe')->assertNotFound();
    }

    public function test_public_order_creation_is_rate_limited(): void
    {
        $this->restaurant();
        $payload = ['customer_name' => '', 'customer_phone' => '', 'items' => []];

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $this->postJson('/api/public/restaurants/la-perla/orders', $payload)->assertUnprocessable();
        }

        $this->postJson('/api/public/restaurants/la-perla/orders', $payload)->assertStatus(429);
    }

    public function test_restaurant_page_renders_the_shared_menu_view(): void
    {
        $this->withoutVite();
        $this->restaurant();

        $this->get('/la-perla')
            ->assertOk()
            ->assertViewIs('public.menu')
            ->assertSee('La Perla')
            ->assertSee('--brand: #0B2A4A', false);
    }
}
