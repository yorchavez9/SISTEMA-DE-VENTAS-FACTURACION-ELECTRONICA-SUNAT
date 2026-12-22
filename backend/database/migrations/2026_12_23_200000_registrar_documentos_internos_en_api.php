<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cotizaciones y notas de venta también se registran en la API (carpetas 21 y 22 de la colección: documentos internos,
 * no van a SUNAT). La nota de venta guarda su id aparte de api_id porque al convertirse en boleta o factura ese
 * campo pasa a ser el del comprobante electrónico.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->unsignedBigInteger('api_id')->nullable()->after('estado');
            $table->string('api_error', 500)->nullable()->after('api_id');
            $table->string('estado', 10)->default('borrador')->change();
        });
        // Estados de la API: borrador | enviada | aceptada | rechazada | vencida.
        DB::table('cotizaciones')->where('estado', 'pendiente')->update(['estado' => 'borrador']);
        DB::table('cotizaciones')->where('estado', 'descartada')->update(['estado' => 'rechazada']);

        Schema::table('comprobantes', function (Blueprint $table) {
            $table->unsignedBigInteger('nota_venta_api_id')->nullable()->after('nota_venta');
            $table->string('nota_venta_api_error', 500)->nullable()->after('nota_venta_api_id');
            $table->json('nota_venta_api_pagos')->nullable()->after('nota_venta_api_error'); // ids de los pagos registrados en la API
        });
    }

    public function down(): void
    {
        Schema::table('comprobantes', fn (Blueprint $table) => $table->dropColumn(['nota_venta_api_id', 'nota_venta_api_error', 'nota_venta_api_pagos']));
        DB::table('cotizaciones')->where('estado', 'rechazada')->update(['estado' => 'descartada']);
        DB::table('cotizaciones')->whereIn('estado', ['borrador', 'enviada'])->update(['estado' => 'pendiente']);
        DB::table('cotizaciones')->where('estado', 'vencida')->update(['estado' => 'pendiente']);
        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->dropColumn(['api_id', 'api_error']);
            $table->string('estado', 10)->default('pendiente')->change();
        });
    }
};
