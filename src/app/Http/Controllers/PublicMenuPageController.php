<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Support\RestaurantTheme;
use Illuminate\Contracts\View\View;

class PublicMenuPageController extends Controller
{
    public function show(string $slug): View
    {
        $tenant = Tenant::query()->where('slug', $slug)->firstOrFail();

        return view('public.menu', [
            'slug' => $tenant->slug,
            'restaurantName' => $tenant->name,
            'colors' => RestaurantTheme::colors($tenant),
            'fromPanel' => request()->query('from') === 'panel',
        ]);
    }
}
