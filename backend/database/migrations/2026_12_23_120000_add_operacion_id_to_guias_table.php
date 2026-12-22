<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Transferencia de inventario que acompaña una guía entre establecimientos propios (motivo 04).
        Schema::table('guias', function (Blueprint $table) {
            $table->foreignId('operacion_id')->nullable()->after('comprobante_id')->constrained('operaciones_inventario')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('guias', fn (Blueprint $table) => $table->dropConstrainedForeignId('operacion_id'));
    }
};
