<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Campos de PUT /empresa de la API que faltaban: varios teléfonos y correos, mensaje promocional y datos de pago impresos. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->json('telefonos')->nullable()->after('email');
            $table->json('emails')->nullable()->after('telefonos');
            $table->string('mensaje_promocional', 500)->nullable()->after('mensaje_agradecimiento');
            $table->json('cuentas_en_comprobantes')->nullable()->after('mensaje_promocional');
            $table->json('billeteras_digitales')->nullable()->after('cuentas_en_comprobantes');
        });

        // El teléfono y el correo de hoy pasan a ser el primero de cada lista.
        DB::table('empresas')->orderBy('id')->each(fn ($e) => DB::table('empresas')->where('id', $e->id)->update([
            'telefonos' => json_encode(filled($e->telefono) ? [$e->telefono] : []),
            'emails' => json_encode(filled($e->email) ? [$e->email] : []),
        ]));
    }

    public function down(): void
    {
        Schema::table('empresas', fn (Blueprint $table) => $table->dropColumn(['telefonos', 'emails', 'mensaje_promocional', 'cuentas_en_comprobantes', 'billeteras_digitales']));
    }
};
