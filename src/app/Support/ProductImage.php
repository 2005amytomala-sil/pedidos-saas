<?php

namespace App\Support;

use App\Models\Product;
use FilesystemIterator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class ProductImage
{
    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    public static function url(Product|string $product): ?string
    {
        if ($product instanceof Product && $product->image_path) {
            $tenantPrefix = 'products/'.$product->tenant_id.'/';
            if (str_starts_with($product->image_path, $tenantPrefix)
                && Storage::disk('public')->exists($product->image_path)) {
                return Storage::disk('public')->url($product->image_path);
            }
        }

        $directory = public_path('images/restaurants');
        if (! is_dir($directory)) {
            return null;
        }

        $files = iterator_to_array(new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        ), false);
        usort($files, static function (\SplFileInfo $left, \SplFileInfo $right): int {
            $leftPriority = array_search(strtolower($left->getExtension()), self::EXTENSIONS, true);
            $rightPriority = array_search(strtolower($right->getExtension()), self::EXTENSIONS, true);

            return ($leftPriority === false ? PHP_INT_MAX : $leftPriority)
                <=> ($rightPriority === false ? PHP_INT_MAX : $rightPriority);
        });

        $name = $product instanceof Product ? $product->name : $product;
        $expected = self::normalize($name, false);
        $expectedLoose = self::normalize($name, true);
        $match = null;

        foreach ($files as $file) {
            if (! $file->isFile() || ! in_array(strtolower($file->getExtension()), self::EXTENSIONS, true)) {
                continue;
            }

            $fileName = self::normalize($file->getBasename('.'.$file->getExtension()), false);
            if ($fileName === $expected) {
                $match = $file;
                break;
            }
            if ($match === null && $fileName === $expectedLoose) {
                $match = $file;
            }
        }

        if ($match === null) {
            return null;
        }

        $relative = str_replace('\\', '/', substr($match->getPathname(), strlen($directory) + 1));
        $encoded = implode('/', array_map('rawurlencode', explode('/', $relative)));

        return asset('images/restaurants/'.$encoded);
    }

    private static function normalize(string $value, bool $ignoreConnectors): string
    {
        $slug = Str::slug(Str::ascii(mb_strtolower($value, 'UTF-8')));
        if ($ignoreConnectors) {
            $slug = preg_replace('/(?:^|-)(?:de|del|y)(?=-|$)/', '-', $slug) ?? $slug;
            $slug = trim(preg_replace('/-+/', '-', $slug) ?? $slug, '-');
        }

        return $slug;
    }
}
