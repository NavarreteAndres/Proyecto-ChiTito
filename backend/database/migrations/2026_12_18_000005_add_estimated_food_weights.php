<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->integer('estimated_tare_raw')->nullable();
        });
        Schema::table('measurements', function (Blueprint $table) {
            $table->decimal('gramos_estimados',5,1)->nullable();
        });
        Schema::table('feeding_sessions', function (Blueprint $table) {
            $table->boolean('weight_estimated')->default(false);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Para conservar los pesos registrados, restaura la aplicación sin eliminar estas columnas.');
    }
};
