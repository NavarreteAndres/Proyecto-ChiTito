<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('measurements', function (Blueprint $table) {
            $table->float('gramos')->nullable();
            $table->unsignedTinyInteger('agua_pct')->nullable();
            $table->float('ppm')->nullable();
            $table->json('sensores')->nullable();
        });
        Schema::table('devices', function (Blueprint $table) {
            $table->string('mascota', 12)->nullable();
            $table->timestamp('identificada_at')->nullable();
        });
    }
    public function down(): void {
        Schema::table('devices', fn(Blueprint $t) => $t->dropColumn(['mascota','identificada_at']));
        Schema::table('measurements', fn(Blueprint $t) => $t->dropColumn(['gramos','agua_pct','ppm','sensores']));
    }
};
