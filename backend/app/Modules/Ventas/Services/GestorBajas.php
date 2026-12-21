<?php

namespace App\Modules\Ventas\Services;

use App\Integrations\SunatApi\Resources\BajaApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\Baja;
use App\Models\Comprobante;
use App\Models\Percepcion;
use App\Models\ResumenDiario;
use App\Models\User;
use App\Modules\Caja\Services\Tesoreria;
use App\Modules\Ventas\Jobs\ProcesarBaja;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/** Anula ante SUNAT un comprobante aceptado. La venta y el stock solo cambian cuando SUNAT acepta la baja. */
final class GestorBajas
{
    public function __construct(
        private readonly SunatApiFactory $factory,
        private readonly RegistrarVenta $ventas,
        private readonly Tesoreria $tesoreria,
    ) {}

    public function api(): BajaApi
    {
        return new BajaApi($this->factory->actual());
    }

    public function solicitar(int $comprobanteId, string $motivo, User $user): Baja
    {
        $baja = DB::transaction(function () use ($comprobanteId, $motivo, $user): Baja {
            $c = Comprobante::query()->lockForUpdate()->findOrFail($comprobanteId);
            $this->exigirNotaAnulable($c);
            abort_if($c->aplicaciones()->whereHas('comprobante', fn ($q) => $q->where('estado', 'emitido'))->exists(), 422,
                'Este anticipo ya se descontó en una venta: no se puede dar de baja.');
            abort_if($c->notas()->where('estado', 'emitido')->exists(), 422, 'Este comprobante tiene notas de crédito o débito: ya no se puede dar de baja.');
            abort_if($c->percepciones()->where('sunat_estado', '!=', Percepcion::ANULADO)->exists(), 422,
                'Esta factura ya tiene comprobantes de percepción por sus cobros: no se puede dar de baja.');
            abort_unless($c->estado === 'emitido' && $c->sunat_estado === Comprobante::ACEPTADO, 422, 'Solo se da de baja un comprobante aceptado por SUNAT.');
            abort_if($c->fecha_emision->lt(today()->subDays(ResumenBoletas::PLAZO_DIAS)), 422,
                'Pasó el plazo de '.ResumenBoletas::PLAZO_DIAS.' días para darlo de baja: necesita una nota de crédito.');
            // Sin respuesta podría estar en proceso: se espera una hora antes de permitir otro pedido.
            abort_if($c->bajas()->where(fn ($q) => $q->whereIn('estado', [ResumenDiario::POR_ENVIAR, ResumenDiario::ENVIADO])
                ->orWhere(fn ($s) => $s->where('estado', ResumenDiario::SIN_RESPUESTA)->where('created_at', '>', now()->subHour())))->exists(),
                422, 'Ya hay una baja en proceso para este comprobante.');

            $boleta = $c->tipo_comprobante === Comprobante::BOLETA;
            // La API podría meter en el mismo resumen las boletas pendientes de esa fecha: primero deben salir en el suyo.
            abort_if($boleta && ResumenBoletas::pendientes(Comprobante::query())->whereDate('fecha_emision', $c->fecha_emision)->exists(), 422,
                'Hay boletas de esa fecha esperando su resumen diario. Envíelo antes en Facturación > Resúmenes diarios.');

            $baja = $c->bajas()->create(['via' => $boleta ? Baja::RESUMEN : Baja::COMUNICACION, 'motivo' => $motivo, 'user_id' => $user->id]);
            activity('ventas')->performedOn($c)->withProperties(['motivo' => $motivo])->log("Solicitud de baja de {$c->numero}");

            return $baja;
        }, 3);
        rescue(fn () => Bus::dispatch(new ProcesarBaja($baja->empresa_id, $baja->id)));

        return $baja->refresh();
    }

    /**
     * Una nota de factura se anula por comunicación de baja (carpeta 09). Las de boletas irían por resumen diario,
     * pero la API no documenta cómo incluirlas. Anular una nota de crédito que devolvió mercadería exigiría sacarla otra vez
     * del stock, quizá ya vendida, después de que SUNAT acepte: no se permite.
     */
    private function exigirNotaAnulable(Comprobante $c): void
    {
        if (! in_array($c->tipo_comprobante, [Comprobante::NOTA_CREDITO, Comprobante::NOTA_DEBITO], true)) {
            return;
        }
        abort_unless(str_starts_with($c->serie, 'F'), 422, 'La baja de notas de boletas aún no está disponible.');
        if ($c->tipo_comprobante === Comprobante::NOTA_CREDITO) {
            abort_if($c->movimientos()->exists(), 422, 'Esta nota devolvió mercadería al stock: no se puede dar de baja. Si la devolución no ocurrió, emita una nueva factura.');
            abort_if($this->tesoreria->tieneCobros($c), 422, 'Ya se devolvió dinero por esta nota: no se puede dar de baja.');
        }
    }

