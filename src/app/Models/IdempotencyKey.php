<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

#[Fillable(['tenant_id', 'route', 'key', 'request_hash', 'response_status', 'response_body', 'order_id', 'expires_at'])]
class IdempotencyKey extends Model
{
    use Prunable;

    public $timestamps = false;

    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<=', now());
    }

    protected function casts(): array
    {
        return [
            'response_body' => 'array',
            'created_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }
}
