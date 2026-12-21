<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Límites: null = sin límite.
        Schema::create('planes_saas', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 80);
            $table->string('slug', 80)->unique();
            $table->string('descripcion', 250)->nullable();
            $table->decimal('precio_mensual', 14, 2);
            $table->decimal('precio_anual', 14, 2);
            $table->unsignedInteger('max_empresas')->nullable();
            $table->unsignedInteger('max_usuarios')->nullable();
            $table->unsignedInteger('max_sucursales')->nullable(); // por empresa
            $table->unsignedInteger('max_comprobantes_mes')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('suscripciones_saas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cuenta_id')->constrained('cuentas')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('planes_saas')->restrictOnDelete();
            $table->string('ciclo', 10);  // prueba|mensual|anual
            $table->string('estado', 15)->default('vigente'); // vigente|reemplazada
            $table->date('inicio');
            $table->date('fin'); // inclusive
            $table->decimal('monto', 14, 2)->default(0);
            $table->string('referencia', 150)->nullable(); // operación bancaria (cobro manual hasta tener pasarela)
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['cuenta_id', 'estado']);
        });

        // Tablas generales de SUNAT, iguales para todos los clientes. Solo las edita el superadmin.
        Schema::create('tasas_tributarias', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 12); // detraccion (Cat.54) | percepcion (Cat.22) | retencion (Cat.23)
            $table->string('codigo', 3);
            $table->string('descripcion', 200);
            $table->decimal('porcentaje', 7, 4);
            $table->decimal('umbral', 14, 2)->nullable(); // aplica si el total es mayor
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['tipo', 'codigo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasas_tributarias');
        Schema::dropIfExists('suscripciones_saas');
        Schema::dropIfExists('planes_saas');
    }
};
