<?php

namespace App\Modules\Guias\Jobs;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Exceptions\IntegracionNoConfiguradaException;
use App\Models\Empresa;
use App\Models\Guia;
use App\Modules\Guias\Services\EmisorGuia;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Envía la guía a la API. Con la cola síncrona, su estado se sigue consultando al abrirla. */
final class ProcesarGuia implements ShouldQueue
{
    use Queueable;

    private const ESPERAS = [5, 15, 60, 300];

    public int $tries = 5;

    public int $timeout = 80;

    public function __construct(public readonly int $empresaId, public readonly int $guiaId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('guia-'.$this->guiaId))->dontRelease()->expireAfter(120)];
    }

    public function handle(EmpresaContext $context, EmisorGuia $emisor): void
    {
        $empresa = Empresa::query()->find($this->empresaId);
        if (! $empresa) {
            return;
        }
        $repetir = $context->run($empresa, function () use ($emisor): bool {
            $g = Guia::query()->with('items')->find($this->guiaId);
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
