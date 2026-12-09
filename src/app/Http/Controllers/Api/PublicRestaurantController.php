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
            ]))->values(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'has_more' => $page->hasMorePages(),
                'total' => $page->total(),
            ],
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
