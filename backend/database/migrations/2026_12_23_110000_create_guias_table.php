<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Guía de remisión remitente (tipo 09). No mueve stock: lo mueve la venta o la transferencia que acompaña.
        Schema::create('guias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('serie_id')->constrained('series')->restrictOnDelete();
            $table->string('serie', 4);
            $table->unsignedInteger('correlativo')->nullable(); // lo asigna la API
            $table->date('fecha_emision');
            $table->date('fecha_traslado');
            $table->string('cod_traslado', 2); // Cat. 20: 01 venta, 04 entre establecimientos propios
            $table->string('mod_traslado', 2); // 01 transporte público, 02 privado
            $table->boolean('vehiculo_m1l')->default(false);
            $table->foreignId('comprobante_id')->nullable()->constrained('comprobantes')->restrictOnDelete();
            $table->foreignId('tercero_id')->nullable()->constrained('terceros')->restrictOnDelete();
            $table->string('destinatario_tipo_doc', 1);
            $table->string('destinatario_num_doc', 15);
            $table->string('destinatario_nombre', 200);
            $table->foreignId('almacen_id')->constrained('almacenes')->restrictOnDelete();
            $table->foreignId('llegada_almacen_id')->nullable()->constrained('almacenes')->restrictOnDelete();
            $table->string('partida_ubigeo', 6);
            $table->string('partida_direccion', 200);
            $table->string('partida_cod_local', 4)->nullable();
            $table->string('llegada_ubigeo', 6);
            $table->string('llegada_direccion', 200);
            $table->string('llegada_cod_local', 4)->nullable();
            $table->decimal('peso_total', 12, 3);
            $table->string('und_peso_total', 3);
            $table->unsignedInteger('num_bultos')->nullable();
            $table->json('transportista')->nullable(); // {num_doc, razon_social, nro_mtc}
            $table->date('fecha_entrega_transportista')->nullable();
            $table->json('vehiculo')->nullable(); // {placa, secundarias[]}
            $table->json('conductores')->nullable(); // [{tipo_doc, num_doc, nombres, apellidos, licencia}], el primero es el principal
            $table->string('sunat_estado', 12)->default('por_enviar'); // Guia::ESTADOS
            $table->string('sunat_codigo', 10)->nullable();
            $table->string('sunat_mensaje', 500)->nullable();
            $table->unsignedBigInteger('api_id')->nullable();
            $table->timestamp('enviado_at')->nullable(); // se intentó crear en la API
            $table->string('envio_error', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['empresa_id', 'sunat_estado']);
            $table->index(['empresa_id', 'fecha_emision']);
        });

        Schema::create('guia_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('guia_id')->constrained('guias')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $table->string('codigo', 30);
            $table->string('descripcion', 250);
            $table->string('unidad', 5);
            $table->decimal('cantidad', 14, 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guia_items');
        Schema::dropIfExists('guias');
    }
};
