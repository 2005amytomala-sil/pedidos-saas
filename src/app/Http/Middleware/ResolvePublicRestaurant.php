<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolvePublicRestaurant
{
    public const ATTRIBUTE = 'pedidos_saas.public_restaurant';

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Tenant::query()->where('slug', $request->route('slug'))->firstOrFail();
        $request->attributes->set(self::ATTRIBUTE, $tenant);
        TenantContext::set($request, (int) $tenant->id);

        try {
            return $next($request);
        } finally {
            TenantContext::clear($request);
            $request->attributes->remove(self::ATTRIBUTE);
        }
    }
}
