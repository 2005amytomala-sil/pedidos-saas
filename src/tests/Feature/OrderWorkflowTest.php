<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class OrderWorkflowTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function restaurant(string $slug): Tenant
    {
        return Tenant::create(['name' => $slug, 'slug' => $slug]);
    }

    private function user(Tenant $tenant, UserRole $role = UserRole::Admin): User
    {
        return User::create(['tenant_id' => $tenant->id, 'name' => $role->value, 'email' => fake()->unique()->safeEmail(), 'password' => 'password', 'role' => $role]);
    }

    private function product(Tenant $tenant, string $name = 'Pizza', string $price = '8.50', bool $available = true): Product
    {
        return Product::withoutGlobalScope(TenantScope::class)->create(['tenant_id' => $tenant->id, 'name' => $name, 'description' => 'Test', 'price' => $price, 'available' => $available]);
    }

    private function as(User $user): static
    {
        return $this->withToken(auth('api')->login($user));
    }

    public function test_order_creation_uses_server_prices_and_tracks_history(): void
    {
        $tenant = $this->restaurant('la-perla');
        $user = $this->user($tenant, UserRole::Empleado);
        $product = $this->product($tenant);
        $this->as($user)->postJson('/api/orders', ['customer_name' => 'Ana', 'customer_phone' => '0991234567', 'payment_method' => 'efectivo', 'total' => '0.01', 'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => '0.01']]])
            ->assertCreated()->assertJsonPath('data.total', '17.00')->assertJsonPath('data.status', 'recibido')->assertJsonPath('data.items.0.unit_price', '8.50')->assertJsonPath('data.status_history.0.to', 'recibido');
        $this->assertDatabaseHas('orders', ['tenant_id' => $tenant->id, 'total' => '17.00']);
        $this->assertDatabaseHas('order_status_histories', ['changed_by' => $user->id, 'from_status' => null, 'to_status' => 'recibido']);
    }

    public function test_foreign_or_unavailable_products_are_rejected_without_partial_order(): void
    {
        $tenant = $this->restaurant('a');
        $other = $this->restaurant('b');
        $user = $this->user($tenant);
        $foreign = $this->product($other);
        $unavailable = $this->product($tenant, 'No disponible', available: false);
        foreach ([$foreign, $unavailable] as $product) {
            $this->as($user)->postJson('/api/orders', ['customer_name' => 'Ana', 'customer_phone' => '099', 'payment_method' => 'efectivo', 'items' => [['product_id' => $product->id, 'quantity' => 1]]])->assertUnprocessable();
        }
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_order_list_detail_filter_and_tenant_binding_are_isolated(): void
    {
        $tenant = $this->restaurant('la-perla');
        $other = $this->restaurant('don-mario');
        $user = $this->user($tenant);
        $otherUser = $this->user($other);
        $one = $this->product($tenant);
        $foreign = $this->product($other);
        $makeOrder = function (Tenant $owner, Product $product): Order {
            $order = Order::withoutGlobalScope(TenantScope::class)->create(['tenant_id' => $owner->id, 'customer_name' => 'Cliente', 'customer_phone' => '099', 'status' => 'recibido', 'total' => '8.50']);
            OrderItem::withoutGlobalScope(TenantScope::class)->create(['tenant_id' => $owner->id, 'order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => $product->price]);

            return $order;
        };
        $order = $makeOrder($tenant, $one);
        $foreignOrder = $makeOrder($other, $foreign);
        $this->as($user)->getJson('/api/orders?status=recibido&per_page=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/orders/'.$order->id)->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/orders/'.$foreignOrder->id)->assertNotFound();
        $this->as($otherUser)->getJson('/api/orders')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/orders?status=invalid')->assertUnprocessable();
    }

    public function test_status_transitions_and_cancellation_rules_are_enforced_and_audited(): void
    {
        $tenant = $this->restaurant('tenant');
        $employee = $this->user($tenant, UserRole::Empleado);
        $admin = $this->user($tenant);
        $product = $this->product($tenant);
        $id = $this->as($employee)->postJson('/api/orders', ['customer_name' => 'Ana', 'customer_phone' => '099', 'payment_method' => 'efectivo', 'items' => [['product_id' => $product->id, 'quantity' => 1]]])->assertCreated()->json('data.id');
        $this->patchJson("/api/orders/$id/status", ['status' => 'listo'])->assertStatus(409);
        $this->patchJson("/api/orders/$id/status", ['status' => 'cancelado'])->assertForbidden();
        foreach (['confirmado', 'en_preparacion', 'listo', 'entregado'] as $status) {
            if ($status === 'entregado') {
                $this->postJson("/api/orders/$id/payment", [])->assertOk();
            }
            $this->patchJson("/api/orders/$id/status", ['status' => $status])->assertOk()->assertJsonPath('data.status', $status);
        }
        $this->assertDatabaseCount('order_status_histories', 5);
        $this->as($admin)->patchJson("/api/orders/$id/status", ['status' => 'cancelado'])->assertStatus(409);
        $cancel = $this->as($admin)->postJson('/api/orders', ['customer_name' => 'Bob', 'customer_phone' => '098', 'payment_method' => 'efectivo', 'items' => [['product_id' => $product->id, 'quantity' => 1]]])->assertCreated()->json('data.id');
        $this->patchJson("/api/orders/$cancel/status", ['status' => 'cancelado'])->assertOk()->assertJsonPath('data.status', 'cancelado');
    }

    public function test_admin_can_edit_products_but_orders_prevent_deletion_and_employee_cannot_edit(): void
    {
        $tenant = $this->restaurant('tenant');
        $admin = $this->user($tenant);
        $employee = $this->user($tenant, UserRole::Empleado);
        $product = $this->product($tenant);
        $this->as($employee)->patchJson('/api/products/'.$product->id, ['available' => false])->assertForbidden();
        $this->as($admin)->patchJson('/api/products/'.$product->id, ['name' => 'Actualizada', 'available' => false])->assertOk()->assertJsonPath('data.available', false);
        $order = Order::withoutGlobalScope(TenantScope::class)->create(['tenant_id' => $tenant->id, 'customer_name' => 'Ana', 'customer_phone' => '099', 'status' => OrderStatus::Recibido, 'total' => '8.50']);
        OrderItem::withoutGlobalScope(TenantScope::class)->create(['tenant_id' => $tenant->id, 'order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 1, 'unit_price' => $product->price]);
        $this->deleteJson('/api/products/'.$product->id)->assertStatus(409);
        $unused = $this->product($tenant, 'Unused');
        $this->deleteJson('/api/products/'.$unused->id)->assertNoContent();
    }
}
