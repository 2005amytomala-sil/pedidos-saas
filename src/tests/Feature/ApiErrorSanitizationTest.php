<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ApiErrorSanitizationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_api_403_404_and_422_responses_do_not_expose_debug_details(): void
    {
        $this->assertFalse((bool) config('app.debug'));

        $tenant = Tenant::create(['name' => 'Restaurante de errores', 'slug' => 'errores-api']);
        $employee = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Empleado de prueba',
            'email' => 'empleado@errores-api.test',
            'password' => 'password',
            'role' => UserRole::Empleado,
        ]);
        $token = auth('api')->login($employee);

        $this->assertSanitizedApiError(
            $this->withToken($token)->postJson('/api/products', [
                'name' => 'Producto no autorizado',
                'category' => 'Prueba',
                'price' => 1,
            ]),
            403,
        );

        $this->assertSanitizedApiError(
            $this->getJson('/api/public/restaurants/no-existe/menu'),
            404,
        );

        $this->assertSanitizedApiError(
            $this->postJson('/api/public/restaurants/errores-api/orders', []),
            422,
        );
    }

    private function assertSanitizedApiError(TestResponse $response, int $status): void
    {
        $response->assertStatus($status)->assertJsonMissingPath('exception')
            ->assertJsonMissingPath('file')->assertJsonMissingPath('line')
            ->assertJsonMissingPath('trace');
    }
}
