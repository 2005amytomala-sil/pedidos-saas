<?php

namespace App\Models;

use App\Enums\StockMovementType;
use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['tenant_id', 'product_id', 'order_id', 'user_id', 'tipo', 'cantidad', 'stock_resultante', 'fecha'])]
class StockMovement extends Model
{
    use HasTenantScope;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'tipo' => StockMovementType::class,
            'cantidad' => 'integer',
            'stock_resultante' => 'integer',
            'fecha' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
