<?php

namespace App\Modules\Auth\Support;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Empresa;
use App\Models\User;
use App\Modules\Saas\Support\ModulosPlan;
use App\Modules\Seguridad\Support\CatalogoPermisos;

/**
 * Datos de sesión para el frontend: usuario, cuenta, empresas, empresa activa y permisos.
 */
final class SesionPayload
{
    public function __construct(
        private readonly EmpresaContext $context,
        private readonly CatalogoPermisos $catalogo,
        private readonly ModulosPlan $modulos,
    ) {}

    /** @return array<string, mixed> */
    public function para(User $user): array
    {
        $empresas = $user->es_superadmin ? collect() : $user->empresasAccesibles()->get();
        $activa = $empresas->firstWhere('id', $user->ultima_empresa_id) ?? $empresas->first();

        // Persiste la empresa por defecto para que ResolveEmpresa la use si falta la cabecera.
        if ($activa && $user->ultima_empresa_id !== $activa->id) {
            $user->forceFill(['ultima_empresa_id' => $activa->id])->saveQuietly();
        }

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'es_superadmin' => $user->es_superadmin,
                'es_propietario' => $user->cuenta !== null && $user->cuenta->owner_user_id === $user->id,
                'correo_verificado' => $user->hasVerifiedEmail(),
                'dos_pasos' => $user->tieneDosPasos(),
            ],
            // Soporte dentro de la cuenta: el nombre real de quien está operando.
            'impersonador' => ($id = Impersonacion::impersonadorId()) ? User::query()->whereKey($id)->value('name') : null,
            'cuenta' => $user->cuenta ? [
                ...$user->cuenta->only(['id', 'uuid', 'nombre']),
                'estado' => $user->cuenta->estadoEfectivo(),
                'vence' => $user->cuenta->suscripcion?->fin->toDateString(),
            ] : null,
            'empresas' => $empresas->map(fn (Empresa $e) => $e->only(['id', 'ruc', 'razon_social', 'nombre_comercial']))->values(),
            'empresa_activa' => $activa ? $this->empresaActiva($user, $activa) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function empresaActiva(User $user, Empresa $empresa): array
    {
        return $this->context->run($empresa, function (Empresa $empresa) use ($user): array {
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $roles = $user->getRoleNames()->values();
            $esAdmin = $roles->contains(fn (string $r) => $this->catalogo->esAdministrador($r));

            return [
                'id' => $empresa->id,
                'ruc' => $empresa->ruc,
                'razon_social' => $empresa->razon_social,
                'nombre_comercial' => $empresa->nombre_comercial,
                'entorno' => $empresa->entorno,
                // Cambia con cada icono subido (el nombre del archivo es único): sirve para recargarlo.
                'icono_version' => $empresa->icono_path ? pathinfo($empresa->icono_path, PATHINFO_FILENAME) : null,
                'integracion_estado' => $empresa->integracion()->value('estado'),
                'roles' => $roles,
                // Sin los módulos que su plan no incluye.
                'permisos' => collect($esAdmin ? $this->catalogo->nombres() : $user->getAllPermissions()->pluck('name'))
                    ->filter(fn (string $p) => $this->modulos->permite($p, $empresa->cuenta_id))->values(),
                'modulos_fuera_del_plan' => $this->modulos->excluidos($empresa->cuenta_id),
            ];
        });
    }
}
