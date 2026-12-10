<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\StockMovementType;
use App\Jobs\GenerateOrderReceipt;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateOrder
{
    public function __construct(private readonly RecordOrderNotification $recordNotification) {}

    public function handle(array $data, ?User $actor): Order
    {
        return DB::transaction(function () use ($data, $actor): Order {
            $quantities = collect($data['items'])
                ->groupBy('product_id')
                ->map(fn ($lines): int => (int) $lines->sum('quantity'));
            $ids = $quantities->keys()->sort()->values();
            $products = Product::query()->whereIn('id', $ids)->where('available', true)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            if ($products->count() !== $ids->count()) {
                throw ValidationException::withMessages([
                    'items' => 'Uno o mÃ¡s productos no existen, no estÃ¡n disponibles o pertenecen a otro restaurante.',
                ]);
            }

            $totalCents = 0;
            $lines = [];
            foreach ($quantities as $productId => $quantity) {
                $product = $products->get($productId);
                if ($product->stock !== null && $product->stock < $quantity) {
                    throw new HttpResponseException(response()->json([
                        'message' => "Stock insuficiente para {$product->name}: solicitado {$quantity}, disponible {$product->stock}.",
                        'product_id' => $product->id,
                        'requested' => $quantity,
                        'available' => $product->stock,
                    ], 409));
                }

                [$whole, $fraction] = array_pad(explode('.', (string) $product->price, 2), 2, '00');
                $cents = ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
                $totalCents += $cents * $quantity;
                $lines[] = ['product_id' => $product->id, 'quantity' => $quantity, 'unit_price' => $product->price];
            }

            if ($totalCents > 9999999999) {
                throw ValidationException::withMessages(['items' => 'El total excede el mÃ¡ximo permitido.']);
            }

            $order = Order::create([
                'customer_name' => $data['customer_name'],
                'customer_phone' => $data['customer_phone'],
                'customer_email' => $data['customer_email'] ?? null,
                'status' => OrderStatus::Recibido,
                'total' => number_format($totalCents / 100, 2, '.', ''),
                'public_number' => Str::upper(Str::random(12)),
                'payment_method' => $data['payment_method'],
                'payment_status' => PaymentStatus::Pendiente,
            ]);

            foreach ($lines as $line) {
                $order->items()->create($line);
                $product = $products->get($line['product_id']);
                if ($product->stock !== null) {
                    $product->decrement('stock', $line['quantity']);
                    $product->refresh();
                }

                StockMovement::create([
                    'product_id' => $product->id,
                    'order_id' => $order->id,
                    'user_id' => $actor?->id,
                    'tipo' => StockMovementType::Venta,
                    'cantidad' => -$line['quantity'],
                    'stock_resultante' => $product->stock,
                ]);
            }

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'changed_by' => $actor?->id,
                'from_status' => null,
                'to_status' => OrderStatus::Recibido,
                'changed_at' => now(),
            ]);

            $this->recordNotification->record($order, 'pedido_recibido', OrderStatus::Recibido->value);
            GenerateOrderReceipt::dispatch((int) $order->id, (int) $order->tenant_id)->afterCommit();

            return $order->load(['items.product', 'statusHistory.changedBy', 'paymentConfirmedBy']);
        });
    }
}
