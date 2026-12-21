<?php

namespace App\Modules\Saas\Actions;

use App\Models\Cuenta;
use App\Models\PlanSaas;
use App\Models\SuscripcionSaas;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Reemplaza la suscripción vigente de la cuenta y conserva el historial. */
final class AsignarSuscripcion
{
    public const DIAS_PRUEBA = 14;

    public function prueba(Cuenta $cuenta, PlanSaas $plan): SuscripcionSaas
    {
        $fin = today()->addDays(self::DIAS_PRUEBA);

        return $this->guardar($cuenta, ['estado' => Cuenta::TRIAL, 'trial_hasta' => $fin->copy()->endOfDay()], [
            'plan_id' => $plan->id, 'ciclo' => 'prueba', 'inicio' => today(), 'fin' => $fin, 'monto' => 0,
        ]);
    }

    public function pagada(Cuenta $cuenta, PlanSaas $plan, string $ciclo, CarbonInterface $inicio, CarbonInterface $fin, string $monto, ?string $referencia, int $creadaPor): SuscripcionSaas
    {
        return $this->guardar($cuenta, ['estado' => Cuenta::ACTIVA, 'trial_hasta' => null], [
            'plan_id' => $plan->id, 'ciclo' => $ciclo, 'inicio' => $inicio, 'fin' => $fin, 'monto' => $monto,
            'referencia' => $referencia, 'created_by' => $creadaPor,
        ]);
    }

    /**
     * @param  array<string, mixed>  $estadoCuenta
     * @param  array<string, mixed>  $datos
     */
    private function guardar(Cuenta $cuenta, array $estadoCuenta, array $datos): SuscripcionSaas
    {
        return DB::transaction(function () use ($cuenta, $estadoCuenta, $datos): SuscripcionSaas {
            Cuenta::query()->whereKey($cuenta->id)->lockForUpdate()->first();
            $cuenta->suscripciones()->where('estado', SuscripcionSaas::VIGENTE)->update(['estado' => SuscripcionSaas::REEMPLAZADA]);
            $suscripcion = $cuenta->suscripciones()->create([...$datos, 'estado' => SuscripcionSaas::VIGENTE]);
            $cuenta->update($estadoCuenta);
            $cuenta->unsetRelation('suscripcion');

            return $suscripcion;
        });
    }
}
