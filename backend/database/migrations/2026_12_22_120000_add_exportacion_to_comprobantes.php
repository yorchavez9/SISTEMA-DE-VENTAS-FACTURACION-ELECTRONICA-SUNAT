<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            // Valor de las líneas de exportación (tip_afe_igv 40). Mayor que cero ⇒ factura de exportación (operación 0200).
            $table->decimal('exportacion', 14, 2)->default(0)->after('inafectas');
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', fn (Blueprint $table) => $table->dropColumn('exportacion'));
    }
};
