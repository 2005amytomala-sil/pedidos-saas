<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class RestaurantThemeRenderingTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->restaurant('La Perla', 'la-perla', '#0B2A4A', '#F2F6FA', '#172033');
        $this->restaurant('Don Mario', 'don-mario', '#C2410C', '#FFF7ED', '#292016');
    }

    public function test_public_menus_render_each_restaurants_database_theme_on_the_root_element(): void
    {
        $this->get('/la-perla')
            ->assertOk()
            ->assertSee('<html lang="es" style="--brand: #0B2A4A; --page: #F2F6FA; --surface: #FFFFFF; --ink: #172033">', false);

        $this->get('/don-mario')
            ->assertOk()
            ->assertSee('<html lang="es" style="--brand: #C2410C; --page: #FFF7ED; --surface: #FFFFFF; --ink: #292016">', false);
    }

    public function test_home_cards_login_and_staff_panel_render_the_selected_restaurant_theme(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('style="--brand: #0B2A4A"', false)
            ->assertSee('style="--brand: #C2410C"', false);

        $this->get('/panel/login?restaurant=don-mario')
            ->assertOk()
            ->assertSee('--brand: #C2410C', false)
            ->assertSee('background-color: var(--brand)', false)
            ->assertSee('Volver a restaurantes')
            ->assertDontSee('Volver al menú de')
            ->assertDontSee('href="/don-mario"', false);

        $this->get('/panel/login')
            ->assertOk()
            ->assertSee('Volver a restaurantes')
            ->assertDontSee('Volver al menú de');

        $this->withCookie('restaurant_theme', 'don-mario')
            ->get('/panel')
            ->assertOk()
            ->assertSee('<html lang="es" style="--brand: #C2410C; --page: #FFF7ED; --surface: #FFFFFF; --ink: #292016">', false);
    }

    public function test_successful_jwt_login_sets_the_server_side_theme_cookie(): void
    {
        $tenant = Tenant::where('slug', 'don-mario')->firstOrFail();
        User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Admin Don Mario',
            'email' => 'admin@don-mario.test',
            'password' => 'password',
            'role' => UserRole::Admin,
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'admin@don-mario.test',
            'password' => 'password',
        ])->assertOk()->assertCookie('restaurant_theme');
    }

    private function restaurant(string $name, string $slug, string $primary, string $background, string $text): Tenant
    {
        return Tenant::create([
            'name' => $name,
            'slug' => $slug,
            'primary_color' => $primary,
            'background_color' => $background,
            'surface_color' => '#FFFFFF',
            'text_color' => $text,
        ]);
    }
}
