<?php

namespace App\Modules\Cuentas\Jobs;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Exceptions\IntegracionNoConfiguradaException;
use App\Models\Empresa;
use App\Models\Retencion;
use App\Modules\Cuentas\Services\EmisorRetencion;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Envía el comprobante de retención y consulta su estado. Lo que no termine lo retoma ventas:pendientes. */
final class ProcesarRetencion implements ShouldQueue
{
    use Queueable;

    /** Segundos de espera entre intentos. */
    private const ESPERAS = [5, 15, 60, 300];

    public int $tries = 5;

    public int $timeout = 80; // menor que retry_after de la cola

    public function __construct(public readonly int $empresaId, public readonly int $retencionId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('retencion-'.$this->retencionId))->dontRelease()->expireAfter(120)];
    }

    public function handle(EmpresaContext $context, EmisorRetencion $emisor): void
    {
        $empresa = Empresa::query()->find($this->empresaId);
        if (! $empresa) {
            return;
        }
        $repetir = $context->run($empresa, function () use ($emisor): bool {
            $r = Retencion::query()->with('compra')->find($this->retencionId);
            try {
                return $r !== null && $emisor->procesar($r);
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
