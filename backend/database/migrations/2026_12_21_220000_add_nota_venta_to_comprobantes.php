<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->unsignedBigInteger('serie_id')->nullable()->change(); // la nota de venta no usa series de SUNAT
            // Se conserva al convertirla en boleta o factura
            $table->unsignedInteger('nota_venta')->nullable()->after('numero');
            $table->unique(['empresa_id', 'nota_venta']);
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->dropUnique(['empresa_id', 'nota_venta']);
            $table->dropColumn('nota_venta');
        });
    }
};
