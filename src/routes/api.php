<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\PublicRestaurantController;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\ResolvePublicRestaurant;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Support\Facades\Route;

Route::get('/estado', function () {
    return response()->json([
        'estado' => 'ok',
        'servicio' => 'pedidos-saas-api',
    ]);
});

Route::prefix('public/restaurants/{slug}')->group(function () {
    Route::get('/menu', [PublicRestaurantController::class, 'menu'])
        ->middleware(['throttle:60,1', ResolvePublicRestaurant::class])
        ->name('public.restaurants.menu');
    Route::get('/availability', [PublicRestaurantController::class, 'availability'])
        ->middleware(['throttle:60,1', ResolvePublicRestaurant::class])
        ->name('public.restaurants.availability');
    Route::post('/orders', [PublicRestaurantController::class, 'store'])
        ->middleware(['throttle:8,1', ResolvePublicRestaurant::class])
        ->name('public.restaurants.orders.store');
    Route::get('/orders/{orderNumber}', [PublicRestaurantController::class, 'track'])
        ->middleware(['throttle:60,1', ResolvePublicRestaurant::class])
        ->name('public.restaurants.orders.track');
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

    Route::middleware(RequireRole::class.':admin')->group(function () {
        Route::patch('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::post('/products/{product}/image', [ProductController::class, 'uploadImage'])->name('products.image.store');
        Route::delete('/products/{product}/image', [ProductController::class, 'removeImage'])->name('products.image.destroy');
        Route::delete('/products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
    });

    Route::middleware(RequireRole::class.':admin,empleado')->group(function () {
        Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
        Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
        Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::patch('/orders/{order}/status', [OrderController::class, 'updateStatus'])->name('orders.status');
        Route::post('/orders/{order}/payment', [OrderController::class, 'registerPayment'])->name('orders.payment');

        Route::apiResource('pedidos', OrderController::class)
            ->only(['index', 'store', 'show'])
            ->parameters(['pedidos' => 'order'])
            ->names([
                'index' => 'pedidos.index',
                'store' => 'pedidos.store',
                'show' => 'pedidos.show',
            ]);
        Route::put('/pedidos/{order}/estado', [OrderController::class, 'updateStatus'])->name('pedidos.estado');
        Route::post('/pedidos/{order}/pago', [OrderController::class, 'registerPayment'])->name('pedidos.pago');
        Route::get('/pedidos/{order}/notificaciones', [OrderController::class, 'notifications'])->name('pedidos.notificaciones');
        Route::get('/pedidos/{order}/comprobante', [OrderController::class, 'receipt'])->name('pedidos.comprobante');
    });
});
