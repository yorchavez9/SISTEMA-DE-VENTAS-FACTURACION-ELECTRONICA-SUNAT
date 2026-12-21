<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reversión (RR) de un comprobante de retención (20) o de percepción (40) aceptado. Usa los estados de ResumenDiario.
        Schema::create('reversiones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('retencion_id')->nullable()->constrained('retenciones')->restrictOnDelete();
            $table->foreignId('percepcion_id')->nullable()->constrained('percepciones')->restrictOnDelete();
            $table->string('motivo', 100);
            $table->string('estado', 15)->default('por_enviar');
            $table->unsignedBigInteger('api_id')->nullable(); // en la API se guarda junto con las comunicaciones de baja
            $table->string('identificador', 40)->nullable();
            $table->string('sunat_codigo', 10)->nullable();
            $table->string('sunat_mensaje', 500)->nullable();
            $table->string('envio_error', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['empresa_id', 'estado']);
        });
        // Lo percibido que se devolvió al cliente después de revertir la percepción.
        Schema::table('percepciones', function (Blueprint $table) {
            $table->foreignId('devolucion_movimiento_id')->nullable()->after('caja_movimiento_id')->constrained('caja_movimientos')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('percepciones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('devolucion_movimiento_id');
        });
        Schema::dropIfExists('reversiones');
    }
};
