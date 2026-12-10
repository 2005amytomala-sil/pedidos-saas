<?php

namespace App\Jobs;

use App\Models\Order;
use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class GenerateOrderReceipt implements ShouldQueue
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
            $html = view('receipts.order', compact('order'))->render();
            Storage::disk('local')->put($this->path(), $html);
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
        Log::error('No se pudo generar el comprobante del pedido.', [
            'tenant_id' => $this->tenantId,
            'order_id' => $this->orderId,
            'error' => $exception->getMessage(),
        ]);
    }

    public function path(): string
    {
        return "receipts/{$this->tenantId}/{$this->orderId}.html";
    }
}
