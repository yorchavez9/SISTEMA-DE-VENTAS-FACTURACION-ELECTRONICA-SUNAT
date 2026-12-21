<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Comprobante de retención (tipo 20): uno por cada pago a un proveedor cuando la empresa es agente de retención.
        Schema::create('retenciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('compra_id')->constrained('compras')->restrictOnDelete();
            $table->foreignId('caja_movimiento_id')->nullable()->constrained('caja_movimientos')->nullOnDelete();
            $table->foreignId('serie_id')->constrained('series')->restrictOnDelete();
            $table->string('serie', 4);
            $table->unsignedInteger('correlativo')->nullable(); // lo asigna la API
            $table->date('fecha_emision');
            $table->decimal('importe', 14, 2); // lo que se cancela de la factura: entregado + retenido
            $table->decimal('porcentaje', 7, 4);
            $table->decimal('monto', 14, 2); // retenido
            $table->string('sunat_estado', 12)->default('por_enviar'); // Retencion::ESTADOS
            $table->string('sunat_codigo', 10)->nullable();
            $table->string('sunat_mensaje', 500)->nullable();
            $table->unsignedBigInteger('api_id')->nullable();
            $table->timestamp('enviado_at')->nullable(); // se intentó crear en la API
            $table->string('envio_error', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['empresa_id', 'sunat_estado']);
        });

        Schema::table('terceros', function (Blueprint $table) {
            $table->boolean('es_buen_contribuyente')->default(false)->after('es_agente_percepcion');
        });

        // Regla general: se retiene cuando el comprobante supera S/ 700.
        DB::table('tasas_tributarias')->where('tipo', 'retencion')->whereNull('umbral')->update(['umbral' => 700]);
    }

    public function down(): void
    {
        Schema::dropIfExists('retenciones');
        Schema::table('terceros', fn (Blueprint $table) => $table->dropColumn('es_buen_contribuyente'));
    }
};
