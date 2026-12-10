<?php

namespace App\Http\Controllers\Api;

use App\Actions\SaveProduct;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ProductController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(): AnonymousResourceCollection
    {
        return ProductResource::collection(Product::query()->orderBy('id')->get());
    }

    public function store(StoreProductRequest $request, SaveProduct $saveProduct): JsonResponse
    {
        $product = $saveProduct->create($request->validated(), $request->user());

        return ProductResource::make($product)->response()->setStatusCode(201);
    }

    public function show(Product $product): ProductResource
    {
        return ProductResource::make($product);
    }

    public function update(UpdateProductRequest $request, Product $product, SaveProduct $saveProduct): ProductResource
    {
        $data = $request->validated();
        if ($data === []) {
            abort(422, 'Envía al menos un campo para actualizar.');
        }
        return ProductResource::make($saveProduct->update($product, $data, $request->user()));
    }

    public function destroy(Product $product): JsonResponse
    {
        DB::transaction(function () use ($product): void {
            $locked = Product::query()->lockForUpdate()->findOrFail($product->id);
            if ($locked->orderItems()->exists() || $locked->stockMovements()->exists()) {
                throw new ConflictHttpException('No se puede eliminar un producto que tiene pedidos o movimientos de inventario.');
            }
            $locked->delete();
        });

        return response()->json([], 204);
    }
}
