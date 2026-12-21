<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('almacen_id')->constrained('almacenes')->restrictOnDelete();
            $table->foreignId('tercero_id')->constrained('terceros')->restrictOnDelete();
            // Copia al registrar: no cambia si luego se edita el proveedor
            $table->string('proveedor_num_doc', 15);
            $table->string('proveedor_nombre', 250);
            $table->char('tipo_comprobante', 2); // Compra::TIPOS
            $table->string('serie', 4);
            $table->string('correlativo', 10);
            $table->string('numero', 15); // serie-correlativo
            $table->date('fecha_emision');
            $table->date('fecha_vencimiento');
            $table->string('forma_pago', 7); // contado|credito
            $table->boolean('credito_fiscal'); // true: el IGV no forma parte del costo
            $table->decimal('tasa_igv', 5, 2);
            $table->decimal('gravadas', 14, 2);
            $table->decimal('no_gravadas', 14, 2);
            $table->decimal('igv', 14, 2);
            $table->decimal('redondeo', 14, 2); // diferencia con el total impreso
            $table->decimal('total', 14, 2);
            $table->string('observacion', 250)->nullable();
            $table->string('estado', 10)->default('registrada'); // registrada|anulada
            $table->string('motivo_anulacion', 250)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // null al anular, para poder registrar de nuevo el mismo comprobante
            $table->boolean('vigente')->nullable()->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'tercero_id', 'tipo_comprobante', 'numero', 'vigente'], 'compras_documento_unique');
            $table->index(['empresa_id', 'fecha_vencimiento']);
        });

        Schema::create('compra_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compra_id')->constrained('compras')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $table->string('codigo', 50);
            $table->string('descripcion', 250);
            $table->string('unidad', 5);
            $table->boolean('gravado');
            $table->decimal('cantidad', 18, 6);
            $table->decimal('valor', 14, 2); // sin IGV
            $table->decimal('igv', 14, 2);
            $table->decimal('total', 14, 2);
            $table->decimal('costo_unitario', 18, 6); // el que entra al kardex
        });

        Schema::table('caja_movimientos', function (Blueprint $table) {
            $table->foreignId('compra_id')->nullable()->after('comprobante_id')->constrained('compras')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('caja_movimientos', fn (Blueprint $table) => $table->dropConstrainedForeignId('compra_id'));
        Schema::dropIfExists('compra_items');
        Schema::dropIfExists('compras');
    }
};