    /** @return bool true si hay que consultarla otra vez más tarde */
    public function procesar(Baja $b): bool
    {
        if ($b->estado === ResumenDiario::POR_ENVIAR) {
            // Antes de llamar: si el proceso muere a mitad, no debe repetirse el envío.
            $b->update(['estado' => ResumenDiario::SIN_RESPUESTA]);
            $e = $this->api()->crear($b);
            if ($e->ok()) {
                $this->guardar($b, $e);
            } else {
                $b->update([
                    'estado' => $e->esReintentable() ? ResumenDiario::SIN_RESPUESTA : ResumenDiario::ERROR,
                    'envio_error' => mb_substr($e->mensajeError(), 0, 500),
                ]);
            }

            return in_array($b->estado, Baja::EN_CURSO, true);
        }
        if (! in_array($b->estado, Baja::EN_CURSO, true)) {
            return false;
        }

        if ($b->api_id === null) {
            $this->recuperar($b);
        }
        if ($b->api_id !== null) {
            $e = $this->api()->estado($b);
            if ($e->ok()) {
                $this->guardar($b, $e);
            }
        }

        return in_array($b->estado, Baja::EN_CURSO, true);
    }

    /** Se perdió la respuesta: busca en la API un trámite de este comprobante que no sea de una baja anterior. */
    private function recuperar(Baja $b): void
    {
        $c = $b->comprobante;
        $conocidos = Baja::query()->where('via', $b->via)->whereNotNull('api_id')->pluck('api_id')->all();
        $filas = collect($this->api()->listar($b)->datos ?? [])
            ->filter(fn ($f) => is_numeric($f['id'] ?? null) && ! in_array((int) $f['id'], $conocidos, true));

        foreach ($b->via === Baja::RESUMEN ? $filas->where('fecha_referencia', $c->fecha_emision->toDateString())->take(5) : $filas as $fila) {
            $b->api_id = (int) $fila['id'];
            // La lista de resúmenes no dice qué boletas llevan; la de comunicaciones sí trae su detalle.
            $es = $b->via === Baja::RESUMEN
                ? collect($this->api()->estado($b)->dato('documentos'))->contains(fn ($d) => (int) ($d['id'] ?? 0) === $c->api_id)
                : collect($fila['detalles'] ?? [])->contains(fn ($d) => [$d['tipo_documento'] ?? null, $d['serie'] ?? null, (int) ($d['correlativo'] ?? 0)]
                    === [$c->tipo_comprobante, $c->serie, $c->correlativo]);
            if ($es) {
                $b->save();

                return;
            }
        }
        $b->api_id = null;
    }

    /**
     * Formato comprobado en beta. Solo cuenta el estado del trámite: la API marca el comprobante como "anulado"
     * en cuanto recibe el pedido, antes de que SUNAT responda.
     */
    private function guardar(Baja $b, SunatApiResponse $e): void
    {
        $id = $e->dato('id_resumen') ?? $e->dato('id_anulacion');
        $estado = $e->dato('estado_sunat');
        $b->update([
            'api_id' => $b->api_id ?? (is_numeric($id) ? (int) $id : null),
            'identificador' => $e->dato('identifier') ?? $b->identificador,
            'estado' => $estado === ResumenDiario::RECHAZADO ? ResumenDiario::RECHAZADO : ResumenDiario::ENVIADO,
            'sunat_codigo' => $e->dato('codigo_sunat'),
            'sunat_mensaje' => $e->dato('descripcion_sunat'),
            'envio_error' => null,
        ]);
        if ($estado === ResumenDiario::ACEPTADO) {
            $this->aceptar($b);
        }
    }

    private function aceptar(Baja $b): void
    {
        DB::transaction(function () use ($b): void {
            $this->ventas->anularAceptado($b->comprobante_id, $b->user_id);
            $b->update(['estado' => ResumenDiario::ACEPTADO, 'envio_error' => null]);
        }, 3);
    }
}
