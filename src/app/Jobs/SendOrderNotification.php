<?php

namespace App\Jobs;

use App\Mail\OrderEventMail;
use App\Models\Order;
use App\Models\OrderNotification;
use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendOrderNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public readonly int $orderId, public readonly int $tenantId) {}

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [10, 20, 40];
    }

    public function handle(): void
    {
        $request = app(Request::class);
        $previousTenant = TenantContext::tenantId($request);
        TenantContext::set($request, $this->tenantId);

        try {
            $order = Order::query()->where('tenant_id', $this->tenantId)
                ->with(['tenant', 'items.product'])->findOrFail($this->orderId);
            $ids = OrderNotification::query()->where('tenant_id', $this->tenantId)
                ->where('order_id', $this->orderId)->where('status', 'pendiente')->orderBy('id')->pluck('id');

            foreach ($ids as $id) {
                $failure = DB::transaction(function () use ($id, $order): ?Throwable {
                    $notification = OrderNotification::query()->where('tenant_id', $this->tenantId)
                        ->where('order_id', $this->orderId)->lockForUpdate()->find($id);
                    if (! $notification || $notification->status !== 'pendiente') {
                        return null;
                    }

                    $notification->attempts++;
                    try {
                        Mail::to($notification->recipient)->send(new OrderEventMail(
                            restaurantName: $order->tenant->name,
                            orderNumber: $order->public_number,
                            event: $notification->event,
                            destination: $notification->destination,
                            paymentStatus: $order->payment_status->value,
                            total: (string) $order->total,
                            items: $order->items->map(fn ($item): array => [
                                'name' => (string) $item->product?->name,
                                'quantity' => (int) $item->quantity,
                                'unit_price' => (string) $item->unit_price,
                            ])->all(),
                        ));
                        $notification->status = 'enviada';
                        $notification->sent_at = now();
                        $notification->error = null;
                    } catch (Throwable $exception) {
                        $notification->error = mb_substr($exception->getMessage(), 0, 4000);
                        $notification->save();

                        return $exception;
                    }
                    $notification->save();

                    return null;
                });

                if ($failure) {
                    throw $failure;
                }
            }
        } finally {
            if ($previousTenant === null) {
                TenantContext::clear($request);
            } else {
                TenantContext::set($request, $previousTenant);
            }
        }
    }

    public function failed(Throwable $exception): void
    {
        $request = app(Request::class);
        $previousTenant = TenantContext::tenantId($request);
        TenantContext::set($request, $this->tenantId);
        try {
            OrderNotification::query()->where('tenant_id', $this->tenantId)->where('order_id', $this->orderId)
                ->where('status', 'pendiente')->update([
                    'status' => 'fallida',
                    'attempts' => max($this->attempts(), $this->tries),
                    'error' => mb_substr($exception->getMessage(), 0, 4000),
                    'updated_at' => now(),
                ]);
        } finally {
            if ($previousTenant === null) {
                TenantContext::clear($request);
            } else {
                TenantContext::set($request, $previousTenant);
            }
        }
    }
}
