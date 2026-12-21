<?php

namespace App\Modules\Ventas\Jobs;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Exceptions\IntegracionNoConfiguradaException;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Modules\Ventas\Services\EmisorSunat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Envía el comprobante y consulta su estado hasta que SUNAT responda. Lo que no termine lo retoma ventas:pendientes. */
final class EmitirComprobante implements ShouldQueue
{
    use Queueable;

    /** Segundos de espera entre intentos. */
    private const ESPERAS = [5, 15, 60, 300];

    public int $tries = 5;

    public int $timeout = 80; // menor que retry_after de la cola

    /** @param bool $enviar true si el usuario pidió enviar uno que estaba pendiente (envío diferido) */
    public function __construct(public readonly int $empresaId, public readonly int $comprobanteId, public readonly bool $enviar = false) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->comprobanteId))->dontRelease()->expireAfter(120)];
    }

    public function handle(EmpresaContext $context, EmisorSunat $emisor): void
    {
        $empresa = Empresa::query()->find($this->empresaId);
        if (! $empresa) {
            return;
        }
        $repetir = $context->run($empresa, function () use ($emisor): bool {
            $c = Comprobante::query()->with(['items', 'cuotas'])->find($this->comprobanteId);
            if ($c?->tipo_comprobante === Comprobante::NOTA_VENTA) {
                return false; // interna: nunca sale a la API
            }
            try {
                if ($this->enviar && $c?->sunat_estado === Comprobante::PENDIENTE && $c->api_id !== null) {
                    $r = $emisor->enviar($c);

                    return $r->ok() || $r->esReintentable();
                }

                return $c !== null && $emisor->procesar($c);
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
