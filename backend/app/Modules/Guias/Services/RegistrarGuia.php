<?php

namespace App\Modules\Guias\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Almacen;
use App\Models\Comprobante;
use App\Models\EmpresaIntegracion;
use App\Models\Guia;
use App\Models\GuiaItem;
use App\Models\Producto;
use App\Models\Serie;
use App\Models\Sucursal;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Guias\Jobs\ProcesarGuia;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Guía de remisión remitente por venta (motivo 01) o entre establecimientos propios (04). No mueve stock. */
final class RegistrarGuia
{
    public function __construct(private readonly EmpresaContext $context) {}

    /** @param array<string, mixed> $d validados por GuiaController */
    public function crear(array $d, User $user): Guia
    {
        $integracion = EmpresaIntegracion::query()->first();
        abort_unless((bool) $integracion?->estaVerificada(), 422, 'Conecte la API de facturación antes de emitir guías.');
        abort_unless($integracion->gre_configurado, 422, 'Registre las credenciales de guías de remisión en Configuración > SUNAT y certificado.');

        $guia = DB::transaction(function () use ($d, $user): Guia {
            $serie = Serie::query()->where('tipo_comprobante', '09')->where('activo', true)->whereNotNull('api_serie_id')->find($d['serie_id'])
                ?? throw ValidationException::withMessages(['serie_id' => 'Elija una serie de guía de remisión activa.']);
            $partida = Almacen::query()->with('sucursal')->findOrFail($d['almacen_id']);
            $this->exigirDireccion($partida->sucursal, 'almacen_id');
            $productos = $this->productos($d['items']);

            $datos = [
                'serie_id' => $serie->id, 'serie' => $serie->serie, 'fecha_emision' => today()->toDateString(), 'fecha_traslado' => $d['fecha_traslado'],
                'cod_traslado' => $d['cod_traslado'], 'mod_traslado' => $d['mod_traslado'], 'almacen_id' => $partida->id,
                'partida_ubigeo' => $partida->sucursal->ubigeo, 'partida_direccion' => $partida->sucursal->direccion,
                'peso_total' => $d['peso_total'], 'und_peso_total' => $d['und_peso_total'], 'num_bultos' => $d['num_bultos'] ?? null,
                ...$this->transporte($d), 'sunat_estado' => Guia::POR_ENVIAR, 'user_id' => $user->id,
            ];
            $datos += $d['cod_traslado'] === Guia::ENTRE_ESTABLECIMIENTOS
                ? $this->entreEstablecimientos($partida, (int) $d['llegada_almacen_id'])
                : $this->porVenta($d, $productos);

            $g = Guia::create($datos);
            $g->items()->createMany(collect($d['items'])->map(fn ($i) => [
                'producto_id' => $i['producto_id'], 'codigo' => $productos[$i['producto_id']]->sku ?: (string) $i['producto_id'],
                'descripcion' => $productos[$i['producto_id']]->nombre, 'unidad' => $productos[$i['producto_id']]->unidad,
                'cantidad' => (string) BigDecimal::of((string) $i['cantidad']),
            ])->all());
            activity('guias')->performedOn($g)->withProperties(['motivo' => $g->cod_traslado])->log('Guía de remisión '.$g->serie);

            return $g;
        }, 3);

        ProcesarGuia::dispatch($guia->empresa_id, $guia->id);

        return $guia->refresh();
    }

