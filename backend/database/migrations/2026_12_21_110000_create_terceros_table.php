<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Token de apisperu.com para consultar DNI/RUC: lo ingresa cada cliente.
        Schema::table('empresa_integraciones', function (Blueprint $table) {
            $table->text('consulta_token')->nullable(); // cifrado
        });

        Schema::create('terceros', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->char('tipo_doc', 1); // SUNAT Cat.06: 0|1|4|6|7
            $table->string('num_doc', 15);
            $table->string('razon_social', 200);
            $table->string('nombre_comercial', 200)->nullable();
            $table->string('direccion', 250)->nullable();
            $table->char('ubigeo', 6)->nullable();
            $table->string('departamento', 60)->nullable();
            $table->string('provincia', 60)->nullable();
            $table->string('distrito', 60)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('telefono', 30)->nullable();
            $table->boolean('es_cliente')->default(true);
            $table->boolean('es_proveedor')->default(false);
            $table->boolean('es_agente_retencion')->default(false);
            $table->boolean('es_agente_percepcion')->default(false);
            $table->decimal('limite_credito', 14, 2)->nullable(); // null = sin límite definido
            $table->unsignedSmallInteger('dias_credito')->default(0);
            $table->string('estado_ruc', 40)->nullable();
            $table->string('condicion_ruc', 40)->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'tipo_doc', 'num_doc']);
            $table->index(['empresa_id', 'razon_social']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('terceros');
        Schema::table('empresa_integraciones', fn (Blueprint $table) => $table->dropColumn('consulta_token'));
    }
};
