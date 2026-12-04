<?php

use Illuminate\Support\Facades\Route;

Route::get('/estado', function () {
    return response()->json([
        'estado' => 'ok',
        'servicio' => 'pedidos-saas-api',
    ]);
});
