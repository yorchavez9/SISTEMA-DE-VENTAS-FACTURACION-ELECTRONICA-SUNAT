<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('mensaje_agradecimiento', 250)->nullable();
        });

        Schema::table('empresa_integraciones', function (Blueprint $table) {
            // Informada por la API (GET /empresa); es la tasa que aplicará al emitir.
            $table->decimal('tasa_igv_vigente', 7, 4)->nullable();
        });

        Schema::create('sucursales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('nombre', 100);
            $table->char('cod_local', 4); // 0000 = establecimiento principal (SUNAT)
            $table->string('direccion', 250);
            $table->char('ubigeo', 6);
            $table->string('telefono', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->boolean('es_principal')->default(false);
            $table->boolean('activo')->default(true);
            $table->unsignedBigInteger('api_sucursal_id')->nullable();
            $table->string('api_error', 500)->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'cod_local']);
        });

        Schema::create('almacenes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->constrained('sucursales')->restrictOnDelete();
            $table->string('nombre', 100);
            $table->boolean('es_principal')->default(false);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'nombre']);
        });

        Schema::create('cajas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->constrained('sucursales')->restrictOnDelete();
            $table->string('nombre', 100);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'nombre']);
        });

        Schema::create('series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->constrained('sucursales')->restrictOnDelete();
            $table->char('tipo_comprobante', 2);
            $table->char('serie', 4);
            $table->unsignedInteger('correlativo_actual')->default(0); // último número emitido
            $table->boolean('activo')->default(true);
            $table->unsignedBigInteger('api_serie_id')->nullable();
            $table->string('api_error', 500)->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'tipo_comprobante', 'serie']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('series');
        Schema::dropIfExists('cajas');
        Schema::dropIfExists('almacenes');
        Schema::dropIfExists('sucursales');
        Schema::table('empresa_integraciones', fn (Blueprint $table) => $table->dropColumn('tasa_igv_vigente'));
        Schema::table('empresas', fn (Blueprint $table) => $table->dropColumn('mensaje_agradecimiento'));
    }
};
