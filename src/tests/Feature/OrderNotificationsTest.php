<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Jobs\GenerateOrderReceipt;
use App\Jobs\SendOrderNotification;
use App\Models\Order;
use App\Models\Product;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OrderNotificationsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function restaurant(string $slug, UserRole $role = UserRole::Admin): array
    {
        $tenant = Tenant::create(['name' => $slug, 'slug' => $slug]);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => $role->value,
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
            'role' => $role,
        ]);
        $product = Product::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $tenant->id,
            'name' => 'Producto '.$slug,
            'category' => 'Comida',
            'price' => '5.00',
            'available' => true,
            'stock' => 30,
        ]);

        return compact('tenant', 'user', 'product');
    }

    private function payload(Product $product, bool $withEmail = true): array
    {
        return [
            'customer_name' => 'Cliente de prueba',
            'customer_phone' => '0991234567',
            'customer_email' => $withEmail ? 'cliente@example.test' : null,
            'payment_method' => 'efectivo',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ];
    }

    private function as(User $user): static
    {
        return $this->withToken(auth('api')->login($user));
    }

    public function test_order_payment_state_and_cancellation_each_record_one_event(): void
    {
        Queue::fake();
        $restaurant = $this->restaurant('notify-flow');
        $employee = User::create([
            'tenant_id' => $restaurant['tenant']->id,
            'name' => 'employee',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
            'role' => UserRole::Empleado,
        ]);

        $created = $this->postJson('/api/public/restaurants/notify-flow/orders', $this->payload($restaurant['product']))
            ->assertCreated();
        $order = Order::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $restaurant['tenant']->id)->firstOrFail();

        $this->as($restaurant['user'])->postJson('/api/pedidos/'.$order->id.'/pago', ['reference' => 'R-1'])->assertOk();
        $this->as($restaurant['user'])->postJson('/api/pedidos/'.$order->id.'/pago', ['reference' => 'R-2'])->assertOk();
        $this->as($restaurant['user'])->putJson('/api/pedidos/'.$order->id.'/estado', ['estado' => 'confirmado'])->assertOk();
        $this->as($restaurant['user'])->putJson('/api/pedidos/'.$order->id.'/estado', ['estado' => 'confirmado'])->assertOk();
        $this->as($restaurant['user'])->putJson('/api/pedidos/'.$order->id.'/estado', ['estado' => 'cancelado'])->assertOk();

        $this->assertDatabaseCount('order_notifications', 4);
        $this->assertDatabaseHas('order_notifications', [
            'order_id' => $order->id, 'event' => 'pedido_recibido', 'destination' => 'recibido', 'status' => 'pendiente',
        ]);
        $this->assertDatabaseHas('order_notifications', [
            'order_id' => $order->id, 'event' => 'pago_registrado', 'destination' => 'pagado', 'status' => 'pendiente',
        ]);
        $this->assertDatabaseHas('order_notifications', [
            'order_id' => $order->id, 'event' => 'estado_cambiado', 'destination' => 'confirmado',
        ]);
        $this->assertDatabaseHas('order_notifications', [
            'order_id' => $order->id, 'event' => 'pedido_cancelado', 'destination' => 'cancelado',
        ]);

        $this->as($employee)->getJson('/api/pedidos/'.$order->id.'/notificaciones')
            ->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('data.0.recipient', 'cliente@example.test');
        Queue::assertPushed(SendOrderNotification::class, 4);
        Queue::assertPushed(GenerateOrderReceipt::class, 4);
        $other = $this->restaurant('notify-other');
        $this->as($other['user'])->getJson('/api/pedidos/'.$order->id.'/notificaciones')->assertNotFound();

        $tracked = $this->getJson('/api/public/restaurants/notify-flow/orders/'.$created->json('order_number'))
            ->assertOk()->assertJsonMissingPath('customer_email')->assertJsonMissingPath('recipient');
    }

    public function test_each_distinct_forward_transition_records_one_notification(): void
    {
        Queue::fake();
        $restaurant = $this->restaurant('notify-transitions');
        $this->postJson('/api/public/restaurants/notify-transitions/orders', $this->payload($restaurant['product']))
            ->assertCreated();
        $order = Order::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $restaurant['tenant']->id)->firstOrFail();
        $headers = ['Authorization' => 'Bearer '.auth('api')->login($restaurant['user'])];

        $this->postJson('/api/pedidos/'.$order->id.'/pago', ['reference' => 'R-2'], $headers)->assertOk();
        foreach (['confirmado', 'en_preparacion', 'listo', 'entregado'] as $status) {
            $this->putJson('/api/pedidos/'.$order->id.'/estado', ['estado' => $status], $headers)->assertOk();
            $this->assertDatabaseHas('order_notifications', [
                'order_id' => $order->id,
                'event' => 'estado_cambiado',
                'destination' => $status,
            ]);
        }
        $this->putJson('/api/pedidos/'.$order->id.'/estado', ['estado' => 'entregado'], $headers)->assertOk();

        $this->assertDatabaseCount('order_notifications', 6);
        Queue::assertPushed(SendOrderNotification::class, 6);
    }

    public function test_no_email_is_recorded_as_omitted_and_failed_stock_creates_no_jobs_or_notification(): void
    {
        Queue::fake();
        $restaurant = $this->restaurant('notify-omitted');
        $this->postJson('/api/public/restaurants/notify-omitted/orders', array_merge(
            $this->payload($restaurant['product']),
            ['customer_email' => 'no-es-correo'],
        ))->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);

        $this->postJson('/api/public/restaurants/notify-omitted/orders', $this->payload($restaurant['product'], false))->assertCreated();
        $this->assertDatabaseHas('order_notifications', [
            'tenant_id' => $restaurant['tenant']->id,
            'event' => 'pedido_recibido',
            'channel' => 'registro',
            'recipient' => null,
            'status' => 'omitida',
        ]);
        Queue::assertNotPushed(SendOrderNotification::class);

        $empty = Product::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $restaurant['tenant']->id, 'name' => 'Sin stock', 'category' => 'Comida',
            'price' => '1.00', 'available' => true, 'stock' => 0,
        ]);
        $this->postJson('/api/public/restaurants/notify-omitted/orders', $this->payload($empty))->assertStatus(409);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_notifications', 1);
        Queue::assertPushed(GenerateOrderReceipt::class, 1);
    }

    public function test_idempotent_replay_does_not_make_second_notification(): void
    {
        Queue::fake();
        $restaurant = $this->restaurant('notify-idem');
        $payload = $this->payload($restaurant['product']);
        $headers = ['Idempotency-Key' => 'notification-key-1'];

        $first = $this->postJson('/api/public/restaurants/notify-idem/orders', $payload, $headers)->assertCreated();
        $this->postJson('/api/public/restaurants/notify-idem/orders', $payload, $headers)
            ->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_notifications', 1);
        $this->assertSame(29, $restaurant['product']->refresh()->stock);
    }

    public function test_jobs_run_synchronously_with_tenant_context_and_are_idempotent(): void
    {
        $first = $this->restaurant('notify-job-a');
        $second = $this->restaurant('notify-job-b');
        $this->postJson('/api/public/restaurants/notify-job-a/orders', $this->payload($first['product']))->assertCreated();
        $order = Order::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $first['tenant']->id)->firstOrFail();
        $job = new SendOrderNotification((int) $order->id, (int) $first['tenant']->id);

        config(['mail.default' => 'log']);
        Queue::connection('sync')->push($job);
        $this->assertDatabaseHas('order_notifications', [
            'order_id' => $order->id, 'event' => 'pedido_recibido', 'status' => 'enviada', 'attempts' => 1,
        ]);
        Queue::connection('sync')->push($job);
        $this->assertDatabaseCount('order_notifications', 1);
        $this->assertNull(TenantContext::tenantId(app(Request::class)));

        Storage::fake('local');
        Queue::connection('sync')->push(new GenerateOrderReceipt((int) $order->id, (int) $first['tenant']->id));
        $receiptPath = "receipts/{$first['tenant']->id}/{$order->id}.html";
        Storage::disk('local')->assertExists($receiptPath);
        $this->assertStringContainsString($order->public_number, Storage::disk('local')->get($receiptPath));

        $this->expectException(ModelNotFoundException::class);
        (new SendOrderNotification((int) $order->id, (int) $second['tenant']->id))->handle();
    }

    public function test_notification_job_retries_after_failure_and_failed_marks_status(): void
    {
        Queue::fake();
        $restaurant = $this->restaurant('notify-retry');
        $this->postJson('/api/public/restaurants/notify-retry/orders', $this->payload($restaurant['product']))->assertCreated();
        $order = Order::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $restaurant['tenant']->id)->firstOrFail();
        $job = new SendOrderNotification((int) $order->id, (int) $restaurant['tenant']->id);

        config(['mail.default' => 'mailer-inexistente']);
        try {
            $job->handle();
            $this->fail('Se esperaba que fallara el driver de correo inválido.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertDatabaseHas('order_notifications', [
                'order_id' => $order->id, 'status' => 'pendiente', 'attempts' => 1,
            ]);
        }

        config(['mail.default' => 'log']);
        $job->handle();
        $this->assertDatabaseHas('order_notifications', [
            'order_id' => $order->id, 'status' => 'enviada', 'attempts' => 2,
        ]);

        $this->postJson('/api/public/restaurants/notify-retry/orders', $this->payload($restaurant['product']))->assertCreated();
        $secondOrder = Order::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $restaurant['tenant']->id)->orderByDesc('id')->firstOrFail();
        $failedJob = new SendOrderNotification((int) $secondOrder->id, (int) $restaurant['tenant']->id);
        $failedJob->failed(new \RuntimeException('error definitivo'));
        $this->assertDatabaseHas('order_notifications', [
            'order_id' => $secondOrder->id, 'status' => 'fallida', 'error' => 'error definitivo',
        ]);
    }
}
