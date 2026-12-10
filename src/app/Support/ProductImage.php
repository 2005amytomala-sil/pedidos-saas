<?php

namespace App\Support;

use Illuminate\Support\Str;

class ProductImage
{
    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    public static function url(string $productName): ?string
    {
        $directory = public_path('images/restaurants');
        $normalizedName = Str::slug($productName);

        if ($normalizedName === '' || ! is_dir($directory)) {
            return null;
        }

        $files = glob($directory.'/*') ?: [];
        usort($files, static function (string $left, string $right): int {
            $leftPriority = array_search(strtolower(pathinfo($left, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
            $rightPriority = array_search(strtolower(pathinfo($right, PATHINFO_EXTENSION)), self::EXTENSIONS, true);

            return ($leftPriority === false ? PHP_INT_MAX : $leftPriority)
                <=> ($rightPriority === false ? PHP_INT_MAX : $rightPriority);
        });

        foreach ($files as $file) {
            if (! is_file($file) || ! in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
                continue;
            }

            if (Str::slug(pathinfo($file, PATHINFO_FILENAME)) === $normalizedName) {
                return asset('images/restaurants/'.rawurlencode(basename($file)));
            }
        }

        return null;
    }
}
