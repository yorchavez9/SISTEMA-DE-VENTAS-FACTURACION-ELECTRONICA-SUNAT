<?php

namespace App\Modules\Cuentas\Jobs;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Exceptions\IntegracionNoConfiguradaException;
use App\Models\Empresa;
use App\Models\Reversion;
use App\Modules\Cuentas\Services\GestorReversiones;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Envía una reversión y consulta hasta saber si SUNAT la aceptó. Lo que no termine lo retoma ventas:pendientes. */
final class ProcesarReversion implements ShouldQueue
{
    use Queueable;

    /** Segundos de espera entre intentos. */
    private const ESPERAS = [10, 30, 60, 300];

    public int $tries = 5;

    public int $timeout = 80; // menor que retry_after de la cola

    public function __construct(public readonly int $empresaId, public readonly int $reversionId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('reversion-'.$this->reversionId))->dontRelease()->expireAfter(120)];
    }

    public function handle(EmpresaContext $context, GestorReversiones $gestor): void
    {
        $empresa = Empresa::query()->find($this->empresaId);
        if (! $empresa) {
            return;
        }
        $repetir = $context->run($empresa, function () use ($gestor): bool {
            $b = Reversion::query()->find($this->reversionId);
            try {
                return $b !== null && $gestor->procesar($b);
            } catch (IntegracionNoConfiguradaException $e) {
                $b->update(['envio_error' => $e->getMessage()]);

                return true;
            }
        });

        $espera = self::ESPERAS[$this->attempts() - 1] ?? null;
        if ($repetir && $espera !== null) {
            $this->release($espera);
        }
    }
}
