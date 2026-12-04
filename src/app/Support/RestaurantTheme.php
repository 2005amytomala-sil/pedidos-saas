<?php

namespace App\Support;

use App\Models\Tenant;

class RestaurantTheme
{
    public static function colors(Tenant $tenant): array
    {
        return [
            'primary' => self::safe($tenant->primary_color, '#0B2A4A'),
            'background' => self::safe($tenant->background_color, '#F2F6FA'),
            'surface' => self::safe($tenant->surface_color, '#FFFFFF'),
            'text' => self::safe($tenant->text_color, '#172033'),
        ];
    }

    private static function safe(?string $color, string $fallback): string
    {
        return is_string($color) && preg_match('/\A#[0-9A-Fa-f]{6}\z/', $color) === 1
            ? strtoupper($color)
            : $fallback;
    }
}
