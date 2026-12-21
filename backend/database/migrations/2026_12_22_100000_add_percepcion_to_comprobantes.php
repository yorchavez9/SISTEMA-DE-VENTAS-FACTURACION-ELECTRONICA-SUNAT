<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            // {cod_regimen, descripcion, porcentaje, base, monto}: el cliente paga el total más la percepción
            $table->json('percepcion')->nullable()->after('detraccion');
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->dropColumn('percepcion');
        });
    }
};
