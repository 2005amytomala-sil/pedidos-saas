<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->public_number,
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'status' => $this->status->value,
            'total' => $this->total,
            'payment_method' => $this->payment_method->value,
            'payment_status' => $this->payment_status->value,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'payment_reference' => $this->payment_reference,
            'payment_confirmed_by' => $this->whenLoaded('paymentConfirmedBy', fn () => $this->paymentConfirmedBy?->only(['id', 'name'])),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id, 'product_id' => $item->product_id, 'product_name' => $item->product?->name,
                'quantity' => $item->quantity, 'unit_price' => $item->unit_price,
            ])),
            'status_history' => $this->whenLoaded('statusHistory', fn () => $this->statusHistory->map(fn ($event) => [
                'from' => $event->from_status?->value, 'to' => $event->to_status->value,
                'changed_by' => $event->changedBy?->only(['id', 'name']), 'changed_at' => $event->changed_at->toIso8601String(),
            ])),
        ];
    }
}
