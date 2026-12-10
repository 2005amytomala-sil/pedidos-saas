<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\IdempotencyKey;
use App\Models\Product;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class IdempotencyAndSpanishRoutesTest extends TestCase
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

    private function product(Tenant $tenant, ?int $stock = 10): Product
    {
        return Product::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $tenant->id,
            'name' => 'Producto '.$tenant->slug,
            'category' => 'Comida',
            'price' => '5.00',
            'available' => true,
            'stock' => $stock,
        ]);
    }

    private function as(User $user): static
    {
        return $this->withToken(auth('api')->login($user));
    }

    private function payload(Product $product, int $quantity = 1): array
    {
        return [
            'customer_name' => 'Cliente idempotente',
            'customer_phone' => '0991234567',
            'payment_method' => 'efectivo',
            'items' => [['product_id' => $product->id, 'quantity' => $quantity]],
        ];
    }

    public function test_same_key_and_payload_replays_response_and_decrements_stock_once(): void
    {
        $tenant = $this->restaurant('idem-replay');
        $admin = $this->user($tenant);
        $product = $this->product($tenant, 4);
        $headers = ['Idempotency-Key' => 'order-create-001'];
        $payload = $this->payload($product, 2);

        $first = $this->as($admin)->postJson('/api/orders', $payload, $headers)->assertCreated();
        $normalizedRetry = $payload;
        $normalizedRetry['items'] = [
            ['product_id' => $product->id, 'quantity' => 1],
            ['product_id' => $product->id, 'quantity' => 1],
        ];
        $replay = $this->as($admin)->postJson('/api/orders', $normalizedRetry, $headers)
            ->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertHeader('Idempotent-Replay', 'true');

        $this->assertSame($this->canonicalJson($first->json()), $this->canonicalJson($replay->json()));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertSame(2, $product->refresh()->stock);
        $this->assertDatabaseHas('idempotency_keys', [
            'tenant_id' => $tenant->id,
            'key' => 'order-create-001',
            'order_id' => $first->json('data.id'),
            'response_status' => 201,
        ]);
    }

    public function test_same_key_with_different_payload_returns_422(): void
    {
        $tenant = $this->restaurant('idem-mismatch');
        $admin = $this->user($tenant);
        $product = $this->product($tenant);
        $headers = ['Idempotency-Key' => 'same-key'];

        $this->as($admin)->postJson('/api/orders', $this->payload($product, 1), $headers)->assertCreated();
        $this->as($admin)->postJson('/api/orders', $this->payload($product, 2), $headers)
            ->assertUnprocessable()
            ->assertJsonPath('errors.Idempotency-Key.0', 'Esta clave de idempotencia ya se usó con un contenido diferente.');

        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(9, $product->refresh()->stock);
    }

    public function test_stock_failure_does_not_consume_key_and_same_key_can_be_retried(): void
    {
        $tenant = $this->restaurant('idem-retry-stock');
        $admin = $this->user($tenant);
        $product = $this->product($tenant, 0);
        $headers = ['Idempotency-Key' => 'retry-after-stock'];
        $payload = $this->payload($product, 1);

        $this->as($admin)->postJson('/api/orders', $payload, $headers)->assertStatus(409);
        $this->assertDatabaseCount('idempotency_keys', 0);
        $invalidPayload = $payload;
        unset($invalidPayload['customer_phone']);
        $this->as($admin)->postJson('/api/orders', $invalidPayload, $headers)->assertUnprocessable();
        $this->assertDatabaseCount('idempotency_keys', 0);
        $product->update(['stock' => 1]);

        $this->as($admin)->postJson('/api/orders', $payload, $headers)->assertCreated();
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(0, $product->refresh()->stock);
    }

    public function test_same_key_is_independent_between_tenants_and_public_requests_replay(): void
    {
        $firstTenant = $this->restaurant('idem-tenant-one');
        $secondTenant = $this->restaurant('idem-tenant-two');
        $firstAdmin = $this->user($firstTenant);
        $secondAdmin = $this->user($secondTenant);
        $firstProduct = $this->product($firstTenant);
        $secondProduct = $this->product($secondTenant);
        $headers = ['Idempotency-Key' => 'tenant-local-key'];

        $this->as($firstAdmin)->postJson('/api/orders', $this->payload($firstProduct), $headers)->assertCreated();
        $this->as($secondAdmin)->postJson('/api/orders', $this->payload($secondProduct), $headers)->assertCreated();
        $this->assertDatabaseCount('idempotency_keys', 2);

        $publicProduct = $this->product($firstTenant, 2);
        $publicPayload = $this->payload($publicProduct);
        $publicFirst = $this->postJson('/api/public/restaurants/idem-tenant-one/orders', $publicPayload, [
            'Idempotency-Key' => 'public-key',
        ])->assertCreated();
        $publicReplay = $this->postJson('/api/public/restaurants/idem-tenant-one/orders', $publicPayload, [
            'Idempotency-Key' => 'public-key',
        ])->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertHeader('Idempotent-Replay', 'true');

        $this->assertSame($this->canonicalJson($publicFirst->json()), $this->canonicalJson($publicReplay->json()));
        $this->assertSame(1, $publicProduct->refresh()->stock);
        $this->as($firstAdmin)->postJson('/api/orders', $publicPayload, ['Idempotency-Key' => 'public-key'])
            ->assertCreated();
        $this->assertDatabaseCount('orders', 4);
    }

    public function test_spanish_routes_reuse_order_flow_isolate_tenants_and_make_put_idempotent(): void
    {
        $tenant = $this->restaurant('rutas-pedidos');
        $otherTenant = $this->restaurant('rutas-otro');
        $admin = $this->user($tenant);
        $employee = $this->user($tenant, UserRole::Empleado);
        $otherAdmin = $this->user($otherTenant);
        $product = $this->product($tenant);
        $otherProduct = $this->product($otherTenant);

        $orderPayload = $this->payload($product);
        $spanishCreate = $this->as($admin)->postJson('/api/pedidos', $orderPayload, [
            'Idempotency-Key' => 'spanish-english-alias-key',
        ])->assertCreated();
        $englishReplay = $this->as($admin)->postJson('/api/orders', $orderPayload, [
            'Idempotency-Key' => 'spanish-english-alias-key',
        ])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($this->canonicalJson($spanishCreate->json()), $this->canonicalJson($englishReplay->json()));
        $created = $spanishCreate;
        $id = $created->json('data.id');
        $this->as($admin)->getJson('/api/pedidos')->assertOk()->assertJsonCount(1, 'data');
        $this->as($admin)->getJson("/api/pedidos/$id")->assertOk()->assertJsonPath('data.id', $id);
        $this->as($otherAdmin)->getJson("/api/pedidos/$id")->assertNotFound();
        $this->as($otherAdmin)->getJson('/api/pedidos')->assertOk()->assertJsonCount(0, 'data');

        $spanish = $this->as($admin)->putJson("/api/pedidos/$id/estado", ['estado' => 'confirmado'])->assertOk();
        $historyCount = $created->json('data.status_history') === null ? 1 : 2;
        $this->as($admin)->putJson("/api/pedidos/$id/estado", ['estado' => 'confirmado'])->assertOk();
        $this->assertDatabaseCount('order_status_histories', $historyCount);
        $this->as($admin)->putJson("/api/pedidos/$id/estado", ['estado' => 'entregado'])->assertStatus(409);
        $this->as($admin)->patchJson("/api/orders/$id/status", ['status' => 'confirmado'])->assertOk()
            ->assertJsonPath('data.id', $spanish->json('data.id'));

        $otherOrder = $this->as($otherAdmin)->postJson('/api/pedidos', $this->payload($otherProduct))->assertCreated();
        $this->as($employee)->getJson('/api/pedidos/'.$otherOrder->json('data.id'))->assertNotFound();
        $employeeOrder = $this->as($employee)->postJson('/api/pedidos', $this->payload($product))->assertCreated();
        $this->as($employee)->putJson('/api/pedidos/'.$employeeOrder->json('data.id').'/estado', ['status' => 'cancelado'])
            ->assertForbidden();

        $this->as($admin)->postJson("/api/pedidos/$id/pago", ['reference' => 'REF-ES'])->assertOk()
            ->assertJsonPath('data.payment_status', 'pagado');
        $this->as($employee)->postJson("/api/pedidos/$id/pago", ['reference' => 'REF-OTRA'])->assertOk()
            ->assertJsonPath('data.payment_status', 'pagado');
        $this->as($otherAdmin)->postJson("/api/pedidos/$id/pago", [])->assertNotFound();
    }

    public function test_two_distinct_keys_create_two_orders_and_short_key_is_rejected(): void
    {
        $tenant = $this->restaurant('idem-distinct');
        $admin = $this->user($tenant);
        $product = $this->product($tenant, 5);
        $payload = $this->payload($product);

        $this->as($admin)->postJson('/api/orders', $payload, ['Idempotency-Key' => 'distinct-key-1'])->assertCreated();
        $this->as($admin)->postJson('/api/orders', $payload, ['Idempotency-Key' => 'distinct-key-2'])->assertCreated();
        $this->as($admin)->postJson('/api/orders', $payload, ['Idempotency-Key' => 'short'])->assertUnprocessable();

        $this->assertDatabaseCount('orders', 2);
        $this->assertSame(3, $product->refresh()->stock);
    }

    public function test_expired_keys_can_be_cleaned_and_reused(): void
    {
        $tenant = $this->restaurant('idem-expiry');
        $admin = $this->user($tenant);
        $product = $this->product($tenant);
        $headers = ['Idempotency-Key' => 'expires-key'];
        $payload = $this->payload($product);
        $this->as($admin)->postJson('/api/orders', $payload, $headers)->assertCreated();

        IdempotencyKey::query()->where('tenant_id', $tenant->id)->where('key', 'expires-key')
            ->update(['expires_at' => now()->subSecond()]);
        Artisan::call('idempotency:prune');
        $this->assertDatabaseCount('idempotency_keys', 0);

        $this->as($admin)->postJson('/api/orders', $payload, $headers)->assertCreated();
        $this->assertDatabaseCount('orders', 2);
        $this->assertSame(8, $product->refresh()->stock);
    }

    private function canonicalJson(array $value): array
    {
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = $this->canonicalJson($item);
            }
        }
        unset($item);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
