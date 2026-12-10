<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->string('event', 40);
            $table->string('destination', 40)->default('');
            $table->string('channel', 20);
            $table->string('recipient')->nullable();
            $table->string('status', 20)->default('pendiente');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->foreign(['tenant_id', 'order_id'], 'order_notifications_tenant_order_fk')
                ->references(['tenant_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->unique(['order_id', 'event', 'destination'], 'order_notifications_order_event_destination_unique');
            $table->index(['tenant_id', 'order_id', 'created_at'], 'order_notifications_tenant_order_created_idx');
        });

        DB::statement("ALTER TABLE order_notifications ADD CONSTRAINT order_notifications_event_check CHECK (event IN ('pedido_recibido', 'pago_registrado', 'estado_cambiado', 'pedido_cancelado'))");
        DB::statement("ALTER TABLE order_notifications ADD CONSTRAINT order_notifications_channel_check CHECK (channel IN ('correo', 'registro'))");
        DB::statement("ALTER TABLE order_notifications ADD CONSTRAINT order_notifications_status_check CHECK (status IN ('pendiente', 'enviada', 'fallida', 'omitida'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('order_notifications');
    }
};
