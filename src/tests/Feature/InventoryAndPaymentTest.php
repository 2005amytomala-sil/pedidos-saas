<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\Product;
use App\Models\Scopes\TenantScope;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryAndPaymentTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function restaurant(string $slug): Tenant
    {
        return Tenant::create(['name' => $slug, 'slug' => $slug]);
    }

    private function user(Tenant $tenant, UserRole $role = UserRole::Admin): User
    {
        return User::create([
            'tenant_id' => $tenant->id,
            'name' => $role->value,
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
            'role' => $role,
        ]);
    }

    private function product(Tenant $tenant, ?int $stock): Product
    {
        return Product::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $tenant->id,
            'name' => 'Producto '.$tenant->slug,
            'category' => 'Comida',
            'description' => null,
            'price' => '5.00',
            'available' => true,
            'stock' => $stock,
        ]);
    }

    private function as(User $user): static
    {
        return $this->withToken(auth('api')->login($user));
    }

    private function order(Product $product, string $method = 'efectivo', array $extra = []): int
    {
        $response = $this->postJson('/api/orders', $extra + [
            'customer_name' => 'Cliente de prueba',
            'customer_phone' => '0991234567',
            'payment_method' => $method,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        return $response->json('data.id');
    }

    public function test_order_groups_repeated_lines_decrements_stock_and_ignores_client_payment_state(): void
    {
        $tenant = $this->restaurant('perla-stock');
        $admin = $this->user($tenant);
        $product = $this->product($tenant, 8);
        $this->as($admin)->postJson('/api/orders', [
            'tenant_id' => 999999,
            'customer_name' => 'Cliente',
            'customer_phone' => '099',
            'payment_method' => 'transferencia',
            'payment_status' => 'pagado',
            'paid_at' => '2026-01-01T00:00:00Z',
            'payment_confirmed_by' => $admin->id,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2],
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.payment_status', 'pendiente')
            ->assertJsonPath('data.payment_method', 'transferencia')
            ->assertJsonPath('data.items.0.quantity', 3);

        $this->assertSame(5, $product->refresh()->stock);
        $this->assertDatabaseHas('orders', [
            'tenant_id' => $tenant->id,
            'payment_status' => 'pendiente',
            'paid_at' => null,
            'payment_confirmed_by' => null,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'tipo' => 'venta',
            'cantidad' => -3,
            'stock_resultante' => 5,
        ]);
        $this->assertDatabaseCount('order_items', 1);
    }

    public function test_insufficient_stock_returns_409_without_a_partial_order_or_movement(): void
    {
        $tenant = $this->restaurant('stock-low');
        $user = $this->user($tenant);
        $product = $this->product($tenant, 1);

        $this->as($user)->postJson('/api/orders', [
            'customer_name' => 'Cliente',
            'customer_phone' => '099',
            'payment_method' => 'efectivo',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])->assertStatus(409)
            ->assertJsonPath('message', "Stock insuficiente para {$product->name}: solicitado 2, disponible 1.")
            ->assertJsonPath('product_id', $product->id)
            ->assertJsonPath('requested', 2)
            ->assertJsonPath('available', 1);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(1, $product->refresh()->stock);
    }

    public function test_unlimited_product_is_not_decremented_but_sale_is_recorded(): void
    {
        $tenant = $this->restaurant('stock-unlimited');
        $user = $this->user($tenant);
        $product = $this->product($tenant, null);
        $id = $this->as($user)->order($product, 'efectivo');

        $this->assertNull($product->refresh()->stock);
        $this->assertDatabaseHas('stock_movements', [
            'order_id' => $id,
            'tipo' => 'venta',
            'cantidad' => -1,
            'stock_resultante' => null,
        ]);
    }

    public function test_cancellation_restores_stock_once_and_refunds_paid_order_atomically(): void
    {
        $tenant = $this->restaurant('stock-cancel');
        $admin = $this->user($tenant);
        $product = $this->product($tenant, 5);
        $id = $this->as($admin)->order($product);
        $this->postJson("/api/orders/$id/payment", [])->assertOk()->assertJsonPath('data.payment_status', 'pagado');

        $this->patchJson("/api/orders/$id/status", ['status' => 'cancelado'])
            ->assertOk()->assertJsonPath('data.payment_status', 'reembolsado');
        $this->assertSame(5, $product->refresh()->stock);
        $this->assertDatabaseHas('stock_movements', [
            'order_id' => $id,
            'tipo' => 'cancelacion',
            'cantidad' => 1,
            'stock_resultante' => 5,
        ]);

        $this->patchJson("/api/orders/$id/status", ['status' => 'cancelado'])->assertOk();
        $this->assertSame(5, $product->refresh()->stock);
        $this->assertSame(1, StockMovement::withoutGlobalScope(TenantScope::class)->where('order_id', $id)->where('tipo', 'cancelacion')->count());
        $this->assertDatabaseCount('order_status_histories', 2);
    }

    public function test_admin_stock_creation_and_adjustments_are_logged_and_employee_is_forbidden(): void
    {
        $tenant = $this->restaurant('stock-adjust');
        $admin = $this->user($tenant);
        $employee = $this->user($tenant, UserRole::Empleado);
        $created = $this->as($admin)->postJson('/api/products', [
            'name' => 'Producto con stock', 'category' => 'Comida', 'price' => 5, 'stock' => 4,
        ])->assertCreated()->json('data');
        $this->assertSame(4, $created['stock']);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $created['id'], 'user_id' => $admin->id,
            'tipo' => 'ajuste', 'cantidad' => 4, 'stock_resultante' => 4,
        ]);

        $this->as($admin)->patchJson('/api/products/'.$created['id'], ['stock' => 7])
            ->assertOk()->assertJsonPath('data.stock', 7);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $created['id'], 'tipo' => 'ajuste', 'cantidad' => 3, 'stock_resultante' => 7,
        ]);
        $this->as($employee)->patchJson('/api/products/'.$created['id'], ['stock' => 0])->assertForbidden();
        $this->as($admin)->patchJson('/api/products/'.$created['id'], ['stock' => -1])->assertUnprocessable();
    }

    public function test_transfer_must_be_paid_before_preparation_and_payment_is_repeatable_without_changes(): void
    {
        $tenant = $this->restaurant('transfer-pay');
        $employee = $this->user($tenant, UserRole::Empleado);
        $product = $this->product($tenant, null);
        $id = $this->as($employee)->order($product, 'transferencia');
        $this->patchJson("/api/orders/$id/status", ['status' => 'confirmado'])->assertOk();
        $this->patchJson("/api/orders/$id/status", ['status' => 'en_preparacion'])
            ->assertStatus(409)->assertJsonPath('message', 'Confirma el pago de la transferencia antes de preparar el pedido.');

        $first = $this->postJson("/api/orders/$id/payment", ['reference' => 'TRX-1'])->assertOk();
        $paidAt = $first->json('data.paid_at');
        $this->postJson("/api/orders/$id/payment", ['reference' => 'TRX-2'])
            ->assertOk()->assertJsonPath('data.payment_reference', 'TRX-1')->assertJsonPath('data.paid_at', $paidAt);
        $this->patchJson("/api/orders/$id/status", ['status' => 'en_preparacion'])->assertOk();
    }

    public function test_cash_cannot_be_delivered_before_payment_and_cancelled_order_cannot_be_paid(): void
    {
        $tenant = $this->restaurant('cash-pay');
        $admin = $this->user($tenant);
        $product = $this->product($tenant, null);
        $id = $this->as($admin)->order($product);
        foreach (['confirmado', 'en_preparacion', 'listo'] as $status) {
            $this->patchJson("/api/orders/$id/status", ['status' => $status])->assertOk();
        }
        $this->patchJson("/api/orders/$id/status", ['status' => 'entregado'])
            ->assertStatus(409)->assertJsonPath('message', 'Registra el pago en efectivo antes de entregar el pedido.');
        $this->postJson("/api/orders/$id/payment", [])->assertOk();
        $this->patchJson("/api/orders/$id/status", ['status' => 'entregado'])->assertOk();

        $cancelled = $this->postJson('/api/orders', [
            'customer_name' => 'Otro', 'customer_phone' => '098', 'payment_method' => 'efectivo',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');
        $this->patchJson("/api/orders/$cancelled/status", ['status' => 'cancelado'])->assertOk();
        $this->postJson("/api/orders/$cancelled/payment", [])->assertStatus(409);
    }

    public function test_payment_of_another_tenant_order_is_404(): void
    {
        $tenantA = $this->restaurant('tenant-pay-a');
        $tenantB = $this->restaurant('tenant-pay-b');
        $userA = $this->user($tenantA);
        $userB = $this->user($tenantB);
        $product = $this->product($tenantA, null);
        $id = $this->as($userA)->order($product);

        $this->as($userB)->postJson("/api/orders/$id/payment", [])->assertNotFound();
    }

    public function test_stock_movement_foreign_keys_reject_cross_tenant_product_references(): void
    {
        $tenantA = $this->restaurant('movement-tenant-a');
        $tenantB = $this->restaurant('movement-tenant-b');
        $productA = $this->product($tenantA, 4);

        $this->expectException(QueryException::class);
        DB::table('stock_movements')->insert([
            'tenant_id' => $tenantB->id,
            'product_id' => $productA->id,
            'tipo' => 'venta',
            'cantidad' => -1,
            'stock_resultante' => 3,
            'fecha' => now(),
        ]);
    }

    public function test_public_menu_signals_stock_without_exact_quantity_and_tracking_hides_private_data(): void
    {
        $tenant = $this->restaurant('public-stock');
        $unlimited = $this->product($tenant, null);
        $low = $this->product($tenant, 4);
        $empty = $this->product($tenant, 0);

        $menu = $this->getJson('/api/public/restaurants/public-stock/menu')->assertOk();
        $menu->assertJsonMissingPath('products.0.stock');
        $this->assertSame(['disponible', 'ultimas_unidades', 'agotado'], collect($menu->json('products'))->pluck('stock_status')->all());
        $this->getJson("/api/public/restaurants/public-stock/availability?product_id=$low->id&quantity=4")
            ->assertOk()->assertJsonPath('can_order', true)->assertJsonPath('stock_status', 'ultimas_unidades')->assertJsonMissingPath('stock');
        $this->getJson("/api/public/restaurants/public-stock/availability?product_id=$low->id&quantity=5")
            ->assertStatus(409)->assertJsonPath('can_order', false)->assertJsonPath('stock_status', 'ultimas_unidades')
            ->assertJsonPath('message', 'No hay unidades suficientes para esa cantidad.')
            ->assertJsonMissingPath('stock');
        $this->getJson("/api/public/restaurants/public-stock/availability?product_id=$empty->id&quantity=1")
            ->assertStatus(409)->assertJsonPath('can_order', false)->assertJsonPath('stock_status', 'agotado');
        $this->getJson("/api/public/restaurants/public-stock/availability?product_id=$unlimited->id&quantity=4")
            ->assertOk()->assertJsonPath('can_order', true);
        $otherTenant = $this->restaurant('public-stock-other');
        $otherProduct = $this->product($otherTenant, 4);
        $this->getJson("/api/public/restaurants/public-stock/availability?product_id=$otherProduct->id&quantity=1")
            ->assertNotFound();

        $created = $this->postJson('/api/public/restaurants/public-stock/orders', [
            'customer_name' => 'Privado', 'customer_phone' => '0991234567',
            'payment_method' => 'transferencia', 'payment_status' => 'pagado',
            'items' => [['product_id' => $unlimited->id, 'quantity' => 1]],
        ])->assertCreated()->json();
        $tracked = $this->getJson('/api/public/restaurants/public-stock/orders/'.$created['order_number'])
            ->assertOk()->assertJsonPath('payment_status', 'pendiente')->assertJsonPath('payment_method', 'transferencia');
        $tracked->assertJsonMissingPath('customer_name')->assertJsonMissingPath('customer_phone')->assertJsonMissingPath('total');
        $this->assertSame(0, $empty->refresh()->stock);
    }
}
