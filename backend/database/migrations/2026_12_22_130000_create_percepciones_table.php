<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Comprobante de percepción (tipo 40): uno por cada cobro de una factura al crédito sujeta a percepción.
        Schema::create('percepciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('comprobante_id')->constrained('comprobantes')->restrictOnDelete();
            $table->foreignId('caja_movimiento_id')->nullable()->constrained('caja_movimientos')->nullOnDelete(); // lo percibido en caja
            $table->foreignId('serie_id')->constrained('series')->restrictOnDelete();
            $table->string('serie', 4);
            $table->unsignedInteger('correlativo')->nullable(); // lo asigna la API
            $table->date('fecha_emision');
            $table->decimal('importe', 14, 2); // lo cobrado de la factura, sin la percepción
            $table->decimal('porcentaje', 7, 4);
            $table->decimal('monto', 14, 2); // percibido, además de lo cobrado
            $table->string('sunat_estado', 12)->default('por_enviar');
            $table->string('sunat_codigo', 10)->nullable();
            $table->string('sunat_mensaje', 500)->nullable();
            $table->unsignedBigInteger('api_id')->nullable();
            $table->timestamp('enviado_at')->nullable();
            $table->string('envio_error', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['empresa_id', 'sunat_estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('percepciones');
    }
};
