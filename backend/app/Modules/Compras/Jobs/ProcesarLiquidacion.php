<?php

namespace App\Modules\Compras\Jobs;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Exceptions\IntegracionNoConfiguradaException;
use App\Models\Empresa;
use App\Models\LiquidacionCompra;
use App\Modules\Compras\Services\EmisorLiquidacion;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Envía la liquidación de compra a la API. Con la cola síncrona, su estado se sigue consultando al abrirla. */
final class ProcesarLiquidacion implements ShouldQueue
{
    use Queueable;

    private const ESPERAS = [5, 15, 60, 300];

    public int $tries = 5;

    public int $timeout = 80;

    public function __construct(public readonly int $empresaId, public readonly int $liquidacionId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('liquidacion-'.$this->liquidacionId))->dontRelease()->expireAfter(120)];
    }

    public function handle(EmpresaContext $context, EmisorLiquidacion $emisor): void
    {
        $empresa = Empresa::query()->find($this->empresaId);
        if (! $empresa) {
            return;
        }
        $repetir = $context->run($empresa, function () use ($emisor): bool {
            $g = LiquidacionCompra::query()->with('items')->find($this->liquidacionId);
            try {
                return $g !== null && $emisor->procesar($g);
            } catch (IntegracionNoConfiguradaException $e) {
                $g->update(['envio_error' => $e->getMessage()]);

                return true;
            }
        });

        $espera = self::ESPERAS[$this->attempts() - 1] ?? null;
        if ($repetir && $espera !== null) {
            $this->release($espera);
        }
    }
}
