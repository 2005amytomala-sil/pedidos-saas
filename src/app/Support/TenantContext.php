<?php

namespace App\Support;

use Illuminate\Http\Request;

class TenantContext
{
    public const ATTRIBUTE = 'pedidos_saas.tenant_id';

    public static function tenantId(Request $request): ?int
    {
        $tenantId = $request->attributes->get(self::ATTRIBUTE);

        return $tenantId === null ? null : (int) $tenantId;
    }

    public static function set(Request $request, int $tenantId): void
    {
        $request->attributes->set(self::ATTRIBUTE, $tenantId);
    }

    public static function clear(Request $request): void
    {
        $request->attributes->remove(self::ATTRIBUTE);
    }
}
