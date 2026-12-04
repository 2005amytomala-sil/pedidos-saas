<?php

namespace App\Actions\Orders;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\OrderStatusHistory;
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
            if ($target === OrderStatus::Cancelado) {
                if ($actor->role !== UserRole::Admin) {
                    throw new AccessDeniedHttpException;
                }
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
                    throw new ConflictHttpException('Transición de estado no permitida.');
                }
            }
            $order->update(['status' => $target]);
            OrderStatusHistory::create(['order_id' => $order->id, 'changed_by' => $actor->id, 'from_status' => $from, 'to_status' => $target, 'changed_at' => now()]);

            return $order->load(['items.product', 'statusHistory.changedBy']);
        });
    }
}
