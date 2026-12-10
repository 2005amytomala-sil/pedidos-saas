<?php

namespace App\Models;

use App\Models\Concerns\HasTenantScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['tenant_id', 'order_id', 'event', 'destination', 'channel', 'recipient', 'status', 'attempts', 'error', 'sent_at'])]
class OrderNotification extends Model
{
    use HasTenantScope;

    protected function casts(): array
    {
        return ['sent_at' => 'immutable_datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
