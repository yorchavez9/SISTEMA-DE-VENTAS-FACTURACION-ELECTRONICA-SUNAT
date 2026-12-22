<?php

namespace App\Modules\Saas\Support;

use App\Models\SuscripcionSaas;
use Illuminate\Support\Str;

/**
 * Módulos que el plan de la cuenta no incluye: sus permisos se niegan a todos, también al Administrador.
 * Se calcula una vez por petición: el cambio de plan se nota en la siguiente.
 */
final class ModulosPlan
{
    /** @var array<int, list<string>> */
    private array $excluidos = [];

    private ?int $peticion = null;

    /** @return list<array{modulo: string, label: string}> */
    public static function opcionales(): array
    {
        return array_map(fn (string $m) => ['modulo' => $m, 'label' => config("permisos.modulos.{$m}.label")], config('permisos.modulos_opcionales'));
    }

    /** @return list<string> */
    public function excluidos(int $cuentaId): array
    {
        $peticion = spl_object_id(request());
        if ($this->peticion !== $peticion) {
            [$this->peticion, $this->excluidos] = [$peticion, []];
        }

        return $this->excluidos[$cuentaId] ??= $this->calcular($cuentaId);
    }

    public function permite(string $permiso, int $cuentaId): bool
    {
        return ! in_array(Str::before($permiso, '.'), $this->excluidos($cuentaId), true);
    }

    /** @return list<string> */
    private function calcular(int $cuentaId): array
    {
        $incluidos = SuscripcionSaas::query()->where('cuenta_id', $cuentaId)->where('estado', SuscripcionSaas::VIGENTE)
            ->with('plan:id,modulos')->first()?->plan?->modulos;

        return $incluidos === null ? [] : array_values(array_diff(config('permisos.modulos_opcionales'), $incluidos));
    }
}
