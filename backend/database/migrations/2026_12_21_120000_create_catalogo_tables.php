<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['categorias', 'marcas', 'listas_precio'] as $tabla) {
            Schema::create($tabla, function (Blueprint $table) {
                $table->id();
                $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
                $table->string('nombre', 100);
                $table->timestamps();

                $table->unique(['empresa_id', 'nombre']);
            });
        }

        Schema::create('productos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('tipo', 10); // bien|servicio (los bienes siempre controlan stock)
            $table->string('sku', 30);
            $table->string('codigo_barras', 50)->nullable();
            $table->string('nombre', 250);
            $table->foreignId('categoria_id')->nullable()->constrained('categorias')->restrictOnDelete();
            $table->foreignId('marca_id')->nullable()->constrained('marcas')->restrictOnDelete();
            $table->string('unidad', 3); // Cat.03
            $table->char('cod_producto_sunat', 8)->nullable(); // Cat.25
            $table->char('tip_afe_igv', 2)->default('10'); // Cat.07
            $table->char('tip_sis_isc', 2)->nullable(); // Cat.08; null = no afecto a ISC
            $table->decimal('porcentaje_isc', 7, 4)->nullable();
            $table->boolean('afecto_icbper')->default(false);
            $table->foreignId('detraccion_tasa_id')->nullable()->constrained('tasas_tributarias')->restrictOnDelete();
            $table->boolean('sujeto_percepcion')->default(false);
            $table->decimal('precio_venta', 18, 6); // con impuestos
            $table->decimal('precio_compra', 18, 6)->nullable(); // con impuestos, referencial
            $table->decimal('stock_minimo', 18, 6)->default(0);
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'sku']);
            $table->unique(['empresa_id', 'codigo_barras']);
            $table->index(['empresa_id', 'nombre']);
        });

        // Precio especial de una lista a partir de cierta cantidad.
        Schema::create('producto_precios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->foreignId('lista_precio_id')->constrained('listas_precio')->restrictOnDelete();
            $table->decimal('cantidad_minima', 18, 6)->default(1);
            $table->decimal('precio', 18, 6);

            $table->unique(['producto_id', 'lista_precio_id', 'cantidad_minima'], 'producto_precios_unico');
        });
    }

    public function down(): void
    {
        foreach (['producto_precios', 'productos', 'listas_precio', 'marcas', 'categorias'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
