<?php

namespace App\Actions;

use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class SaveProduct
{
    public function create(array $data, User $actor): Product
    {
        return DB::transaction(function () use ($data, $actor): Product {
            $product = Product::create($data);
            if ($product->stock !== null) {
                $this->recordAdjustment($product, $product->stock, $actor);
            }

            return $product;
        });
    }

    public function update(Product $boundProduct, array $data, User $actor): Product
    {
        return DB::transaction(function () use ($boundProduct, $data, $actor): Product {
            $product = Product::query()->lockForUpdate()->findOrFail($boundProduct->id);
            $stockProvided = array_key_exists('stock', $data);
            $oldStock = $product->stock;
            $product->update($data);

            if ($stockProvided && $oldStock !== $product->stock) {
                $quantity = match (true) {
                    $oldStock === null && $product->stock !== null => $product->stock,
                    $oldStock !== null && $product->stock !== null => $product->stock - $oldStock,
                    default => 0,
                };
                $this->recordAdjustment($product, $quantity, $actor);
            }

            return $product->refresh();
        });
    }

    private function recordAdjustment(Product $product, int $quantity, User $actor): void
    {
        StockMovement::create([
            'product_id' => $product->id,
            'user_id' => $actor->id,
            'tipo' => StockMovementType::Ajuste,
            'cantidad' => $quantity,
            'stock_resultante' => $product->stock,
        ]);
    }
}
