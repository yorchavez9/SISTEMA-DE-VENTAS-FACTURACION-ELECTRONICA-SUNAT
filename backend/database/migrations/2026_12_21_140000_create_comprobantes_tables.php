<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comprobantes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->constrained('sucursales')->restrictOnDelete();
            $table->foreignId('almacen_id')->constrained('almacenes')->restrictOnDelete();
            $table->foreignId('serie_id')->constrained('series')->restrictOnDelete();
            $table->char('tipo_comprobante', 2); // Cat.01: 01 factura, 03 boleta
            $table->char('serie', 4);
            $table->unsignedInteger('correlativo');
            $table->string('numero', 15); // F001-5, para buscar
            $table->date('fecha_emision');
            $table->date('fecha_vencimiento')->nullable();
            $table->char('moneda', 3)->default('PEN');
            $table->string('forma_pago', 10); // contado|credito

            // Copia de los datos del cliente al momento de emitir
            $table->foreignId('tercero_id')->nullable()->constrained('terceros')->restrictOnDelete();
            $table->char('cliente_tipo_doc', 1);
            $table->string('cliente_num_doc', 15);
            $table->string('cliente_nombre', 250);
            $table->string('cliente_direccion', 250)->nullable();

            foreach (['gravadas', 'exoneradas', 'inafectas', 'descuentos', 'isc', 'igv', 'icbper', 'total'] as $monto) {
                $table->decimal($monto, 14, 2)->default(0);
            }
            $table->decimal('tasa_igv', 7, 4);
            $table->json('detraccion')->nullable();
            $table->string('observacion', 250)->nullable();

            $table->string('estado', 10)->default('emitido'); // emitido|anulado
            $table->string('envio_modo', 12); // individual|diferido
            // por_enviar (aún no está en la API) | error | pendiente | enviado | aceptado | rechazado | anulado
            $table->string('sunat_estado', 12)->default('por_enviar');
            $table->string('sunat_codigo', 20)->nullable();
            $table->text('sunat_mensaje')->nullable();
            $table->json('sunat_notas')->nullable();
            $table->string('hash_cpe', 100)->nullable();
            $table->unsignedBigInteger('api_id')->nullable();
            $table->decimal('api_total', 14, 2)->nullable();
            $table->string('envio_error', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['empresa_id', 'tipo_comprobante', 'serie', 'correlativo'], 'comprobantes_numero_unico');
            $table->index(['empresa_id', 'fecha_emision']);
            $table->index(['sunat_estado', 'updated_at']);
        });

        Schema::create('comprobante_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comprobante_id')->constrained('comprobantes')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $table->string('codigo', 30);
            $table->char('cod_producto_sunat', 8)->nullable();
            $table->string('descripcion', 250);
            $table->string('unidad', 3);
            $table->decimal('cantidad', 18, 6);
            $table->decimal('precio_unitario', 18, 6); // con impuestos, sin ICBPER
            $table->decimal('descuento', 14, 2)->default(0); // sin impuestos
            $table->char('tip_afe_igv', 2);
            $table->char('tip_sis_isc', 2)->nullable();
            $table->decimal('porcentaje_isc', 7, 4)->nullable();
            $table->decimal('factor_icbper', 7, 4)->nullable();
            foreach (['valor_venta', 'isc', 'igv', 'icbper', 'total'] as $monto) {
                $table->decimal($monto, 14, 2);
            }
        });

        Schema::create('comprobante_cuotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comprobante_id')->constrained('comprobantes')->cascadeOnDelete();
            $table->unsignedSmallInteger('numero');
            $table->decimal('monto', 14, 2);
            $table->date('fecha_pago');
        });
    }

    public function down(): void
    {
        foreach (['comprobante_cuotas', 'comprobante_items', 'comprobantes'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
