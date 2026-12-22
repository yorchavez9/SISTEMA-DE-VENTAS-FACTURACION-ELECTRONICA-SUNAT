<?php

namespace App\Modules\Saas\Support;

use App\Models\Comprobante;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Límites del plan SaaS. Los métodos exigir* deben llamarse dentro de una transacción: bloquean la
 * cuenta para que dos altas simultáneas no superen el límite.
 * Una cuenta sin suscripción registrada (cuentas internas) no tiene límites; el registro público siempre crea una.
 */
final class LimitesPlan
{
    public function exigirEmpresa(Cuenta $cuenta): void
    {
        $this->exigir($cuenta, 'max_empresas', fn () => $cuenta->empresas()->count(), 'empresas');
    }

    /** Las inactivas no cuentan para el límite: reactivar una exige cupo, como crearla. */
    public function exigirEmpresaActiva(Cuenta $cuenta): void
    {
        $this->exigir($cuenta, 'max_empresas', fn () => $cuenta->empresas()->where('estado', Empresa::ESTADO_ACTIVA)->count(), 'empresas activas');
    }

    /** Un usuario que ya cuenta (tiene acceso activo a otra empresa) no consume otro cupo. */
    public function exigirUsuario(Cuenta $cuenta, ?User $user = null): void
    {
        $this->exigir($cuenta, 'max_usuarios', function () use ($cuenta, $user): int {
            $yaCuenta = $user && $this->usuariosActivos($cuenta)->whereKey($user->id)->exists();

            return $yaCuenta ? -1 : $this->usuariosActivos($cuenta)->count();
        }, 'usuarios');
    }

    /** Requiere contexto de empresa: el límite es por empresa. */
    public function exigirSucursal(Empresa $empresa): void
    {
        $this->exigir($empresa->cuenta, 'max_sucursales', fn () => Sucursal::query()->count(), 'sucursales por empresa');
    }

    /** Sucursales que aún admite el plan en la empresa actual; null = sin límite. */
    public function restantesSucursales(Empresa $empresa): ?int
    {
        $maximo = $empresa->cuenta->suscripcion()->first()?->plan?->max_sucursales;

        return $maximo === null ? null : max(0, $maximo - Sucursal::query()->count());
    }

    /** Comprobantes emitidos en el mes por todas las empresas de la cuenta. */
    public function exigirComprobante(Empresa $empresa): void
    {
        $this->exigir($empresa->cuenta, 'max_comprobantes_mes', fn () => $this->comprobantesDelMes($empresa->cuenta), 'comprobantes por mes');
    }

    /** Comprobantes electrónicos emitidos este mes por todas las empresas de la cuenta (lo que cuenta el plan). */
    public function comprobantesDelMes(Cuenta $cuenta): int
    {
        return Comprobante::query()->withoutGlobalScopes()
            ->whereIn('empresa_id', $cuenta->empresas()->select('id'))
            ->where('tipo_comprobante', '!=', Comprobante::NOTA_VENTA)
            ->whereDate('fecha_emision', '>=', now()->startOfMonth())->count();
    }

    /** @return array{empresas: int, usuarios: int} */
    public function uso(Cuenta $cuenta): array
    {
        return ['empresas' => $cuenta->empresas()->count(), 'usuarios' => $this->usuariosActivos($cuenta)->count()];
    }

    /** @return Builder<User> */
    private function usuariosActivos(Cuenta $cuenta): Builder
    {
        return User::query()->where('cuenta_id', $cuenta->id)->where('estado', User::ESTADO_ACTIVO)
            ->whereHas('empresas', fn (Builder $q) => $q->where('empresa_user.estado', User::ESTADO_ACTIVO));
    }

    /** @param callable(): int $usoActual */
    private function exigir(Cuenta $cuenta, string $columna, callable $usoActual, string $recurso): void
    {
        Cuenta::query()->whereKey($cuenta->id)->lockForUpdate()->first();
        $maximo = $cuenta->suscripcion()->first()?->plan?->{$columna};

        if ($maximo !== null && $usoActual() >= $maximo) {
            abort(response()->json([
                'message' => "Su plan permite un máximo de {$maximo} {$recurso}.", 'code' => 'limite_plan',
            ], 422));
        }
    }
}
