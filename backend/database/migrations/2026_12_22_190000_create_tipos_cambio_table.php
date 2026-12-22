<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tipo de cambio venta del día (USD → PEN) que registra cada empresa; la API de facturación no lo ofrece.
        Schema::create('tipos_cambio', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->date('fecha');
            $table->decimal('venta', 8, 4);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['empresa_id', 'fecha']);
        });

        // Comprobantes en USD: el tipo de cambio con que se emitieron (null en soles).
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->decimal('tipo_cambio', 8, 4)->nullable()->after('moneda');
        });

        // Cobros de comprobantes en otra moneda: lo que abonan en esa moneda; monto sigue en soles.
        Schema::table('caja_movimientos', function (Blueprint $table) {
            $table->decimal('importe_documento', 14, 2)->nullable()->after('monto');
        });
    }

    public function down(): void
    {
        Schema::table('caja_movimientos', fn (Blueprint $table) => $table->dropColumn('importe_documento'));
        Schema::table('comprobantes', fn (Blueprint $table) => $table->dropColumn('tipo_cambio'));
        Schema::dropIfExists('tipos_cambio');
    }
};
