<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pago del neto al vendedor (egreso de caja) y reversión RR de la liquidación de compra. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('caja_movimientos', function (Blueprint $table) {
            $table->foreignId('liquidacion_compra_id')->nullable()->after('compra_id')->constrained('liquidaciones_compra')->restrictOnDelete();
        });
        Schema::table('liquidaciones_compra', function (Blueprint $table) {
            $table->string('reversion_causal', 30)->nullable()->after('envio_error'); // vendedor_nombre | vendedor_documento | producto
            $table->string('reversion_motivo', 250)->nullable()->after('reversion_causal');
            $table->string('reversion_ticket', 40)->nullable()->after('reversion_motivo'); // RR-AAAAMMDD-NNN
        });
    }

    public function down(): void
    {
        Schema::table('caja_movimientos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('liquidacion_compra_id');
        });
        Schema::table('liquidaciones_compra', function (Blueprint $table) {
            $table->dropColumn(['reversion_causal', 'reversion_motivo', 'reversion_ticket']);
        });
    }
};
