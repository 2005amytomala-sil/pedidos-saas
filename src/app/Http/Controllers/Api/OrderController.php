<?php

namespace App\Http\Controllers\Api;

use App\Actions\Orders\CreateOrder;
use App\Actions\Orders\RecordOrderPayment;
use App\Actions\Orders\TransitionOrderStatus;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Requests\UpdateOrderStatusRequest;
use App\Http\Requests\RegisterPaymentRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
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
    public function store(StoreOrderRequest $request, CreateOrder $createOrder)
    {
        $order = $createOrder->handle($request->validated(), $request->user());

        return OrderResource::make($order)->response()->setStatusCode(201);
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
}
