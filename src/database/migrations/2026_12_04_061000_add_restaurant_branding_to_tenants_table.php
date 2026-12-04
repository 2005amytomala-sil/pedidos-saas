<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('primary_color', 7)->default('#0B2A4A');
            $table->string('background_color', 7)->default('#F2F6FA');
            $table->string('surface_color', 7)->default('#FFFFFF');
            $table->string('text_color', 7)->default('#172033');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['primary_color', 'background_color', 'surface_color', 'text_color']);
        });
    }
};
