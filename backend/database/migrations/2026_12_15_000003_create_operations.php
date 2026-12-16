<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained();
            $table->string('type', 24);
            $table->json('params');
            $table->string('state', 16);
            $table->float('amount')->nullable();
            $table->string('error', 64)->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['device_id', 'id']);
        });
    }

    public function down(): void { Schema::dropIfExists('operations'); }
};