    /**
     * Lo que falta despachar de cada bien de una venta: lo vendido menos lo que llevan sus otras guías.
     *
     * @return Collection<int, array{producto_id: int, codigo: string, descripcion: string, unidad: string, pendiente: string}>
     */
    public function pendientes(Comprobante $c): Collection
    {
        $guiado = GuiaItem::query()->join('guias', 'guias.id', '=', 'guia_items.guia_id')
            ->where('guias.comprobante_id', $c->id)->whereNotIn('guias.sunat_estado', [Guia::DESCARTADO, Guia::RECHAZADO])
            ->groupBy('guia_items.producto_id')->selectRaw('guia_items.producto_id, SUM(guia_items.cantidad) as cantidad')->pluck('cantidad', 'producto_id');
        $bienes = Producto::query()->whereIn('id', $c->items->pluck('producto_id')->filter())->where('tipo', 'bien')->pluck('id')->all();

        return $c->items->whereIn('producto_id', $bienes)->groupBy('producto_id')->map(function ($items, $id) use ($guiado) {
            $vendido = $items->reduce(fn (BigDecimal $s, $i) => $s->plus((string) $i->cantidad), BigDecimal::zero());

            return [
                'producto_id' => (int) $id, 'codigo' => (string) $items->first()->codigo, 'descripcion' => $items->first()->descripcion,
                'unidad' => $items->first()->unidad, 'pendiente' => (string) $vendido->minus((string) ($guiado[$id] ?? '0'))->strippedOfTrailingZeros(),
            ];
        })->filter(fn ($i) => BigDecimal::of($i['pendiente'])->isPositive())->values();
    }

    /** @return array<string, mixed> */
    private function porVenta(array $d, Collection $productos): array
    {
        $tercero = Tercero::query()->findOrFail($d['tercero_id']);
        if (in_array($tercero->tipo_doc, [Tercero::SIN_DOCUMENTO, '-'], true)) {
            throw ValidationException::withMessages(['tercero_id' => 'El destinatario debe tener DNI, RUC u otro documento.']);
        }
        $venta = null;
        if (! empty($d['comprobante_id'])) {
            $venta = Comprobante::query()->with('items')->whereIn('tipo_comprobante', [Comprobante::FACTURA, Comprobante::BOLETA])
                ->where('estado', 'emitido')->whereNotIn('sunat_estado', [Comprobante::RECHAZADO, Comprobante::ANULADO])
                ->lockForUpdate()->find($d['comprobante_id'])
                ?? throw ValidationException::withMessages(['comprobante_id' => 'La venta no existe, está anulada o fue rechazada.']);
            if ($venta->tercero_id !== $tercero->id) {
                throw ValidationException::withMessages(['tercero_id' => "El destinatario debe ser el cliente de {$venta->numero}."]);
            }
            $pendientes = $this->pendientes($venta)->keyBy('producto_id');
            foreach ($d['items'] as $n => $i) {
                $falta = $pendientes[$i['producto_id']]['pendiente'] ?? '0';
                if (BigDecimal::of((string) $i['cantidad'])->isGreaterThan($falta)) {
                    throw ValidationException::withMessages(["items.{$n}.cantidad" => "De {$productos[$i['producto_id']]->nombre} quedan {$falta} por despachar en {$venta->numero}."]);
                }
            }
        }

        return [
            'comprobante_id' => $venta?->id, 'tercero_id' => $tercero->id, 'destinatario_tipo_doc' => $tercero->tipo_doc,
            'destinatario_num_doc' => $tercero->num_doc, 'destinatario_nombre' => $tercero->razon_social,
            'llegada_ubigeo' => $d['llegada_ubigeo'], 'llegada_direccion' => $d['llegada_direccion'],
        ];
    }

