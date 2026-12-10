<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Product;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductImageUploadTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function restaurant(string $slug, UserRole $role = UserRole::Admin): array
    {
        $tenant = Tenant::create(['name' => $slug, 'slug' => $slug]);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => $role->value,
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
            'role' => $role,
        ]);
        $product = Product::withoutGlobalScope(TenantScope::class)->create([
            'tenant_id' => $tenant->id,
            'name' => 'Producto '.$slug,
            'category' => 'Comida',
            'price' => '5.00',
            'available' => true,
        ]);

        return compact('tenant', 'user', 'product');
    }

    private function pngUpload(): UploadedFile
    {
        $bytes = file_get_contents(public_path('images/restaurants/pizza-margarita.jpg'));

        return UploadedFile::fake()->createWithContent('pizza.webp', $bytes);
    }

    public function test_admin_can_upload_replace_and_remove_a_product_image(): void
    {
        $restaurant = $this->restaurant('imagen-admin');
        $headers = ['Authorization' => 'Bearer '.auth('api')->login($restaurant['user'])];

        $first = $this->postJson('/api/products/'.$restaurant['product']->id.'/image', ['image' => $this->pngUpload()], $headers)->assertOk();
        $firstPath = $restaurant['product']->refresh()->image_path;
        $this->assertNotEmpty($firstPath);
        $first->assertJsonPath('data.has_custom_image', true);
        $this->assertStringStartsWith('products/'.$restaurant['tenant']->id.'/', $firstPath);
        $this->assertDatabaseHas('products', ['id' => $restaurant['product']->id, 'image_path' => $firstPath]);
        Storage::disk('public')->assertExists($firstPath);

        $second = $this->postJson('/api/products/'.$restaurant['product']->id.'/image', ['image' => $this->pngUpload()], $headers)->assertOk();
        $secondPath = $restaurant['product']->refresh()->image_path;
        $this->assertNotSame($firstPath, $secondPath);
        $this->assertDatabaseHas('products', ['id' => $restaurant['product']->id, 'image_path' => $secondPath]);
        Storage::disk('public')->assertMissing($firstPath);

        $this->deleteJson('/api/products/'.$restaurant['product']->id.'/image', [], $headers)->assertOk()
            ->assertJsonPath('data.has_custom_image', false);
        $this->assertDatabaseHas('products', ['id' => $restaurant['product']->id, 'image_path' => null]);
        Storage::disk('public')->assertMissing($secondPath);
    }

    public function test_upload_rejects_invalid_and_oversized_files(): void
    {
        $restaurant = $this->restaurant('imagen-validacion');
        $headers = ['Authorization' => 'Bearer '.auth('api')->login($restaurant['user'])];

        $this->postJson('/api/products/'.$restaurant['product']->id.'/image', [
            'image' => UploadedFile::fake()->createWithContent('not-image.txt', 'contenido de texto'),
        ], $headers)->assertUnprocessable();

        $this->postJson('/api/products/'.$restaurant['product']->id.'/image', [
            'image' => UploadedFile::fake()->createWithContent('large.jpg', str_repeat('x', 2 * 1024 * 1024 + 1)),
        ], $headers)->assertUnprocessable();

        $this->assertDatabaseHas('products', ['id' => $restaurant['product']->id, 'image_path' => null]);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_upload_is_limited_to_admin_and_the_product_tenant(): void
    {
        $first = $this->restaurant('imagen-tenant-a');
        $second = $this->restaurant('imagen-tenant-b');
        $employee = $this->restaurant('imagen-empleado', UserRole::Empleado);

        $adminA = ['Authorization' => 'Bearer '.auth('api')->login($first['user'])];
        $employeeHeaders = ['Authorization' => 'Bearer '.auth('api')->login($employee['user'])];

        $this->postJson('/api/products/'.$second['product']->id.'/image', ['image' => $this->pngUpload()], $adminA)
            ->assertNotFound();
        $this->postJson('/api/products/'.$employee['product']->id.'/image', ['image' => $this->pngUpload()], $employeeHeaders)
            ->assertForbidden();

        $this->assertDatabaseHas('products', ['id' => $second['product']->id, 'image_path' => null]);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
