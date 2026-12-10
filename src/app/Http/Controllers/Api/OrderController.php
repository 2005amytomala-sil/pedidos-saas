<?php

namespace App\Http\Controllers\Api;

use App\Actions\Orders\CreateIdempotentOrder;
use App\Actions\Orders\RecordOrderPayment;
use App\Actions\Orders\TransitionOrderStatus;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterPaymentRequest;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Requests\UpdateOrderStatusRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(): AnonymousResourceCollection
    {
        request()->validate(['status' => ['sometimes', Rule::enum(OrderStatus::class)], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $orders = Order::query()->with(['items.product', 'statusHistory.changedBy', 'paymentConfirmedBy'])->orderByDesc('id')
            ->when(request('status'), fn ($q, $status) => $q->where('status', $status))
            ->paginate((int) request('per_page', 15));

        return OrderResource::collection($orders);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreOrderRequest $request, CreateIdempotentOrder $createOrder)
    {
        $tenantId = (int) $request->user()->tenant_id;
        $result = $createOrder->handle(
            $tenantId,
            $request->header('Idempotency-Key'),
            $request->validated(),
            $request->user(),
            'orders.store.authenticated',
            fn ($order): array => ['body' => OrderResource::make($order)->response()->getData(true)],
        );

        return response()->json($result['body'], $result['status'], $result['replayed'] ? [
            'Idempotent-Replayed' => 'true',
            'Idempotent-Replay' => 'true', // Compatibilidad con clientes de la implementación inicial.
        ] : []);
    }

    /**
     * Display the specified resource.
     */
    public function show(Order $order): OrderResource
    {
        return OrderResource::make($order->load(['items.product', 'statusHistory.changedBy', 'paymentConfirmedBy']));
    }

    /**
     * Update the specified resource in storage.
     */
    public function updateStatus(UpdateOrderStatusRequest $request, Order $order, TransitionOrderStatus $transition)
    {
        $updated = $transition->handle($order, OrderStatus::from($request->validated('status')), $request->user());

        return OrderResource::make($updated);
    }

    public function registerPayment(RegisterPaymentRequest $request, Order $order, RecordOrderPayment $recordPayment): OrderResource
    {
        return OrderResource::make($recordPayment->handle(
            $order,
            $request->user(),
            $request->validated('reference'),
        ));
    }

    public function notifications(Order $order): JsonResponse
    {
        return response()->json([
            'data' => $order->notifications()->orderByDesc('id')->get([
                'id', 'event', 'destination', 'channel', 'recipient', 'status', 'attempts', 'error', 'sent_at', 'created_at',
            ]),
        ]);
    }

    public function receipt(Order $order): Response
    {
        $path = "receipts/{$order->tenant_id}/{$order->id}.html";
        abort_unless(Storage::disk('local')->exists($path), 404, 'El comprobante todavía se está generando.');

        return response(Storage::disk('local')->get($path), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'inline; filename="comprobante-'.$order->public_number.'.html"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
