<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\RestaurantTheme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $guard = Auth::guard('api');
        $token = $guard->attempt($credentials);

        if (! $token) {
            return response()->json(['message' => 'Credenciales incorrectas.'], 401);
        }

        $tenantSlug = $guard->user()->tenant->slug;

        return response()->json([
            'access_token' => $token,
            'token_type' => 'bearer',
            'expires_in' => $guard->factory()->getTTL() * 60,
        ])->withCookie(cookie('restaurant_theme', Crypt::encrypt($tenantSlug, false), $guard->factory()->getTTL(), '/', null, $request->isSecure(), true, false, 'lax'));
    }

    public function me(): JsonResponse
    {
        $user = Auth::guard('api')->user();
        $tenant = $user->tenant;

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'role' => $user->role->value,
            'restaurant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'colors' => RestaurantTheme::colors($tenant),
            ],
        ]);
    }

    public function logout(): JsonResponse
    {
        Auth::guard('api')->logout();

        return response()->json(['message' => 'Sesión cerrada.'])
            ->withCookie(cookie()->forget('restaurant_theme'));
    }
}
