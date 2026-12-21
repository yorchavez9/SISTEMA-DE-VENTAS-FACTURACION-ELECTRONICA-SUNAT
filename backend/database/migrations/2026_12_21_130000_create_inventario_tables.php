<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Saldo actual. El historial está en movimientos_inventario.
        Schema::create('stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('almacen_id')->constrained('almacenes')->restrictOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $table->decimal('cantidad', 18, 6)->default(0);
            $table->decimal('costo_promedio', 18, 6)->nullable(); // null = todavía sin costo conocido
            $table->timestamps();

            $table->unique(['almacen_id', 'producto_id']);
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE stocks ADD CONSTRAINT stocks_no_negativo CHECK (cantidad >= 0)');
        }

        // Ajustes, conteos, inventario inicial y transferencias. Su detalle son los movimientos.
        Schema::create('operaciones_inventario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->unsignedInteger('numero');
            $table->string('tipo', 20);
            $table->foreignId('almacen_id')->constrained('almacenes')->restrictOnDelete();
            $table->foreignId('almacen_destino_id')->nullable()->constrained('almacenes')->restrictOnDelete();
            $table->string('observacion', 250)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['empresa_id', 'numero']);
        });

        // Kardex: solo se agregan filas.
        Schema::create('movimientos_inventario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('almacen_id')->constrained('almacenes')->restrictOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $table->string('tipo', 7); // entrada|salida
            $table->string('motivo', 30);
            $table->decimal('cantidad', 18, 6);
            $table->decimal('costo_unitario', 18, 6)->nullable();
            $table->decimal('costo_total', 24, 6)->nullable();
            $table->decimal('saldo_cantidad', 18, 6);
            $table->decimal('saldo_costo_promedio', 18, 6)->nullable();
            $table->morphs('documento');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['producto_id', 'almacen_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['movimientos_inventario', 'operaciones_inventario', 'stocks'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
