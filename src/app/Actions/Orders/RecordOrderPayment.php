<?php

namespace App\Actions\Orders;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class RecordOrderPayment
{
    public function handle(Order $boundOrder, User $actor, ?string $reference): Order
    {
        return DB::transaction(function () use ($boundOrder, $actor, $reference): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($boundOrder->id);

            if ($order->status->value === 'cancelado') {
                throw new ConflictHttpException('No se puede registrar el pago de un pedido cancelado.');
            }

            if ($order->payment_status === PaymentStatus::Pagado) {
                return $order->load(['items.product', 'statusHistory.changedBy', 'paymentConfirmedBy']);
            }

            if ($order->payment_status === PaymentStatus::Reembolsado) {
                throw new ConflictHttpException('El pago de este pedido ya fue reembolsado.');
            }

            $order->update([
                'payment_status' => PaymentStatus::Pagado,
                'paid_at' => now(),
                'payment_reference' => $reference,
                'payment_confirmed_by' => $actor->id,
            ]);

            return $order->load(['items.product', 'statusHistory.changedBy', 'paymentConfirmedBy']);
        });
    }
}
