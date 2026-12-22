<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cuentas bancarias de la empresa. Los cobros y pagos que no son en efectivo quedan en la cuenta de su medio. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cuentas_bancarias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('banco', 60);
            $table->string('numero', 30);
            $table->string('cci', 20)->nullable();
            $table->char('moneda', 3)->default('PEN');
            $table->json('metodos')->nullable(); // medios de pago que recibe (CajaMovimiento::METODOS sin efectivo)
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'banco', 'numero']);
        });

        Schema::table('caja_movimientos', function (Blueprint $table) {
            $table->foreignId('cuenta_bancaria_id')->nullable()->after('metodo')->constrained('cuentas_bancarias')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('caja_movimientos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cuenta_bancaria_id');
        });
        Schema::dropIfExists('cuentas_bancarias');
    }
};
