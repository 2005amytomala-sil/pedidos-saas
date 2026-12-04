<?php

namespace App\Models\Scopes;

use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Http\Request;

class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenantId = TenantContext::tenantId(app(Request::class));

        if ($tenantId === null) {
            $builder->whereNull($model->qualifyColumn('tenant_id'));

            return;
        }

        $builder->where($model->qualifyColumn('tenant_id'), $tenantId);
    }
}
