<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resumenes_diarios', fn (Blueprint $table) => $table->string('identificador', 30)->nullable()); // RC-20261221-001
    }

    public function down(): void
    {
        Schema::table('resumenes_diarios', fn (Blueprint $table) => $table->dropColumn('identificador'));
    }
};
