<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Support\Facades\Route;

Route::get('/estado', function () {
    return response()->json([
        'estado' => 'ok',
        'servicio' => 'pedidos-saas-api',
    ]);
});

Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1')
        ->name('auth.login');

    Route::middleware('auth:api')->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('auth.logout');
    });
});

Route::middleware(['auth:api', ResolveTenant::class])->group(function () {
    Route::get('/products', [ProductController::class, 'index'])
        ->middleware(RequireRole::class.':admin,empleado')
        ->name('products.index');

    Route::get('/products/{product}', [ProductController::class, 'show'])
        ->middleware(RequireRole::class.':admin,empleado')
        ->name('products.show');

    Route::post('/products', [ProductController::class, 'store'])
        ->middleware(RequireRole::class.':admin')
        ->name('products.store');
});
