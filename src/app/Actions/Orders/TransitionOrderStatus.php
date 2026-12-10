<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Jobs\GenerateOrderReceipt;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TransitionOrderStatus
{
    public function handle(Order $boundOrder, OrderStatus $target, User $actor): Order
    {
        return DB::transaction(function () use ($boundOrder, $target, $actor): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($boundOrder->id);
            $from = $order->status;

            if ($target === OrderStatus::Cancelado && $actor->role !== UserRole::Admin) {
                throw new AccessDeniedHttpException;
            }

            if ($from === $target) {
                return $order->load(['items.product', 'statusHistory.changedBy', 'paymentConfirmedBy']);
            }

            if ($target === OrderStatus::Cancelado) {
                if (! in_array($from, [OrderStatus::Recibido, OrderStatus::Confirmado], true)) {
                    throw new ConflictHttpException('No se puede cancelar el pedido en este estado.');
                }
            } else {
                $next = match ($from) {
                    OrderStatus::Recibido => OrderStatus::Confirmado,
                    OrderStatus::Confirmado => OrderStatus::EnPreparacion,
                    OrderStatus::EnPreparacion => OrderStatus::Listo,
                    OrderStatus::Listo => OrderStatus::Entregado,
                    default => null,
                };
                if ($target !== $next) {
                    throw new ConflictHttpException('TransiciÃ³n de estado no permitida.');
                }
                if ($target === OrderStatus::EnPreparacion
                    && $order->payment_method === PaymentMethod::Transferencia
                    && $order->payment_status !== PaymentStatus::Pagado) {
                    throw new ConflictHttpException('Confirma el pago de la transferencia antes de preparar el pedido.');
                }
                if ($target === OrderStatus::Entregado
                    && $order->payment_method === PaymentMethod::Efectivo
                    && $order->payment_status !== PaymentStatus::Pagado) {
                    throw new ConflictHttpException('Registra el pago en efectivo antes de entregar el pedido.');
                }
            }

            if ($target === OrderStatus::Cancelado) {
                $items = $order->items()->orderBy('product_id')->get();
                $products = Product::query()->whereIn('id', $items->pluck('product_id'))
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                foreach ($items as $item) {
                    $product = $products->get($item->product_id);
                    if ($product->stock !== null) {
                        $product->increment('stock', $item->quantity);
                        $product->refresh();
                    }
                    StockMovement::create([
                        'product_id' => $product->id,
                        'order_id' => $order->id,
                        'user_id' => $actor->id,
                        'tipo' => StockMovementType::Cancelacion,
                        'cantidad' => $item->quantity,
                        'stock_resultante' => $product->stock,
                    ]);
                }

                if ($order->payment_status === PaymentStatus::Pagado) {
                    $order->payment_status = PaymentStatus::Reembolsado;
                }
            }

            $order->update(['status' => $target]);
            OrderStatusHistory::create([
                'order_id' => $order->id,
                'changed_by' => $actor->id,
                'from_status' => $from,
                'to_status' => $target,
                'changed_at' => now(),
            ]);

            $notificationEvent = $target === OrderStatus::Cancelado ? 'pedido_cancelado' : 'estado_cambiado';
            app(RecordOrderNotification::class)->record($order, $notificationEvent, $target->value);
            GenerateOrderReceipt::dispatch((int) $order->id, (int) $order->tenant_id)->afterCommit();

            return $order->load(['items.product', 'statusHistory.changedBy', 'paymentConfirmedBy']);
        });
    }
}
