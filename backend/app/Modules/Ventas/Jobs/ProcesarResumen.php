<?php

namespace App\Modules\Ventas\Jobs;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Exceptions\IntegracionNoConfiguradaException;
use App\Models\Empresa;
use App\Models\ResumenDiario;
use App\Modules\Ventas\Services\ResumenBoletas;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Envía un resumen diario y consulta hasta conocer el estado de sus boletas. Lo que no termine lo retoma ventas:pendientes. */
final class ProcesarResumen implements ShouldQueue
{
    use Queueable;

    /** Segundos de espera entre intentos. */
    private const ESPERAS = [10, 30, 60, 300];

    public int $tries = 5;

    public int $timeout = 80; // menor que retry_after de la cola

    public function __construct(public readonly int $empresaId, public readonly int $resumenId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->resumenId))->dontRelease()->expireAfter(120)];
    }

    public function handle(EmpresaContext $context, ResumenBoletas $resumenes): void
    {
        $empresa = Empresa::query()->find($this->empresaId);
        if (! $empresa) {
            return;
        }
        $repetir = $context->run($empresa, function () use ($resumenes): bool {
            $r = ResumenDiario::query()->find($this->resumenId);
            try {
                return $r !== null && $resumenes->procesar($r);
            } catch (IntegracionNoConfiguradaException $e) {
                $r->update(['envio_error' => $e->getMessage()]);

                return true;
            }
        });

        $espera = self::ESPERAS[$this->attempts() - 1] ?? null;
        if ($repetir && $espera !== null) {
            $this->release($espera);
        }
    }
}
