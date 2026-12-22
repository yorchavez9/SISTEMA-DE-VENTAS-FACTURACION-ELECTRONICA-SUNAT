<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('planes_saas', function (Blueprint $table) {
            // Módulos opcionales que incluye; null = todos.
            $table->json('modulos')->nullable()->after('max_comprobantes_mes');
        });

        Schema::create('pagos_saas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cuenta_id')->constrained('cuentas')->cascadeOnDelete();
            $table->foreignId('suscripcion_id')->nullable()->constrained('suscripciones_saas')->nullOnDelete();
            $table->date('fecha');
            $table->decimal('monto', 14, 2);
            $table->string('medio', 20);
            $table->string('referencia', 150)->nullable();
            $table->string('nota', 250)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['cuenta_id', 'fecha']);
        });

        // Hasta hoy, asignar un plan pagado implicaba haber recibido el pago: queda registrado como tal.
        DB::table('suscripciones_saas')->where('ciclo', '!=', 'prueba')->where('monto', '>', 0)->orderBy('id')
            ->each(fn ($s) => DB::table('pagos_saas')->insert([
                'cuenta_id' => $s->cuenta_id, 'suscripcion_id' => $s->id, 'fecha' => $s->inicio, 'monto' => $s->monto, 'medio' => 'otro',
                'referencia' => $s->referencia, 'nota' => 'Registrado al asignar el plan', 'created_by' => $s->created_by,
                'created_at' => $s->created_at, 'updated_at' => $s->created_at,
            ]));
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos_saas');
        Schema::table('planes_saas', fn (Blueprint $table) => $table->dropColumn('modulos'));
    }
};
