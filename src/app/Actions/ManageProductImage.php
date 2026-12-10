<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class ManageProductImage
{
    public function store(Product $boundProduct, UploadedFile $image, User $actor): Product
    {
        return DB::transaction(function () use ($boundProduct, $image, $actor): Product {
            $product = Product::query()->lockForUpdate()->findOrFail($boundProduct->id);
            abort_unless((int) $product->tenant_id === (int) $actor->tenant_id, 404);

            $extension = strtolower($image->extension());
            abort_unless(in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true), 422);
            $path = $image->storePubliclyAs(
                'products/'.$product->tenant_id,
                Str::uuid().'.'.$extension,
                'public',
            );
            if (! $path) {
                abort(500, 'No se pudo guardar la imagen del producto.');
            }

            $previous = $product->image_path;
            try {
                $product->update(['image_path' => $path]);
            } catch (Throwable $exception) {
                Storage::disk('public')->delete($path);
                throw $exception;
            }

            if ($previous && str_starts_with($previous, 'products/'.$product->tenant_id.'/')) {
                DB::afterCommit(fn () => Storage::disk('public')->delete($previous));
            }

            return $product->refresh();
        });
    }

    public function remove(Product $boundProduct, User $actor): Product
    {
        return DB::transaction(function () use ($boundProduct, $actor): Product {
            $product = Product::query()->lockForUpdate()->findOrFail($boundProduct->id);
            abort_unless((int) $product->tenant_id === (int) $actor->tenant_id, 404);
            $previous = $product->image_path;
            $product->update(['image_path' => null]);

            if ($previous && str_starts_with($previous, 'products/'.$product->tenant_id.'/')) {
                DB::afterCommit(fn () => Storage::disk('public')->delete($previous));
            }

            return $product->refresh();
        });
    }
}
