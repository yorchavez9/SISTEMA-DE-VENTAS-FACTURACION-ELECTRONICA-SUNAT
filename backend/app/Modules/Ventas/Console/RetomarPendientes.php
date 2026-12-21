<?php

namespace App\Modules\Ventas\Console;

use App\Models\Baja;
use App\Models\Comprobante;
use App\Models\Percepcion;
use App\Models\ResumenDiario;
use App\Models\Retencion;
use App\Models\Reversion;
use App\Modules\Cuentas\Jobs\ProcesarPercepcion;
use App\Modules\Cuentas\Jobs\ProcesarRetencion;
use App\Modules\Cuentas\Jobs\ProcesarReversion;
use App\Modules\Ventas\Jobs\EmitirComprobante;
use App\Modules\Ventas\Jobs\ProcesarBaja;
use App\Modules\Ventas\Jobs\ProcesarResumen;
use Illuminate\Console\Command;

/** Tarea de plataforma: recorre todas las empresas, y cada trabajo fija la suya. */
final class RetomarPendientes extends Command
{
    protected $signature = 'ventas:pendientes';

    protected $description = 'Reencola comprobantes sin enviar o sin respuesta de SUNAT';

    public function handle(): int
    {
        $n = 0;
        Comprobante::query()->withoutGlobalScopes()
            ->where(fn ($q) => $q->whereIn('sunat_estado', [Comprobante::POR_ENVIAR, Comprobante::ENVIADO])
                ->orWhere(fn ($q) => $q->where('sunat_estado', Comprobante::PENDIENTE)->where('envio_modo', 'individual')))
            ->where('updated_at', '<', now()->subMinutes(10))->orderBy('id')->limit(500)->get(['id', 'empresa_id'])
            ->each(function (Comprobante $c) use (&$n): void {
                EmitirComprobante::dispatch($c->empresa_id, $c->id);
                $n++;
            });
        // Un resumen con boletas aún abiertas también se retoma, hasta una semana después.
        ResumenDiario::query()->withoutGlobalScopes()
            ->where(fn ($q) => $q->whereIn('estado', [ResumenDiario::POR_ENVIAR, ResumenDiario::ENVIADO, ResumenDiario::SIN_RESPUESTA])
                ->orWhere(fn ($q) => $q->where('estado', ResumenDiario::ACEPTADO)->whereHas('boletas', fn ($b) => $b->withoutGlobalScopes()
                    ->whereIn('sunat_estado', [Comprobante::PENDIENTE, Comprobante::ENVIADO]))))
            ->where('created_at', '>', now()->subDays(8))->where('updated_at', '<', now()->subMinutes(10))
            ->orderBy('id')->limit(200)->get(['id', 'empresa_id'])
            ->each(function (ResumenDiario $r) use (&$n): void {
                ProcesarResumen::dispatch($r->empresa_id, $r->id);
                $n++;
            });
        Retencion::query()->withoutGlobalScopes()->whereIn('sunat_estado', Retencion::EN_CURSO)
            ->where('updated_at', '<', now()->subMinutes(10))->orderBy('id')->limit(200)->get(['id', 'empresa_id'])
            ->each(function (Retencion $r) use (&$n): void {
                ProcesarRetencion::dispatch($r->empresa_id, $r->id);
                $n++;
            });
        Percepcion::query()->withoutGlobalScopes()->whereIn('sunat_estado', Percepcion::EN_CURSO)
            ->where('updated_at', '<', now()->subMinutes(10))->orderBy('id')->limit(200)->get(['id', 'empresa_id'])
            ->each(function (Percepcion $p) use (&$n): void {
                ProcesarPercepcion::dispatch($p->empresa_id, $p->id);
                $n++;
            });
        Baja::query()->withoutGlobalScopes()->whereIn('estado', Baja::EN_CURSO)
            ->where('created_at', '>', now()->subDays(8))->where('updated_at', '<', now()->subMinutes(10))
            ->orderBy('id')->limit(200)->get(['id', 'empresa_id'])
            ->each(function (Baja $b) use (&$n): void {
                ProcesarBaja::dispatch($b->empresa_id, $b->id);
                $n++;
            });
        Reversion::query()->withoutGlobalScopes()->whereIn('estado', Reversion::EN_CURSO)
            ->where('created_at', '>', now()->subDays(8))->where('updated_at', '<', now()->subMinutes(10))
            ->orderBy('id')->limit(200)->get(['id', 'empresa_id'])
            ->each(function (Reversion $r) use (&$n): void {
                ProcesarReversion::dispatch($r->empresa_id, $r->id);
                $n++;
            });
        $this->info("Reencolados: {$n}");

        return self::SUCCESS;
    }
}
