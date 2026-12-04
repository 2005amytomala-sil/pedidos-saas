<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('order_status_histories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('order_id');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->timestamp('changed_at')->useCurrent();

            $table->foreign(['tenant_id', 'order_id'], 'order_status_histories_tenant_order_fk')
                ->references(['tenant_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->index(['tenant_id', 'order_id', 'changed_at'], 'order_status_histories_tenant_order_changed_at_idx');
        });

        DB::statement("ALTER TABLE order_status_histories ADD CONSTRAINT order_status_histories_from_status_check CHECK (from_status IS NULL OR from_status IN ('recibido', 'confirmado', 'en_preparacion', 'listo', 'entregado', 'cancelado'))");
        DB::statement("ALTER TABLE order_status_histories ADD CONSTRAINT order_status_histories_to_status_check CHECK (to_status IN ('recibido', 'confirmado', 'en_preparacion', 'listo', 'entregado', 'cancelado'))");

        DB::table('orders')->orderBy('id')->chunkById(500, function ($orders): void {
            $history = $orders->map(fn (object $order): array => [
                'tenant_id' => $order->tenant_id,
                'order_id' => $order->id,
                'changed_by' => null,
                'from_status' => null,
                'to_status' => $order->status,
                'changed_at' => $order->created_at ?? now(),
            ])->all();

            if ($history !== []) {
                DB::table('order_status_histories')->insert($history);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_status_histories');
    }
};
