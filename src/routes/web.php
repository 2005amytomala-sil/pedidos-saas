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

Route::view('/panel/login', 'panel.login')->name('panel.login');
Route::view('/panel', 'panel.index')->name('panel');

Route::get('/{slug}', [PublicMenuPageController::class, 'show'])->name('public.menu');
