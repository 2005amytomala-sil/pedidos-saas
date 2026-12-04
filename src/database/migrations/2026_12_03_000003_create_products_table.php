<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2);
            $table->boolean('available')->default(true);
            $table->timestamps();

            // Needed as the target key for order_items' tenant-safe composite foreign key.
            $table->unique(['tenant_id', 'id'], 'products_tenant_id_id_unique');
        });

        DB::statement('ALTER TABLE products ADD CONSTRAINT products_price_positive_check CHECK (price > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
