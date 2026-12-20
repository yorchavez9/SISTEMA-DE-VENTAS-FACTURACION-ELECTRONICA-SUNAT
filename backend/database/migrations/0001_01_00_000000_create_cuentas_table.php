<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuenta = suscriptor del SaaS. Agrupa una o varias empresas (RUC) y sus usuarios.
 * Planes y suscripciones SaaS se agregan en F1.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cuentas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('nombre', 150);
            $table->string('email', 150);
            $table->string('telefono', 30)->nullable();
            $table->string('estado', 20)->default('trial'); // trial|activa|vencida|suspendida
            $table->timestamp('trial_hasta')->nullable();
            $table->unsignedBigInteger('owner_user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cuentas');
    }
};
