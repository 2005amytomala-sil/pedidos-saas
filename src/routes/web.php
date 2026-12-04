<?php

use App\Http\Controllers\PublicMenuPageController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/{slug}', [PublicMenuPageController::class, 'show'])->name('public.menu');
