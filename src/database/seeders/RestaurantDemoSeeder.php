<?php

namespace Database\Seeders;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\Scopes\TenantScope;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RestaurantDemoSeeder extends Seeder
{
    public function run(): void
    {
        $restaurants = [
            [
                'name' => 'La Perla',
                'slug' => 'la-perla',
                'colors' => ['primary_color' => '#0B2A4A', 'background_color' => '#F2F6FA', 'surface_color' => '#FFFFFF', 'text_color' => '#172033'],
                'admin' => ['name' => 'Admin La Perla', 'email' => 'admin@la-perla.test'],
                'employee' => ['name' => 'Empleado La Perla', 'email' => 'empleado@la-perla.test'],
                'order_phone' => '+593990000001',
                'products' => [
                    'Ceviche de camarón' => ['description' => 'Camarón fresco con limón y cebolla.', 'price' => '8.50', 'stock' => null],
                    'Arroz marinero' => ['description' => 'Arroz con mariscos de la casa.', 'price' => '12.00', 'stock' => 4],
                    'Encocado de pescado' => ['description' => 'Pescado en salsa de coco.', 'price' => '11.50', 'stock' => 0],
                    'Ceviche mixto' => ['description' => 'Camarón y pescado con limón.', 'price' => '10.50', 'stock' => 12],
                ],
                'order_items' => [
                    'Ceviche de camarón' => 2,
                    'Arroz marinero' => 1,
                ],
            ],
            [
                'name' => 'Don Mario',
                'slug' => 'don-mario',
                'colors' => ['primary_color' => '#C2410C', 'background_color' => '#FFF7ED', 'surface_color' => '#FFFFFF', 'text_color' => '#292016'],
                'admin' => ['name' => 'Admin Don Mario', 'email' => 'admin@don-mario.test'],
                'employee' => ['name' => 'Empleado Don Mario', 'email' => 'empleado@don-mario.test'],
                'order_phone' => '+593990000002',
                'products' => [
                    'Pizza Margarita' => ['description' => 'Tomate, mozzarella y albahaca.', 'price' => '9.00', 'stock' => null],
                    'Pizza Pepperoni' => ['description' => 'Mozzarella y pepperoni.', 'price' => '11.00', 'stock' => 3],
                    'Pizza Hawaiana' => ['description' => 'Jamón y piña.', 'price' => '10.00', 'stock' => 0],
                    'Lasaña de carne' => ['description' => 'Lasaña horneada de la casa.', 'price' => '12.50', 'stock' => 15],
                ],
                'order_items' => [
                    'Pizza Pepperoni' => 1,
                    'Pizza Hawaiana' => 2,
                ],
            ],
        ];

        DB::transaction(function () use ($restaurants): void {
            foreach ($restaurants as $restaurant) {
                $tenant = Tenant::updateOrCreate(
                    ['slug' => $restaurant['slug']],
                    ['name' => $restaurant['name']] + $restaurant['colors'],
                );

                foreach ([[$restaurant['admin'], UserRole::Admin], [$restaurant['employee'], UserRole::Empleado]] as [$person, $role]) {
                    User::updateOrCreate(
                        ['email' => $person['email']],
                        [
                            'tenant_id' => $tenant->id,
                            'name' => $person['name'],
                            'password' => 'password',
                            'role' => $role,
                        ],
                    );
                }
                $admin = User::where('email', $restaurant['admin']['email'])->firstOrFail();

                $products = [];
                foreach ($restaurant['products'] as $name => $details) {
                    $products[$name] = Product::withoutGlobalScope(TenantScope::class)->updateOrCreate(
                        ['tenant_id' => $tenant->id, 'name' => $name],
                        [
                            'category' => match ($restaurant['slug']) {
                                'la-perla' => str_contains($name, 'Ceviche') ? 'Ceviches' : 'Platos fuertes',
                                default => str_contains($name, 'Pizza') ? 'Pizzas' : 'Pastas',
                            },
                            'description' => $details['description'],
                            'price' => $details['price'],
                            'available' => true,
                            'stock' => $details['stock'],
                        ],
                    );
                }

                $order = Order::withoutGlobalScope(TenantScope::class)->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'customer_phone' => $restaurant['order_phone']],
                    [
                        'customer_name' => 'Cliente de prueba',
                        'status' => OrderStatus::Recibido,
                        'total' => '0.00',
                        'payment_method' => 'efectivo',
                        'payment_status' => 'pendiente',
                        'paid_at' => null,
                        'payment_reference' => null,
                        'payment_confirmed_by' => null,
                    ],
                );
                if ($order->public_number === null) {
                    $order->update(['public_number' => Str::upper(Str::random(12))]);
                }

                // Rebuild this demo order's lines so repeated seeding stays deterministic.
                OrderItem::withoutGlobalScope(TenantScope::class)
                    ->where('order_id', $order->id)
                    ->delete();
                StockMovement::withoutGlobalScope(TenantScope::class)
                    ->where('order_id', $order->id)
                    ->delete();
                $totalCents = 0;

                foreach ($restaurant['order_items'] as $productName => $quantity) {
                    $product = $products[$productName];
                    OrderItem::withoutGlobalScope(TenantScope::class)->create([
                        'order_id' => $order->id,
                        'tenant_id' => $tenant->id,
                        'product_id' => $product->id,
                        'quantity' => $quantity,
                        'unit_price' => $product->price,
                    ]);
                    StockMovement::withoutGlobalScope(TenantScope::class)->create([
                        'tenant_id' => $tenant->id,
                        'product_id' => $product->id,
                        'order_id' => $order->id,
                        'user_id' => null,
                        'tipo' => 'venta',
                        'cantidad' => -$quantity,
                        'stock_resultante' => $product->stock,
                        'fecha' => $order->created_at,
                    ]);

                    $totalCents += (int) round((float) $product->price * 100) * $quantity;
                }

                $order->update(['total' => number_format($totalCents / 100, 2, '.', '')]);

                OrderStatusHistory::withoutGlobalScope(TenantScope::class)->where('order_id', $order->id)->delete();
                OrderStatusHistory::withoutGlobalScope(TenantScope::class)->create([
                    'tenant_id' => $tenant->id,
                    'order_id' => $order->id,
                    'changed_by' => $admin->id,
                    'from_status' => null,
                    'to_status' => $order->status,
                    'changed_at' => $order->created_at,
                ]);
            }
        });
    }
}
