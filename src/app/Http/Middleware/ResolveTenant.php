<?php

namespace App\Http\Middleware;

use App\Support\TenantContext;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenant
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('api');

        if (! $user instanceof Authenticatable) {
            abort(401);
        }

        $tokenTenantId = Auth::guard('api')->payload()->get('tenant_id');

        if ($tokenTenantId === null || (int) $tokenTenantId !== (int) $user->tenant_id) {
            abort(401, 'El tenant del token no coincide con el usuario.');
        }

        TenantContext::set($request, (int) $user->tenant_id);

        try {
            return $next($request);
        } finally {
            TenantContext::clear($request);
        }
    }
}
