<?php

namespace App\Modules\Organizacion\Actions;

use App\Models\Almacen;
use App\Models\Caja;
use App\Models\Empresa;
use App\Models\Sucursal;

/** Sucursal principal (0000), almacén y caja de una empresa. Requiere contexto de empresa. Idempotente. */
final class CrearOrganizacionInicial
{
    public function ejecutar(Empresa $empresa): void
    {
        if (Sucursal::query()->exists()) {
            return;
        }
        $sucursal = Sucursal::create([
            'nombre' => 'Sucursal principal',
            'cod_local' => Sucursal::COD_PRINCIPAL,
            'direccion' => $empresa->direccion ?? '-',
            'ubigeo' => $empresa->ubigeo ?? '150101',
        ]);
        Almacen::create(['sucursal_id' => $sucursal->id, 'nombre' => 'Almacén principal', 'es_principal' => true]);
        Caja::create(['sucursal_id' => $sucursal->id, 'nombre' => 'Caja 1']);
    }
}
