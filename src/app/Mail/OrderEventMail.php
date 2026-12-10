<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;

class OrderEventMail extends Mailable
{
    use Queueable;

    /** @param array<int, array{name: string, quantity: int, unit_price: string}> $items */
    public function __construct(
        public readonly string $restaurantName,
        public readonly string $orderNumber,
        public readonly string $event,
        public readonly string $destination,
        public readonly string $paymentStatus,
        public readonly string $total,
        public readonly array $items,
    ) {}

    public function build(): self
    {
        return $this->subject("Actualización de tu pedido {$this->orderNumber}")
            ->view('emails.order-notification');
    }
}
