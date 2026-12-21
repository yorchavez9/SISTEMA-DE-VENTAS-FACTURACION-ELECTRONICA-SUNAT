<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            // Solo en notas: el comprobante que modifican y el motivo (Cat.09)
            $table->foreignId('afectado_id')->nullable()->after('serie_id')->constrained('comprobantes')->restrictOnDelete();
            $table->char('cod_motivo', 2)->nullable()->after('afectado_id');
            $table->string('des_motivo', 100)->nullable()->after('cod_motivo');
        });
        Schema::table('comprobante_items', function (Blueprint $table) {
            $table->unsignedBigInteger('producto_id')->nullable()->change(); // una nota por descuento no lleva producto
            $table->foreignId('afectado_item_id')->nullable()->constrained('comprobante_items')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('comprobante_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('afectado_item_id');
        });
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('afectado_id');
            $table->dropColumn(['cod_motivo', 'des_motivo']);
        });
    }
};
