<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Documento interno: no va a SUNAT ni mueve stock. Se cierra al registrar la compra que la atiende.
        Schema::create('ordenes_compra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->unsignedInteger('numero');
            $table->foreignId('tercero_id')->constrained('terceros')->restrictOnDelete();
            $table->string('proveedor_num_doc', 15);
            $table->string('proveedor_nombre', 200);
            $table->foreignId('almacen_id')->constrained('almacenes')->restrictOnDelete();
            $table->date('fecha_emision');
            $table->date('fecha_entrega')->nullable();
            $table->decimal('total', 14, 2); // con IGV
            $table->string('condiciones', 500)->nullable(); // de pago, entrega, etc.: se imprimen
            $table->string('observacion', 250)->nullable();
            $table->string('estado', 10)->default('emitida'); // emitida|recibida|anulada
            $table->foreignId('compra_id')->nullable()->constrained('compras')->nullOnDelete();
            $table->string('motivo_anulacion', 250)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['empresa_id', 'numero']);
            $table->index(['empresa_id', 'estado']);
        });
        Schema::create('orden_compra_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_compra_id')->constrained('ordenes_compra')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $table->string('codigo', 30);
            $table->string('descripcion', 250);
            $table->string('unidad', 3);
            $table->decimal('cantidad', 18, 6);
            $table->decimal('precio', 18, 6); // con IGV, el acordado con el proveedor
            $table->decimal('total', 14, 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_compra_items');
        Schema::dropIfExists('ordenes_compra');
    }
};
