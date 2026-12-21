<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('caja_turnos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('caja_id')->constrained('cajas')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('abierto_at');
            $table->decimal('monto_apertura', 14, 2);
            $table->timestamp('cerrado_at')->nullable();
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->nullOnDelete();
            // Solo efectivo: lo demás no pasa por el cajón.
            $table->decimal('monto_esperado', 14, 2)->nullable();
            $table->decimal('monto_declarado', 14, 2)->nullable();
            $table->decimal('diferencia', 14, 2)->nullable();
            $table->string('observacion', 250)->nullable();

            // Con valor solo mientras está abierto: la base impide dos turnos abiertos por caja o por usuario.
            $table->unsignedBigInteger('caja_abierta_id')->nullable()->unique();
            $table->unsignedBigInteger('usuario_abierto_id')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'usuario_abierto_id']);
        });

        Schema::create('caja_movimientos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('caja_turno_id')->constrained('caja_turnos')->cascadeOnDelete();
            $table->string('tipo', 7); // ingreso|egreso
            $table->string('origen', 12); // manual|venta|correccion|anulacion
            $table->string('metodo', 15); // CajaMovimiento::METODOS
            $table->decimal('monto', 14, 2);
            $table->string('concepto', 150);
            $table->string('referencia', 50)->nullable(); // número de operación
            $table->foreignId('comprobante_id')->nullable()->constrained('comprobantes')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('caja_movimientos');
        Schema::dropIfExists('caja_turnos');
    }
};
