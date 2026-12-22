<?php

namespace App\Modules\Ventas\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Cotizacion;
use App\Models\Empresa;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class Cotizaciones
{
    public function __construct(private readonly EmpresaContext $context, private readonly PreparadorVenta $preparador, private readonly RegistroInterno $registro) {}

    /** @param array<string, mixed> $entrada */
    public function crear(array $entrada, User $user): Cotizacion
    {
        $datos = $this->preparador->cotizar($entrada, $user);

        $c = DB::transaction(function () use ($datos, $user): Cotizacion {
            // El bloqueo de la empresa evita números repetidos.
            Empresa::query()->lockForUpdate()->findOrFail($this->context->id());
            $c = Cotizacion::create([
                ...$datos['cabecera'], 'numero' => (int) Cotizacion::query()->max('numero') + 1, 'fecha' => today()->toDateString(), 'user_id' => $user->id,
            ]);
            $this->guardarItems($c, $datos['items']);

            return $c;
        }, 3);

        return $this->registrar($c);
    }

    /** Vuelve a quedar en borrador: lo que el cliente aceptó ya no es lo mismo. @param array<string, mixed> $entrada */
    public function actualizar(int $id, array $entrada, User $user): Cotizacion
    {
        $datos = $this->preparador->cotizar($entrada, $user);

        $c = DB::transaction(function () use ($id, $datos): Cotizacion {
            $c = $this->abierta($id);
            $antes = $c->only(['total', 'valida_hasta']);
            $c->update([...$datos['cabecera'], 'estado' => 'borrador']);
            $c->items()->delete();
            $this->guardarItems($c, $datos['items']);
            activity('ventas')->performedOn($c)->withProperties(['antes' => $antes, 'ahora' => $c->only(array_keys($antes))])->log("Edición de cotización {$c->numero}");

            return $c;
        }, 3);

        return $this->registrar($c->unsetRelation('items'));
    }

    public function cambiarEstado(int $id, string $estado): Cotizacion
    {
        $c = DB::transaction(function () use ($id, $estado): Cotizacion {
            $c = $this->abierta($id);
            $c->update(['estado' => $estado]);
            activity('ventas')->performedOn($c)->log("Cotización {$c->numero}: {$estado}");

            return $c;
        }, 3);
        rescue(fn () => $this->registro->estadoCotizacion($c));

        return $c;
    }

    /** Registra (o actualiza) en la API. La cotización ya está guardada: un fallo queda anotado para reintentarlo. */
    public function registrar(Cotizacion $c): Cotizacion
    {
        rescue(fn () => $this->registro->cotizacion($c));

        return $c;
    }

    private function abierta(int $id): Cotizacion
    {
        $c = Cotizacion::query()->lockForUpdate()->findOrFail($id);
        abort_if(in_array($c->situacion(), ['facturada', 'rechazada'], true), 422, (string) $c->impedimento());

        return $c;
    }

    /** @param list<array<string, mixed>> $items */
    private function guardarItems(Cotizacion $c, array $items): void
    {
        $campos = array_flip(['producto_id', 'codigo', 'descripcion', 'unidad', 'cantidad', 'precio_unitario', 'descuento', 'total']);
        $c->items()->createMany(array_map(fn (array $i) => array_intersect_key($i, $campos), $items));
    }
}
