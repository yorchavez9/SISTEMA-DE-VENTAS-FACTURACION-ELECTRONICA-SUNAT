<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cotizaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->unsignedInteger('numero');
            $table->date('fecha');
            $table->date('valida_hasta');
            $table->foreignId('tercero_id')->nullable()->constrained('terceros')->restrictOnDelete();
            $table->char('cliente_tipo_doc', 1);
            $table->string('cliente_num_doc', 15);
            $table->string('cliente_nombre', 250);
            $table->string('cliente_direccion', 250)->nullable();
            foreach (['gravadas', 'exoneradas', 'inafectas', 'descuentos', 'isc', 'igv', 'icbper', 'total'] as $monto) {
                $table->decimal($monto, 14, 2)->default(0);
            }
            $table->decimal('tasa_igv', 7, 4);
            $table->string('condiciones', 500)->nullable(); // se imprime
            $table->string('estado', 10)->default('pendiente'); // pendiente|aceptada|descartada
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['empresa_id', 'numero']);
        });

        Schema::create('cotizacion_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cotizacion_id')->constrained('cotizaciones')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $table->string('codigo', 30);
            $table->string('descripcion', 250);
            $table->string('unidad', 3);
            $table->decimal('cantidad', 18, 6);
            $table->decimal('precio_unitario', 18, 6); // con impuestos, sin ICBPER
            $table->decimal('descuento', 14, 2)->default(0); // sin impuestos
            $table->decimal('total', 14, 2);
        });

        Schema::table('comprobantes', function (Blueprint $table) {
            $table->foreignId('cotizacion_id')->nullable()->after('serie_id')->constrained('cotizaciones')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', fn (Blueprint $table) => $table->dropConstrainedForeignId('cotizacion_id'));
        Schema::dropIfExists('cotizacion_items');
        Schema::dropIfExists('cotizaciones');
    }
};
