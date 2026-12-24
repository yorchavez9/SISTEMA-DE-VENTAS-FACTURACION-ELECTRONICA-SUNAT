<?php

namespace App\Modules\Saas\Actions;

use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\User;
use App\Modules\Saas\Support\LimitesPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Estado y eliminación de las empresas de una cuenta. Eliminar solo se permite sin documentos ni movimientos:
 * lo emitido y lo registrado se conserva desactivando la empresa. La empresa en la API de facturación no se toca.
 */
final class GestionarEmpresa
{
    public function __construct(private readonly LimitesPlan $limites) {}

    /** Tablas con documentos o movimientos: si alguna tiene filas, la empresa no se elimina. */
    private const MOVIMIENTOS = [
        'comprobantes' => 'comprobantes', 'compras' => 'compras', 'cotizaciones' => 'cotizaciones', 'retenciones' => 'retenciones',
        'resumenes_diarios' => 'resúmenes diarios', 'bajas' => 'bajas', 'movimientos_inventario' => 'movimientos de inventario',
        'operaciones_inventario' => 'operaciones de inventario', 'caja_turnos' => 'turnos de caja',
    ];

    /** Datos de la empresa, en orden: primero lo que depende de otras tablas. */
    private const DATOS = [
        'stocks', 'producto_precios', 'productos', 'listas_precio', 'categorias', 'marcas', 'terceros', 'cajas', 'series', 'almacenes', 'sucursales',
        'model_has_permissions', 'model_has_roles', 'roles', 'empresa_user', 'empresa_integraciones', 'integracion_logs', 'idempotency_keys',
    ];

    /** @return list<string> lo que impide eliminarla */
    public function impedimentos(Empresa $empresa): array
    {
        return array_values(array_filter(self::MOVIMIENTOS, fn (string $tabla) => DB::table($tabla)->where('empresa_id', $empresa->id)->exists(), ARRAY_FILTER_USE_KEY));
    }

    public function cambiarEstado(Cuenta $cuenta, Empresa $empresa, bool $activa, User $user): Empresa
    {
        return DB::transaction(function () use ($cuenta, $empresa, $activa, $user): Empresa {
            Cuenta::query()->whereKey($cuenta->id)->lockForUpdate()->first();
            if (! $activa) {
                $this->exigirOtraActiva($cuenta, $empresa);
            } elseif ($empresa->estado !== Empresa::ESTADO_ACTIVA) {
                // Con la cuenta bloqueada: dos activaciones a la vez no superan el límite del plan.
                $this->limites->exigirEmpresaActiva($cuenta);
            }
            $empresa->update(['estado' => $activa ? Empresa::ESTADO_ACTIVA : Empresa::ESTADO_INACTIVA]);
            activity('cuenta')->performedOn($empresa)->causedBy($user)->log(($activa ? 'Activación' : 'Desactivación')." de la empresa {$empresa->ruc}");

            return $empresa;
        });
    }

    public function eliminar(Cuenta $cuenta, Empresa $empresa, User $user): void
    {
        $carpeta = DB::transaction(function () use ($cuenta, $empresa, $user): string {
            Cuenta::query()->whereKey($cuenta->id)->lockForUpdate()->first();
            Empresa::query()->whereKey($empresa->id)->lockForUpdate()->first();
            $this->exigirOtraActiva($cuenta, $empresa);
            if ($impedimentos = $this->impedimentos($empresa)) {
                abort(422, 'La empresa tiene '.implode(', ', $impedimentos).'. Desactívela en lugar de eliminarla.');
            }

            $productos = DB::table('productos')->where('empresa_id', $empresa->id)->select('id');
            foreach (self::DATOS as $tabla) {
                match ($tabla) {
                    'producto_precios' => DB::table($tabla)->whereIn('producto_id', $productos)->delete(),
                    'model_has_permissions', 'model_has_roles' => DB::table($tabla)->where(config('permission.column_names.team_foreign_key'), $empresa->id)->delete(),
                    default => DB::table($tabla)->where('empresa_id', $empresa->id)->delete(),
                };
            }
            User::query()->where('ultima_empresa_id', $empresa->id)->update(['ultima_empresa_id' => null]);
            DB::table('activity_log')->where('empresa_id', $empresa->id)->update(['empresa_id' => null]);
            activity('cuenta')->causedBy($user)->withProperties($empresa->only(['ruc', 'razon_social']))->log("Eliminación de la empresa {$empresa->ruc}");
            $empresa->delete();

            return "empresas/{$empresa->uuid}";
        });
        // Solo la carpeta de esta empresa: sin uuid válido la ruta sería la de todas.
        if (Str::isUuid(basename($carpeta))) {
            Storage::deleteDirectory($carpeta); // logo, icono e imágenes de productos
        }
    }

    private function exigirOtraActiva(Cuenta $cuenta, Empresa $empresa): void
    {
        $otras = $cuenta->empresas()->whereKeyNot($empresa->id)->where('estado', Empresa::ESTADO_ACTIVA)->exists();
        abort_unless($otras, 422, 'La cuenta necesita al menos otra empresa activa.');
    }
}
