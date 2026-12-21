<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comprobantes', function (Blueprint $table) {
            $table->boolean('es_anticipo')->default(false)->after('nota_venta'); // factura o boleta por un anticipo recibido
            $table->decimal('anticipos', 14, 2)->default(0)->after('icbper'); // anticipos aplicados, con IGV, ya descontados del total
        });
        Schema::create('comprobante_anticipos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comprobante_id')->constrained('comprobantes')->cascadeOnDelete();
            $table->foreignId('anticipo_id')->constrained('comprobantes')->restrictOnDelete();
            $table->decimal('monto', 14, 2); // con IGV
            $table->index('anticipo_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comprobante_anticipos');
        Schema::table('comprobantes', fn (Blueprint $table) => $table->dropColumn(['es_anticipo', 'anticipos']));
    }
};
