<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('idempotency_keys', function (Blueprint $table): void {
            $table->string('route', 64)->nullable();
        });

        // Existing keys predate route scoping. Keep them isolated from new route scopes.
        DB::table('idempotency_keys')->whereNull('route')->update(['route' => 'legacy']);

        Schema::table('idempotency_keys', function (Blueprint $table): void {
            $table->dropUnique('idempotency_keys_tenant_key_unique');
            $table->string('route', 64)->nullable(false)->change();
            $table->unique(['tenant_id', 'route', 'key'], 'idempotency_keys_tenant_route_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('idempotency_keys', function (Blueprint $table): void {
            $table->dropUnique('idempotency_keys_tenant_route_key_unique');
            $table->unique(['tenant_id', 'key'], 'idempotency_keys_tenant_key_unique');
            $table->dropColumn('route');
        });
    }
};
