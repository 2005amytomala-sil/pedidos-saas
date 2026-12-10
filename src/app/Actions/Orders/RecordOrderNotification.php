<?php

namespace App\Actions\Orders;

use App\Jobs\SendOrderNotification;
use App\Models\Order;
use App\Models\OrderNotification;

class RecordOrderNotification
{
    public function record(Order $order, string $event, string $destination): OrderNotification
    {
        $recipient = $order->customer_email;
        $notification = OrderNotification::query()->firstOrCreate(
            [
                'tenant_id' => $order->tenant_id,
                'order_id' => $order->id,
                'event' => $event,
                'destination' => $destination,
            ],
            [
                'channel' => $recipient ? 'correo' : 'registro',
                'recipient' => $recipient,
                'status' => $recipient ? 'pendiente' : 'omitida',
                'error' => $recipient ? null : 'El cliente no proporcionó un correo electrónico.',
            ],
        );

        if ($notification->wasRecentlyCreated && $recipient) {
            SendOrderNotification::dispatch((int) $order->id, (int) $order->tenant_id)->afterCommit();
        }

        return $notification;
    }
}
