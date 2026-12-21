<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resumenes_diarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->date('fecha_resumen'); // fecha de emisión de las boletas
            $table->unsignedInteger('cantidad');
            $table->decimal('total', 14, 2);
            // por_enviar | sin_respuesta (pudo llegar o no) | error | enviado | aceptado | rechazado
            $table->string('estado', 15)->default('por_enviar');
            $table->unsignedBigInteger('api_id')->nullable();
            $table->string('sunat_codigo', 20)->nullable();
            $table->text('sunat_mensaje')->nullable();
            $table->string('envio_error', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // null = automático
            $table->timestamps();

            $table->index(['empresa_id', 'fecha_resumen']);
            $table->index(['estado', 'updated_at']);
        });
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->foreignId('resumen_id')->nullable()->constrained('resumenes_diarios')->nullOnDelete(); // el último que la incluyó
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', fn (Blueprint $table) => $table->dropConstrainedForeignId('resumen_id'));
        Schema::dropIfExists('resumenes_diarios');
    }
};
