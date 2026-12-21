<?php

namespace App\Modules\Cuentas\Services;

use App\Integrations\SunatApi\Resources\ReversionApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\ComprobanteTributario;
use App\Models\Percepcion;
use App\Models\ResumenDiario;
use App\Models\Retencion;
use App\Models\Reversion;
use App\Models\User;
use App\Modules\Caja\Services\Tesoreria;
use App\Modules\Cuentas\Jobs\ProcesarReversion;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * Revierte ante SUNAT un comprobante de retención o de percepción aceptado. Nada cambia hasta que SUNAT acepta:
 * entonces la retención deja de contar como pagada al proveedor y lo percibido queda por devolver al cliente.
 */
final class GestorReversiones
{
    public function __construct(private readonly SunatApiFactory $factory, private readonly Tesoreria $tesoreria) {}

    public function api(): ReversionApi
    {
        return new ReversionApi($this->factory->actual());
    }

    /** @param class-string<Retencion|Percepcion> $clase */
    public function solicitar(string $clase, int $id, string $motivo, User $user): Reversion
    {
        $r = DB::transaction(function () use ($clase, $id, $motivo, $user): Reversion {
            $d = $clase::query()->lockForUpdate()->findOrFail($id);
            abort_unless($d->sunat_estado === ComprobanteTributario::ACEPTADO && $d->correlativo !== null, 422, 'Solo se revierte un comprobante aceptado por SUNAT.');
            // Sin respuesta podría estar en proceso: se espera una hora antes de permitir otro pedido.
            abort_if($d->reversiones()->where(fn ($q) => $q->whereIn('estado', [ResumenDiario::POR_ENVIAR, ResumenDiario::ENVIADO])
                ->orWhere(fn ($s) => $s->where('estado', ResumenDiario::SIN_RESPUESTA)->where('created_at', '>', now()->subHour())))->exists(),
                422, 'Ya hay una reversión en proceso para este comprobante.');
            $r = $d->reversiones()->create(['motivo' => $motivo, 'user_id' => $user->id]);
            activity('cuentas')->performedOn($d)->withProperties(['motivo' => $motivo])->log("Solicitud de reversión de {$d->numero}");

            return $r;
        }, 3);
        rescue(fn () => Bus::dispatch(new ProcesarReversion($r->empresa_id, $r->id)));

        return $r->refresh();
    }

    /** @return bool true si hay que consultarla otra vez más tarde */
    public function procesar(Reversion $r): bool
    {
        if ($r->estado === ResumenDiario::POR_ENVIAR) {
            // Antes de llamar: si el proceso muere a mitad, no debe repetirse el envío.
            $r->update(['estado' => ResumenDiario::SIN_RESPUESTA]);
            $e = $this->api()->crear($r, $r->documento());
            if ($e->ok()) {
                $this->guardar($r, $e);
            } else {
                $r->update([
                    'estado' => $e->esReintentable() ? ResumenDiario::SIN_RESPUESTA : ResumenDiario::ERROR,
                    'envio_error' => mb_substr($e->mensajeError(), 0, 500),
                ]);
            }

            return in_array($r->estado, Reversion::EN_CURSO, true);
        }
        if (! in_array($r->estado, Reversion::EN_CURSO, true)) {
            return false;
        }
        if ($r->api_id === null) {
            $this->recuperar($r);
        }
        if ($r->api_id !== null) {
            $e = $this->api()->estado($r);
            if ($e->ok()) {
                $this->guardar($r, $e);
            }
        }

        return in_array($r->estado, Reversion::EN_CURSO, true);
    }

    /** Lo percibido vuelve al cliente desde la caja de quien lo devuelve, una sola vez. */
    public function devolverPercepcion(int $id, string $metodo, ?string $referencia, User $user): Percepcion
    {
        return DB::transaction(function () use ($id, $metodo, $referencia, $user): Percepcion {
            $p = Percepcion::query()->with('comprobante:id,numero')->lockForUpdate()->findOrFail($id);
            abort_unless($p->sunat_estado === ComprobanteTributario::ANULADO && $p->caja_movimiento_id !== null && $p->devolucion_movimiento_id === null
                && $p->reversiones()->where('estado', ResumenDiario::ACEPTADO)->exists(), 422, 'Esta percepción no tiene nada por devolver.');
            $m = $this->tesoreria->devolverPercepcion($p, $metodo, BigDecimal::of($p->monto), $referencia, $user);
            $p->update(['devolucion_movimiento_id' => $m->id]);

            return $p;
        }, 3);
    }

    /** Se perdió la respuesta: busca en la API una comunicación con este comprobante que no sea de otra reversión. */
    private function recuperar(Reversion $r): void
    {
        $d = $r->documento();
        $conocidos = Reversion::query()->whereNotNull('api_id')->pluck('api_id')->all();
        $fila = collect($this->api()->listar($r)->datos ?? [])
            ->filter(fn ($f) => is_numeric($f['id'] ?? null) && ! in_array((int) $f['id'], $conocidos, true))
            ->first(fn ($f) => collect($f['detalles'] ?? [])->contains(fn ($x) => [$x['tipo_documento'] ?? null, $x['serie'] ?? null, (int) ($x['correlativo'] ?? 0)]
                === [$d->tipoDocumento(), $d->serie, $d->correlativo]));
        if ($fila !== null) {
            $r->update(['api_id' => (int) $fila['id']]);
        }
    }

    /** Mismo formato que la comunicación de baja: solo cuenta el estado del trámite. */
    private function guardar(Reversion $r, SunatApiResponse $e): void
    {
        $id = $e->dato('id_reversion') ?? $e->dato('id_anulacion') ?? $e->dato('id');
        $estado = $e->dato('estado_sunat');
        $r->update([
            'api_id' => $r->api_id ?? (is_numeric($id) ? (int) $id : null),
            'identificador' => $e->dato('identifier') ?? $r->identificador,
            'estado' => $estado === ResumenDiario::RECHAZADO ? ResumenDiario::RECHAZADO : ResumenDiario::ENVIADO,
            'sunat_codigo' => $e->dato('codigo_sunat'),
            'sunat_mensaje' => $e->dato('descripcion_sunat') ?: $this->sinDescripcion($e->dato('codigo_sunat')),
            'envio_error' => null,
        ]);
        if ($estado === ResumenDiario::ACEPTADO) {
            DB::transaction(function () use ($r): void {
                $d = $r->documento();
                $d->update(['sunat_estado' => ComprobanteTributario::ANULADO]);
                $r->update(['estado' => ResumenDiario::ACEPTADO]);
                activity('cuentas')->performedOn($d)->log("Reversión de {$d->numero} aceptada por SUNAT");
            }, 3);
        }
    }

    /** Los códigos 0100 a 0199 son fallas del sistema de SUNAT, no del documento: se puede volver a pedir. */
    private function sinDescripcion(mixed $codigo): ?string
    {
        return is_numeric($codigo) && (int) $codigo >= 100 && (int) $codigo <= 199
            ? "SUNAT no pudo procesar la solicitud (código {$codigo}). Vuelva a pedir la reversión."
            : null;
    }
}
