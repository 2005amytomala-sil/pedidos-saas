<?php

namespace App\Http\Controllers\Api;

use App\Actions\Orders\CreateIdempotentOrder;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolvePublicRestaurant;
use App\Http\Requests\StoreOrderRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\Tenant;
use App\Support\ProductImage;
use App\Support\RestaurantTheme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicRestaurantController extends Controller
{
    public function menu(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'category' => ['sometimes', 'string', 'max:100'],
            'search' => ['sometimes', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        /** @var Tenant $tenant */
        $tenant = $request->attributes->get(ResolvePublicRestaurant::ATTRIBUTE);
        $available = Product::query()->where('available', true);
        $categories = (clone $available)->whereNotNull('category')->distinct()->orderBy('category')->pluck('category')->values();
        $query = clone $available;

        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($builder) use ($term): void {
                $builder->where('name', 'ILIKE', $term)
                    ->orWhere('description', 'ILIKE', $term)
                    ->orWhere('category', 'ILIKE', $term);
            });
        }
        $page = $query->orderBy('id')->paginate((int) ($filters['per_page'] ?? 12));

        return response()->json([
            'restaurant' => [
                'name' => $tenant->name,
                'colors' => RestaurantTheme::colors($tenant),
            ],
            'categories' => $categories,
            'products' => collect($page->items())->map(fn (Product $product): array => $product->only([
                'id', 'name', 'category', 'description', 'price',
            ]) + [
                'image_url' => ProductImage::url($product->name),
                'stock_status' => $this->stockStatus($product->stock),
            ])->values(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'has_more' => $page->hasMorePages(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(StoreOrderRequest $request, CreateIdempotentOrder $createOrder): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->attributes->get(ResolvePublicRestaurant::ATTRIBUTE);
        $result = $createOrder->handle(
            (int) $tenant->id,
            $request->header('Idempotency-Key'),
            $request->validated(),
            null,
            'orders.store.public',
            fn ($order): array => ['body' => [
                'message' => 'Tu pedido fue recibido.',
                'order_number' => $order->public_number,
                'payment_method' => $order->payment_method->value,
                'payment_status' => $order->payment_status->value,
            ]],
        );

        return response()->json($result['body'], $result['status'], $result['replayed'] ? [
            'Idempotent-Replayed' => 'true',
            'Idempotent-Replay' => 'true', // Compatibilidad con clientes de la implementación inicial.
        ] : []);
    }

    public function availability(Request $request): JsonResponse
    {
        $input = $request->validate([
            'product_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000'],
        ]);
        $product = Product::query()->where('available', true)->findOrFail($input['product_id']);
        $canOrder = $product->stock === null || $product->stock >= $input['quantity'];

        return response()->json([
            'can_order' => $canOrder,
            'message' => $canOrder ? null : 'No hay unidades suficientes para esa cantidad.',
            'stock_status' => $this->stockStatus($product->stock),
        ], $canOrder ? 200 : 409);
    }

    public function track(string $slug, string $orderNumber): JsonResponse
    {
        $order = Order::query()->where('public_number', $orderNumber)->firstOrFail();

        return response()->json([
            'order_number' => $order->public_number,
            'status' => $order->status->value,
            'payment_method' => $order->payment_method->value,
            'payment_status' => $order->payment_status->value,
            'paid_at' => $order->paid_at?->toIso8601String(),
        ]);
    }

    private function stockStatus(?int $stock): string
    {
        return match (true) {
            $stock === 0 => 'agotado',
            $stock !== null && $stock <= 5 => 'ultimas_unidades',
            default => 'disponible',
        };
    }
}