    /** @return array<string, mixed> como el ejemplo «GRR - Entre establecimientos propios»: el destinatario es la misma empresa */
    private function entreEstablecimientos(Almacen $partida, int $llegadaId): array
    {
        $llegada = Almacen::query()->with('sucursal')->where('activo', true)->findOrFail($llegadaId);
        if ($llegada->sucursal_id === $partida->sucursal_id) {
            throw ValidationException::withMessages(['llegada_almacen_id' => 'Ese almacén está en el mismo establecimiento: el traslado no necesita guía.']);
        }
        $this->exigirDireccion($llegada->sucursal, 'llegada_almacen_id');
        foreach (['almacen_id' => $partida, 'llegada_almacen_id' => $llegada] as $campo => $a) {
            if (blank($a->sucursal->cod_local)) {
                throw ValidationException::withMessages([$campo => "Registre el código de establecimiento SUNAT de {$a->sucursal->nombre} en Configuración > Sucursales y series."]);
            }
        }
        $empresa = $this->context->require();

        return [
            'destinatario_tipo_doc' => Tercero::RUC, 'destinatario_num_doc' => $empresa->ruc, 'destinatario_nombre' => $empresa->razon_social,
            'llegada_almacen_id' => $llegada->id, 'partida_cod_local' => $partida->sucursal->cod_local, 'llegada_cod_local' => $llegada->sucursal->cod_local,
            'llegada_ubigeo' => $llegada->sucursal->ubigeo, 'llegada_direccion' => $llegada->sucursal->direccion,
        ];
    }

    /** @return array<string, mixed> */
    private function transporte(array $d): array
    {
        if ($d['mod_traslado'] === Guia::PUBLICO) {
            $t = $d['transportista'] ?? [];
            if (blank($t['num_doc'] ?? null) || blank($t['razon_social'] ?? null)) {
                throw ValidationException::withMessages(['transportista.num_doc' => 'Indique el RUC y la razón social del transportista.']);
            }
            if ($t['num_doc'] === $this->context->require()->ruc) {
                throw ValidationException::withMessages(['transportista.num_doc' => 'Si traslada con sus propios vehículos, elija transporte privado.']);
            }

            return [
                'transportista' => array_filter(['num_doc' => $t['num_doc'], 'razon_social' => $t['razon_social'], 'nro_mtc' => $t['nro_mtc'] ?? null]),
                'fecha_entrega_transportista' => $d['fecha_entrega_transportista'] ?? $d['fecha_traslado'],
            ];
        }
        if (! empty($d['vehiculo_m1l'])) {
            return ['vehiculo_m1l' => true];
        }
        if (blank($d['vehiculo']['placa'] ?? null)) {
            throw ValidationException::withMessages(['vehiculo.placa' => 'Indique la placa del vehículo.']);
        }
        if (empty($d['conductores'])) {
            throw ValidationException::withMessages(['conductores' => 'Indique al menos un conductor.']);
        }
        $placa = fn (string $p) => strtoupper(preg_replace('/[\s-]/', '', $p));

        return [
            'vehiculo' => ['placa' => $placa($d['vehiculo']['placa']), 'secundarias' => array_values(array_map($placa, $d['vehiculo']['secundarias'] ?? []))],
            'conductores' => array_map(fn ($c) => [
                'tipo_doc' => $c['tipo_doc'], 'num_doc' => $c['num_doc'], 'nombres' => mb_strtoupper($c['nombres']),
                'apellidos' => mb_strtoupper($c['apellidos']), 'licencia' => strtoupper($c['licencia']),
            ], array_values($d['conductores'])),
        ];
    }

    /**
     * @param  list<array{producto_id: int}>  $items
     * @return Collection<int, Producto>
     */
    private function productos(array $items): Collection
    {
        $productos = Producto::query()->whereIn('id', array_column($items, 'producto_id'))->get()->keyBy('id');
        foreach ($items as $n => $i) {
            if ($productos[$i['producto_id']]->tipo !== 'bien') {
                throw ValidationException::withMessages(["items.{$n}.producto_id" => "{$productos[$i['producto_id']]->nombre} es un servicio: no se traslada."]);
            }
        }

        return $productos;
    }

    private function exigirDireccion(Sucursal $s, string $campo): void
    {
        if (blank($s->direccion) || ! preg_match('/^\d{6}$/', (string) $s->ubigeo)) {
            throw ValidationException::withMessages([$campo => "Registre la dirección y el ubigeo de {$s->nombre} en Configuración > Sucursales y series."]);
        }
    }
}
