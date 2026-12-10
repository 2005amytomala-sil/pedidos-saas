<?php

namespace App\Actions\Orders;

use App\Models\IdempotencyKey;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;

class CreateIdempotentOrder
{
    public function __construct(private readonly CreateOrder $createOrder) {}

    /**
     * @param  callable(Order): array{body: array<string, mixed>}  $makeResponse
     * @return array{status: int, body: array<string, mixed>, replayed: bool}
     *
     * @throws JsonException
     */
    public function handle(
        int $tenantId,
        ?string $key,
        array $data,
        ?User $actor,
        string $route,
        callable $makeResponse,
    ): array {
        if ($key === null) {
            $order = $this->createOrder->handle($data, $actor);
            $result = $makeResponse($order);

            return ['status' => 201, 'body' => $result['body'], 'replayed' => false];
        }

        if (mb_strlen($key, 'UTF-8') < 8 || mb_strlen($key, 'UTF-8') > 128 || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => 'El encabezado Idempotency-Key debe tener entre 8 y 128 caracteres válidos.',
            ]);
        }

        $requestHash = $this->requestHash($data, $route);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                return DB::transaction(function () use ($tenantId, $key, $route, $requestHash, $data, $actor, $makeResponse): array {
                    $existing = IdempotencyKey::query()
                        ->where('tenant_id', $tenantId)
                        ->where('route', $route)
                        ->where('key', $key)
                        ->lockForUpdate()
                        ->first();

                    if ($existing && $existing->expires_at->isFuture()) {
                        return $this->replay($existing, $requestHash);
                    }

                    $existing?->delete();

                    $record = IdempotencyKey::create([
                        'tenant_id' => $tenantId,
                        'route' => $route,
                        'key' => $key,
                        'request_hash' => $requestHash,
                        'expires_at' => now()->addHours(24),
                    ]);

                    $order = $this->createOrder->handle($data, $actor);
                    $result = $makeResponse($order);

                    $record->update([
                        'response_status' => 201,
                        'response_body' => $result['body'],
                        'order_id' => $order->id,
                    ]);

                    return ['status' => 201, 'body' => $result['body'], 'replayed' => false];
                });
            } catch (QueryException $exception) {
                if (! str_contains($exception->getMessage(), 'idempotency_keys_tenant_route_key_unique')) {
                    throw $exception;
                }

                $existing = IdempotencyKey::query()
                    ->where('tenant_id', $tenantId)
                    ->where('route', $route)
                    ->where('key', $key)
                    ->first();

                if ($existing && $existing->expires_at->isFuture()) {
                    return $this->replay($existing, $requestHash);
                }

                if ($attempt === 1) {
                    throw $exception;
                }
            }
        }

        throw new \LogicException('No se pudo resolver la clave de idempotencia.');
    }

    /** @throws JsonException */
    private function requestHash(array $data, string $route): string
    {
        $items = collect($data['items'])
            ->groupBy(fn (array $item): int => (int) $item['product_id'])
            ->map(fn ($lines, $productId): array => [
                'product_id' => (int) $productId,
                'quantity' => (int) $lines->sum('quantity'),
            ])
            ->sortKeys()
            ->values()
            ->all();

        $normalized = [
            'route' => $route,
            'customer_name' => trim($data['customer_name']),
            'customer_phone' => trim($data['customer_phone']),
            'payment_method' => $data['payment_method'],
            'items' => $items,
        ];
        if (! empty($data['customer_email'])) {
            $normalized['customer_email'] = mb_strtolower(trim($data['customer_email']), 'UTF-8');
        }

        return hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function replay(IdempotencyKey $record, string $requestHash): array
    {
        if (! hash_equals($record->request_hash, $requestHash)) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => 'Esta clave de idempotencia ya se usó con un contenido diferente.',
            ]);
        }

        if ($record->response_status === null || $record->response_body === null) {
            throw new \LogicException('La clave de idempotencia no contiene una respuesta completada.');
        }

        return ['status' => $record->response_status, 'body' => $record->response_body, 'replayed' => true];
    }
}
