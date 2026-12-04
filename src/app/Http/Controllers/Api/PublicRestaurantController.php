<?php

namespace App\Http\Controllers\Api;

use App\Actions\Orders\CreateOrder;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolvePublicRestaurant;
use App\Http\Requests\StoreOrderRequest;
use App\Models\Product;
use App\Models\Tenant;
use App\Support\RestaurantTheme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicRestaurantController extends Controller
{
    public function menu(Request $request): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get(ResolvePublicRestaurant::ATTRIBUTE);

        return response()->json([
            'restaurant' => [
                'name' => $tenant->name,
                'colors' => RestaurantTheme::colors($tenant),
            ],
            'products' => Product::query()
                ->where('available', true)
                ->orderBy('id')
                ->get(['id', 'name', 'description', 'price']),
        ]);
    }

    public function store(StoreOrderRequest $request, CreateOrder $createOrder): JsonResponse
    {
        $order = $createOrder->handle($request->validated(), null);

        return response()->json([
            'message' => 'Tu pedido fue recibido.',
            'order_number' => $order->public_number,
        ], 201);
    }
}
