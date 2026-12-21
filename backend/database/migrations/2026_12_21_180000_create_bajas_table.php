<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bajas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('comprobante_id')->constrained('comprobantes')->restrictOnDelete();
            $table->char('via', 2); // RA comunicación de baja | RC resumen de anulación (boletas)
            $table->string('motivo', 100);
            $table->string('estado', 15)->default('por_enviar'); // los mismos de resumenes_diarios
            $table->unsignedBigInteger('api_id')->nullable();
            $table->string('identificador', 30)->nullable();
            $table->string('sunat_codigo', 20)->nullable();
            $table->text('sunat_mensaje')->nullable();
            $table->string('envio_error', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['estado', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bajas');
    }
};
