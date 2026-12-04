<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('customer_name');
            $table->string('customer_phone', 30);
            $table->string('status')->default('recibido');
            $table->decimal('total', 10, 2)->default(0);
            $table->timestamps();

            // Needed as the target key for order_items' tenant-safe composite foreign key.
            $table->unique(['tenant_id', 'id'], 'orders_tenant_id_id_unique');
        });

        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_total_nonnegative_check CHECK (total >= 0)');
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('recibido', 'confirmado', 'en_preparacion', 'listo', 'entregado', 'cancelado'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
