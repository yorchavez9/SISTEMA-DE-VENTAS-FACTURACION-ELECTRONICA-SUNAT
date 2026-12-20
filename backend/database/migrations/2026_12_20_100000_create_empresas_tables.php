<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empresas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cuenta_id')->constrained('cuentas')->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            $table->char('ruc', 11);
            $table->string('razon_social', 200);
            $table->string('nombre_comercial', 200)->nullable();
            $table->string('direccion', 250)->nullable();
            $table->char('ubigeo', 6)->nullable();
            $table->string('departamento', 60)->nullable();
            $table->string('provincia', 60)->nullable();
            $table->string('distrito', 60)->nullable();
            $table->string('telefono', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('tax_regime', 10)->default('general'); // general|rer|mype|rus
            $table->char('nrus_categoria', 1)->nullable();
            $table->decimal('igv_rate_override', 7, 4)->nullable();
            $table->string('entorno', 12)->default('beta'); // beta|production
            $table->boolean('es_agente_retencion')->default(false);
            $table->boolean('es_agente_percepcion')->default(false);
            $table->string('cuenta_detracciones', 30)->nullable();
            $table->string('boleta_envio_default', 12)->default('individual'); // individual|resumen
            $table->boolean('envio_diferido')->default(false);
            $table->char('moneda_base', 3)->default('PEN');
            $table->string('logo_path')->nullable();
            $table->string('estado', 20)->default('activa');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['cuenta_id', 'ruc']);
        });

        Schema::create('empresa_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('estado', 20)->default('activo');
            $table->timestamps();

            $table->unique(['empresa_id', 'user_id']);
        });

        // Conexión a la API de facturación: la ingresa cada cliente.
        // SOL, clave y archivo del certificado NO se guardan (pasan directo a la API).
        Schema::create('empresa_integraciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->unique()->constrained('empresas')->cascadeOnDelete();
            $table->string('api_base_url', 255)->nullable();
            $table->text('api_key')->nullable();    // cifrado
            $table->text('api_secret')->nullable(); // cifrado
            $table->string('estado', 20)->default('sin_configurar'); // sin_configurar|verificada|error
            $table->timestamp('verificada_at')->nullable();
            $table->text('ultimo_error')->nullable();
            $table->boolean('sol_configurado')->default(false);
            $table->boolean('certificado_configurado')->default(false);
            $table->date('cert_vence_at')->nullable();
            $table->boolean('gre_configurado')->default(false);
            $table->boolean('sire_habilitado')->default(false);
            $table->string('plan_api', 50)->nullable();
            $table->json('uso_api')->nullable();
            $table->timestamp('uso_api_at')->nullable();
            $table->timestamps();
        });

        Schema::create('integracion_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->uuid('correlation_id')->index();
            $table->string('metodo', 8);
            $table->string('endpoint', 255);
            $table->json('request')->nullable();  // sanitizado
            $table->longText('response')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('resultado', 30); // ok|validacion|credenciales|duplicado|transitorio|desconocido
            $table->unsignedInteger('duracion_ms')->default(0);
            $table->string('documento_type', 100)->nullable();
            $table->unsignedBigInteger('documento_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['empresa_id', 'created_at']);
            $table->index(['documento_type', 'documento_id']);
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('clave', 100);
            $table->string('ruta', 255);
            $table->char('hash_request', 64);
            $table->unsignedSmallInteger('status')->nullable();
            $table->longText('respuesta')->nullable();
            $table->timestamp('expira_at')->index();
            $table->timestamps();

            $table->unique(['empresa_id', 'user_id', 'clave']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('integracion_logs');
        Schema::dropIfExists('empresa_integraciones');
        Schema::dropIfExists('empresa_user');
        Schema::dropIfExists('empresas');
    }
};
