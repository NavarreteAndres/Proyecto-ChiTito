<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('devices', function (Blueprint $table) {
            $table->json('feeding_state')->nullable();
            $table->json('food_portions')->nullable();
        });
        Schema::table('operations', function (Blueprint $table) {
            $table->string('rfid_uid',20)->nullable();
            $table->timestamp('claimed_at')->nullable();
        });
        Schema::create('pets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained();
            $table->string('nombre',80);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('pet_tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pet_id')->constrained('pets');
            $table->string('uid',20)->unique();
            $table->timestamps();
        });
        Schema::create('pet_identifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained();
            $table->foreignId('pet_id')->constrained('pets');
            $table->timestamp('identified_at');
            $table->index(['device_id','identified_at']);
        });
        Schema::create('feeding_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained();
            $table->foreignId('pet_id')->nullable()->constrained('pets');
            $table->string('pet_name',80)->nullable();
            $table->string('identification',16);
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->unsignedInteger('duration_seconds');
            $table->decimal('initial_grams',7,2);
            $table->decimal('final_grams',7,2);
            $table->decimal('consumed_grams',7,2);
            $table->index(['device_id','started_at']);
            $table->index(['device_id','pet_id','started_at']);
        });
    }

    public function down(): void {
        throw new RuntimeException('Esta migración conserva historial. Revierte la aplicación sin borrar las tablas.');
    }
};
