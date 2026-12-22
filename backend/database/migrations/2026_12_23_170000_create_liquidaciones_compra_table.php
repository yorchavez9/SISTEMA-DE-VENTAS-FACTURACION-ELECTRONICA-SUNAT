<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Liquidación de compra (tipo 04): la emite el comprador a un vendedor sin RUC. La API asigna el número y
        // calcula la retención de IGV y de renta; aquí se guardan los montos que devuelve.
        Schema::create('liquidaciones_compra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('serie_id')->constrained('series')->restrictOnDelete();
            $table->string('serie', 4);
            $table->unsignedInteger('correlativo')->nullable(); // lo asigna la API
            $table->date('fecha_emision');
            $table->foreignId('almacen_id')->constrained('almacenes')->restrictOnDelete();
            $table->foreignId('tercero_id')->constrained('terceros')->restrictOnDelete();
            $table->string('vendedor_tipo_doc', 1);
            $table->string('vendedor_num_doc', 15);
            $table->string('vendedor_nombre', 200);
            $table->string('vendedor_direccion', 200);
            $table->string('vendedor_ubigeo', 6);
            $table->string('lugar_direccion', 200); // donde se realizó la operación
            $table->string('lugar_ubigeo', 6);
            $table->decimal('gravadas', 14, 2);
            $table->decimal('igv', 14, 2);
            $table->decimal('total', 14, 2); // gravadas + IGV
            $table->decimal('porcentaje_renta', 5, 2)->nullable(); // de la API
            $table->decimal('renta', 14, 2)->nullable(); // retención de renta, de la API
            $table->decimal('neto', 14, 2)->nullable(); // a pagar al vendedor, de la API
            $table->string('observacion', 250)->nullable();
            $table->string('sunat_estado', 12)->default('por_enviar'); // LiquidacionCompra::ESTADOS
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

        Schema::create('liquidacion_compra_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('liquidacion_compra_id')->constrained('liquidaciones_compra')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $table->string('descripcion', 250);
            $table->string('unidad', 3);
            $table->string('cod_producto_sunat', 8)->nullable();
            $table->decimal('cantidad', 18, 6);
            $table->decimal('valor_unitario', 18, 6); // sin IGV
            $table->decimal('valor', 14, 2);
            $table->decimal('igv', 14, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('liquidacion_compra_items');
        Schema::dropIfExists('liquidaciones_compra');
    }
};
