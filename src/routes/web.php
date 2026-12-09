<?php

use App\Http\Controllers\PublicMenuPageController;
use App\Models\Tenant;
use App\Support\RestaurantTheme;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    $restaurants = Tenant::query()
        ->orderBy('name')
        ->get(['name', 'slug', 'primary_color', 'background_color', 'surface_color', 'text_color']);

    return view('home', ['restaurants' => $restaurants, 'themes' => $restaurants->mapWithKeys(
        fn (Tenant $tenant): array => [$tenant->slug => RestaurantTheme::colors($tenant)],
    )]);
});

$themeForSlug = static function (?string $slug): array {
    $tenant = $slug ? Tenant::query()->where('slug', $slug)->first() : null;

    return $tenant ? RestaurantTheme::colors($tenant) : [
        'primary' => '#0B2A4A',
        'background' => '#F2F6FA',
        'surface' => '#FFFFFF',
        'text' => '#172033',
    ];
};

Route::get('/panel/login', function (\Illuminate\Http\Request $request) use ($themeForSlug) {
    $colors = $themeForSlug($request->query('restaurant') ?: $request->cookie('restaurant_theme'));

    return view('panel.login', compact('colors'));
})->name('panel.login');

Route::get('/panel', function (\Illuminate\Http\Request $request) use ($themeForSlug) {
    $colors = $themeForSlug($request->cookie('restaurant_theme'));

    return view('panel.index', compact('colors'));
})->name('panel');

Route::get('/{slug}', [PublicMenuPageController::class, 'show'])->name('public.menu');
