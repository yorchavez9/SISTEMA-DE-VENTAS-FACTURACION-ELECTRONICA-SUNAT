<?php

namespace App\Modules\Cuentas\Support;

use App\Models\EmpresaIntegracion;
use App\Models\Serie;
use App\Modules\Organizacion\Enums\TipoSerie;
use Illuminate\Validation\ValidationException;

/** Serie activa y sincronizada para el comprobante de retención (R) o percepción (P), de preferencia de la sucursal. */
final class SerieTributaria
{
    public static function exigir(TipoSerie $tipo, ?int $sucursalId, string $campo): Serie
    {
        [$que, $ejemplo] = $tipo === TipoSerie::Retencion ? ['Este pago lleva retención', 'R001'] : ['Este cobro lleva percepción', 'P001'];
        if (! EmpresaIntegracion::query()->first()?->estaVerificada()) {
            throw ValidationException::withMessages([$campo => "{$que}: conecte la API de facturación en Configuración > Facturación electrónica."]);
        }
        $serie = Serie::query()->where('tipo_comprobante', $tipo->value)->where('activo', true)->whereNotNull('api_serie_id')
            ->orderByRaw('case when sucursal_id = ? then 0 else 1 end', [$sucursalId ?? 0])->orderBy('id')->first();
        if ($serie === null) {
            throw ValidationException::withMessages([$campo => "{$que}: cree y sincronice una serie de comprobante de ".($tipo === TipoSerie::Retencion ? 'retención' : 'percepción')." ({$ejemplo}) en Sucursales y series."]);
        }

        return $serie;
    }
}
