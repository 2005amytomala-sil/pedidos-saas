<?php

namespace App\Http\Resources;

use App\Support\ProductImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'category' => $this->category,
            'description' => $this->description,
            'price' => $this->price,
            'available' => $this->available,
            'stock' => $this->stock,
            'image_url' => ProductImage::url($this->resource),
            'has_custom_image' => (bool) $this->image_path,
        ];
    }
}
