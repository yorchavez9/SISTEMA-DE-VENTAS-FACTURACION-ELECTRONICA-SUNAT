<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Un comprobante de retención puede agrupar varias facturas del mismo proveedor pagadas a la vez.
        // retenciones.compra_id queda como la primera factura (datos del proveedor); importe y monto son los totales.
        Schema::create('retencion_documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('retencion_id')->constrained('retenciones')->cascadeOnDelete();
            $table->foreignId('compra_id')->constrained('compras')->restrictOnDelete();
            $table->foreignId('caja_movimiento_id')->nullable()->constrained('caja_movimientos')->nullOnDelete();
            $table->decimal('importe', 14, 2); // lo que se cancela de esta factura: entregado + retenido
            $table->decimal('monto', 14, 2); // retenido de esta factura
            $table->unique(['retencion_id', 'compra_id']);
            $table->index('compra_id');
        });

        DB::table('retenciones')->orderBy('id')->each(fn ($r) => DB::table('retencion_documentos')->insert([
            'retencion_id' => $r->id, 'compra_id' => $r->compra_id, 'caja_movimiento_id' => $r->caja_movimiento_id, 'importe' => $r->importe, 'monto' => $r->monto,
        ]));
    }

    public function down(): void
    {
        Schema::dropIfExists('retencion_documentos');
    }
};
