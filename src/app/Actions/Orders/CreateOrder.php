<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateOrder
{
    public function handle(array $data, ?User $actor): Order
    {
        return DB::transaction(function () use ($data, $actor): Order {
            $ids = collect($data['items'])->pluck('product_id')->unique()->values();
            $products = Product::query()->whereIn('id', $ids)->where('available', true)->lockForUpdate()->get()->keyBy('id');
            if ($products->count() !== $ids->count()) {
                throw ValidationException::withMessages(['items' => 'Uno o más productos no existen, no están disponibles o pertenecen a otro restaurante.']);
            }

            $totalCents = 0;
            $lines = [];
            foreach ($data['items'] as $item) {
                $product = $products->get($item['product_id']);
                [$whole, $fraction] = array_pad(explode('.', (string) $product->price, 2), 2, '00');
                $cents = ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
                $totalCents += $cents * $item['quantity'];
                $lines[] = ['product_id' => $product->id, 'quantity' => $item['quantity'], 'unit_price' => $product->price];
            }
            if ($totalCents > 9999999999) {
                throw ValidationException::withMessages(['items' => 'El total excede el máximo permitido.']);
            }

            $order = Order::create([
                'customer_name' => $data['customer_name'], 'customer_phone' => $data['customer_phone'],
                'status' => OrderStatus::Recibido, 'total' => number_format($totalCents / 100, 2, '.', ''),
                'public_number' => Str::upper(Str::random(12)),
            ]);
            foreach ($lines as $line) {
                $order->items()->create($line);
            }
            OrderStatusHistory::create([
                'order_id' => $order->id, 'changed_by' => $actor?->id, 'from_status' => null,
                'to_status' => OrderStatus::Recibido, 'changed_at' => now(),
            ]);

            return $order->load(['items.product', 'statusHistory.changedBy']);
        });
    }
}
