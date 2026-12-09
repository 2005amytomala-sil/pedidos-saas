<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Restaurante de prueba',
            'slug' => 'restaurante-prueba',
        ]);

        $this->user = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Admin de prueba',
            'email' => 'admin@prueba.test',
            'password' => 'clave-de-prueba',
            'role' => UserRole::Admin,
        ]);
    }

    public function test_login_returns_a_signed_expiring_token_with_tenant_and_role_claims(): void
    {
        $response = $this->postJson('/api/auth/login', [
            'email' => $this->user->email,
            'password' => 'clave-de-prueba',
        ]);

        $response->assertOk()
            ->assertJsonPath('token_type', 'bearer')
            ->assertJsonPath('expires_in', 3600)
            ->assertJsonStructure(['access_token', 'token_type', 'expires_in']);

        $payload = JWTAuth::setToken($response->json('access_token'))->getPayload();

        $this->assertSame($this->tenant->id, $payload->get('tenant_id'));
        $this->assertSame('admin', $payload->get('role'));
        $this->assertGreaterThan(now()->timestamp, $payload->get('exp'));
    }

    public function test_login_requires_email_and_password_and_returns_json_validation_errors(): void
    {
        $this->postJson('/api/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_login_rejects_incorrect_credentials_with_json_401(): void
    {
        $this->postJson('/api/auth/login', [
            'email' => $this->user->email,
            'password' => 'incorrecta',
        ])
            ->assertUnauthorized()
            ->assertJsonStructure(['message']);
    }

    public function test_me_requires_a_token_and_returns_user_role_and_restaurant(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized();

        $token = auth('api')->login($this->user);

        $this->withToken($token)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', $this->user->email)
            ->assertJsonPath('role', 'admin')
            ->assertJsonPath('restaurant.name', $this->tenant->name)
            ->assertJsonPath('restaurant.slug', $this->tenant->slug)
            ->assertJsonPath('restaurant.colors.primary', '#0B2A4A')
            ->assertJsonMissingPath('user.password');
    }

    public function test_logout_invalidates_the_token(): void
    {
        $token = auth('api')->login($this->user);

        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_login_is_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.42'])
                ->postJson('/api/auth/login', [
                    'email' => $this->user->email,
                    'password' => 'incorrecta',
                ])
                ->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.42'])
            ->postJson('/api/auth/login', [
                'email' => $this->user->email,
                'password' => 'incorrecta',
            ])
            ->assertStatus(429)
            ->assertJsonStructure(['message']);
    }

    public function test_logout_without_a_token_returns_json_401(): void
    {
        $this->postJson('/api/auth/logout')->assertUnauthorized();
    }
}
