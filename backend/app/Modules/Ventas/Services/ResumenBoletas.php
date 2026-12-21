<?php

namespace App\Modules\Ventas\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Resources\ResumenApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\Comprobante;
use App\Models\ResumenDiario;
use App\Modules\Ventas\Jobs\ProcesarResumen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/** Agrupa las boletas pendientes de una fecha y las lleva a SUNAT en un solo envío. */
final class ResumenBoletas
{
    /** Plazo de SUNAT: fecha de emisión + 7 días. */
    public const PLAZO_DIAS = 7;

    /** Boletas que se consultan por intento, para no pasar del tiempo máximo del trabajo. */
    private const POR_INTENTO = 50;

    public function __construct(
        private readonly EmpresaContext $context,
        private readonly SunatApiFactory $factory,
        private readonly EmisorSunat $emisor,
    ) {}

    public function api(): ResumenApi
    {
        return new ResumenApi($this->factory->actual());
    }

    /**
     * Boletas que esperan un resumen. Incluye las de envío diferido, porque la API toma todas las pendientes de la fecha.
     *
     * @param  Builder<Comprobante>  $query
     * @return Builder<Comprobante>
     */
    public static function pendientes(Builder $query): Builder
    {
        return $query->where('tipo_comprobante', Comprobante::BOLETA)->where('estado', 'emitido')
            ->where('sunat_estado', Comprobante::PENDIENTE)->whereNotNull('api_id')->whereIn('envio_modo', ['resumen', 'diferido'])
            ->where(fn (Builder $q) => $q->whereNull('resumen_id')->orWhereIn('resumen_id', ResumenDiario::query()->withoutGlobalScopes()->select('id')
                ->where(fn (Builder $r) => $r->whereIn('estado', [ResumenDiario::ERROR, ResumenDiario::RECHAZADO])
                    ->orWhere(fn (Builder $s) => $s->where('estado', ResumenDiario::SIN_RESPUESTA)->where('updated_at', '<', now()->subHour())))));
    }

    public function generar(string $fecha, ?int $userId): ResumenDiario
    {
        $resumen = DB::transaction(function () use ($fecha, $userId): ResumenDiario {
            // El bloqueo evita que dos personas (o la tarea nocturna) envíen dos veces las mismas boletas.
            $boletas = self::pendientes(Comprobante::query())->whereDate('fecha_emision', $fecha)->lockForUpdate()->get(['id', 'total']);
            abort_if($boletas->isEmpty(), 422, 'No hay boletas pendientes de resumen en esa fecha.');

            $r = ResumenDiario::create([
                'fecha_resumen' => $fecha, 'cantidad' => $boletas->count(), 'total' => $boletas->sum(fn ($b) => (float) $b->total), 'user_id' => $userId,
            ]);
            Comprobante::query()->whereKey($boletas->modelKeys())->update(['resumen_id' => $r->id]);

            return $r;
        }, 3);
        rescue(fn () => Bus::dispatch(new ProcesarResumen($this->context->require()->id, $resumen->id)));

        return $resumen->refresh();
    }

    /** @return bool true si hay que consultarlo otra vez más tarde */
    public function procesar(ResumenDiario $r): bool
    {
        if ($r->estado === ResumenDiario::POR_ENVIAR) {
            $this->enviar($r);

            return in_array($r->estado, [ResumenDiario::ENVIADO, ResumenDiario::SIN_RESPUESTA, ResumenDiario::ACEPTADO], true);
        }
        if ($r->estado === ResumenDiario::ERROR) {
            return false;
        }
        if ($r->api_id !== null && $r->estado === ResumenDiario::ENVIADO) {
            $e = $this->api()->estado($r);
            if ($e->ok()) {
                $this->guardar($r, $e);
            }
        }

        return $this->actualizarBoletas($r);
    }

    private function enviar(ResumenDiario $r): void
    {
        // La API incluiría también una boleta individual que siga pendiente: se envía antes por su cuenta.
        $sueltas = Comprobante::query()->where('tipo_comprobante', Comprobante::BOLETA)->where('envio_modo', 'individual')
            ->where('sunat_estado', Comprobante::PENDIENTE)->whereNotNull('api_id')->whereDate('fecha_emision', $r->fecha_resumen)->get();
        foreach ($sueltas as $boleta) {
            $e = $this->emisor->enviar($boleta);
            if (! $e->ok()) {
                $r->update(['estado' => ResumenDiario::ERROR,
                    'envio_error' => mb_substr("La boleta {$boleta->numero}, de envío individual, sigue pendiente: ".$e->mensajeError(), 0, 500)]);

                return;
            }
        }

        // Antes de llamar: si el proceso muere a mitad, no debe repetirse el envío.
        $r->update(['estado' => ResumenDiario::SIN_RESPUESTA]);
        $e = $this->api()->crear($r);
        if ($e->ok()) {
            $r->update(['estado' => ResumenDiario::ENVIADO, 'api_id' => is_numeric($e->dato('id')) ? (int) $e->dato('id') : null, 'envio_error' => null]);
            $this->guardar($r, $e);

            return;
        }
        $r->update([
            'estado' => $e->esReintentable() ? ResumenDiario::SIN_RESPUESTA : ResumenDiario::ERROR,
            'envio_error' => mb_substr($e->mensajeError(), 0, 500),
        ]);
    }

    /** El formato de la respuesta no está documentado: se espera el mismo bloque "sunat" de facturas y boletas, y si falta deciden las boletas. */
    private function guardar(ResumenDiario $r, SunatApiResponse $e): void
    {
        $estado = $e->dato('sunat.estado');
        $texto = fn (mixed $v) => is_scalar($v) ? (string) $v : null;
        $r->update([
            'estado' => in_array($estado, [ResumenDiario::ACEPTADO, ResumenDiario::RECHAZADO], true) ? $estado : ResumenDiario::ENVIADO,
            'sunat_codigo' => $texto($e->dato('sunat.codigo')) ?? $r->sunat_codigo,
            'sunat_mensaje' => $texto($e->dato('sunat.descripcion')) ?? $r->sunat_mensaje,
        ]);
    }

    /** El estado de cada boleta se lee de la propia boleta, que es un formato comprobado. */
    private function actualizarBoletas(ResumenDiario $r): bool
    {
        $abiertas = fn () => $r->boletas()->whereIn('sunat_estado', [Comprobante::PENDIENTE, Comprobante::ENVIADO]);
        foreach ($abiertas()->reorder('updated_at')->orderBy('id')->limit(self::POR_INTENTO)->get() as $boleta) {
            $this->emisor->procesar($boleta);
            $boleta->touch(); // las que siguen abiertas pasan al final de la fila
        }
        if ($abiertas()->exists()) {
            return $r->estado !== ResumenDiario::RECHAZADO;
        }
        if (in_array($r->estado, [ResumenDiario::ENVIADO, ResumenDiario::SIN_RESPUESTA], true)) {
            $rechazada = $r->boletas()->where('sunat_estado', Comprobante::RECHAZADO)->exists();
            $r->update(['estado' => $rechazada ? ResumenDiario::RECHAZADO : ResumenDiario::ACEPTADO, 'envio_error' => null]);
        }

        return false;
    }
}
