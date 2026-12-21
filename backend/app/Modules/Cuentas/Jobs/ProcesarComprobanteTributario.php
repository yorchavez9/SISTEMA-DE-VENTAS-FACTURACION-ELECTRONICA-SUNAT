<?php

namespace App\Modules\Cuentas\Jobs;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Exceptions\IntegracionNoConfiguradaException;
use App\Models\ComprobanteTributario;
use App\Models\Empresa;
use App\Modules\Cuentas\Services\EmisorComprobanteTributario;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Envía el comprobante de retención o percepción y consulta su estado. Lo que no termine lo retoma ventas:pendientes. */
abstract class ProcesarComprobanteTributario implements ShouldQueue
{
    use Queueable;

    /** Segundos de espera entre intentos. */
    private const ESPERAS = [5, 15, 60, 300];

    public int $tries = 5;

    public int $timeout = 80; // menor que retry_after de la cola

    abstract protected function id(): int;

    abstract protected function empresa(): int;

    abstract protected function buscar(): ?ComprobanteTributario;

    abstract protected function emisor(): EmisorComprobanteTributario;

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping(class_basename($this).'-'.$this->id()))->dontRelease()->expireAfter(120)];
    }

    public function handle(EmpresaContext $context): void
    {
        $empresa = Empresa::query()->find($this->empresa());
        if (! $empresa) {
            return;
        }
        $repetir = $context->run($empresa, function (): bool {
            $c = $this->buscar();
            try {
                return $c !== null && $this->emisor()->procesar($c);
            } catch (IntegracionNoConfiguradaException $e) {
                $c->update(['envio_error' => $e->getMessage()]);

                return true;
            }
        });

        $espera = self::ESPERAS[$this->attempts() - 1] ?? null;
        if ($repetir && $espera !== null) {
            $this->release($espera);
        }
    }
}
