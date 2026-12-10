<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'users_tenant_id_id_unique');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->integer('stock')->nullable();
        });
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_stock_nonnegative_check CHECK (stock IS NULL OR stock >= 0)');

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('payment_method')->default('efectivo');
            $table->string('payment_status')->default('pendiente');
            $table->timestampTz('paid_at')->nullable();
            $table->string('payment_reference')->nullable();
            $table->unsignedBigInteger('payment_confirmed_by')->nullable();
        });
        DB::statement("UPDATE orders SET payment_status = 'pagado', paid_at = COALESCE(updated_at, created_at) WHERE status = 'entregado'");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_payment_method_check CHECK (payment_method IN ('efectivo', 'transferencia'))");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_payment_status_check CHECK (payment_status IN ('pendiente', 'pagado', 'reembolsado'))");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_paid_at_consistency_check CHECK ((payment_status = 'pendiente' AND paid_at IS NULL AND payment_confirmed_by IS NULL) OR (payment_status IN ('pagado', 'reembolsado') AND paid_at IS NOT NULL))");
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_payment_confirmed_by_tenant_fk FOREIGN KEY (tenant_id, payment_confirmed_by) REFERENCES users (tenant_id, id) ON DELETE RESTRICT');

        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('tipo');
            $table->integer('cantidad');
            $table->integer('stock_resultante')->nullable();
            $table->timestampTz('fecha')->useCurrent();

            $table->foreign(['tenant_id', 'product_id'], 'stock_movements_tenant_product_fk')
                ->references(['tenant_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['tenant_id', 'order_id'], 'stock_movements_tenant_order_fk')
                ->references(['tenant_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'user_id'], 'stock_movements_tenant_user_fk')
                ->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->unique(['tenant_id', 'order_id', 'product_id', 'tipo'], 'stock_movements_order_product_type_unique');
            $table->index(['tenant_id', 'product_id', 'fecha'], 'stock_movements_tenant_product_fecha_idx');
        });

        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_tipo_check CHECK (tipo IN ('venta', 'cancelacion', 'ajuste'))");
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_stock_nonnegative_check CHECK (stock_resultante IS NULL OR stock_resultante >= 0)');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_quantity_direction_check CHECK ((tipo = 'venta' AND cantidad <= 0) OR (tipo = 'cancelacion' AND cantidad >= 0) OR tipo = 'ajuste')");
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');

        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_payment_confirmed_by_tenant_fk');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_payment_method_check');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_payment_status_check');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_paid_at_consistency_check');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['payment_method', 'payment_status', 'paid_at', 'payment_reference', 'payment_confirmed_by']);
        });

        DB::statement('ALTER TABLE products DROP CONSTRAINT products_stock_nonnegative_check');
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('stock');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique('users_tenant_id_id_unique');
        });
    }
};
