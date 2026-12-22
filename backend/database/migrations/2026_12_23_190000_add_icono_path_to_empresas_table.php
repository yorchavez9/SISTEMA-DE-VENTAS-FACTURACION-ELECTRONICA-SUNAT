<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Icono cuadrado de la empresa para el sidebar y la pestaña del navegador (aparte del logo de los PDF). */
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('icono_path')->nullable()->after('logo_path');
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn('icono_path');
        });
    }
};
