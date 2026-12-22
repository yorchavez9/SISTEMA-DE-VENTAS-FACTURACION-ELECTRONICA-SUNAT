<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // La factura la declara en guias[] (emitida antes que la factura), a diferencia de las guías que despachan una venta ya emitida.
        Schema::table('guias', function (Blueprint $table) {
            $table->boolean('en_factura')->default(false)->after('comprobante_id');
        });
    }

    public function down(): void
    {
        Schema::table('guias', fn (Blueprint $table) => $table->dropColumn('en_factura'));
    }
};
