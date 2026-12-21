<?php

namespace App\Modules\Empresas\Actions;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\User;
use App\Modules\Organizacion\Actions\CrearOrganizacionInicial;
use App\Modules\Seguridad\Actions\CrearRolesBase;
use Illuminate\Support\Facades\DB;

/**
 * Alta de empresa en una cuenta: crea registro de integración vacío, roles base
 * y da acceso de Administrador al usuario indicado.
 */
final class CrearEmpresa
{
    public function __construct(
        private readonly CrearRolesBase $crearRolesBase,
        private readonly CrearOrganizacionInicial $organizacionInicial,
        private readonly EmpresaContext $context,
    ) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public function ejecutar(Cuenta $cuenta, array $datos, User $administrador): Empresa
    {
        return DB::transaction(function () use ($cuenta, $datos, $administrador): Empresa {
            $empresa = new Empresa($datos);
            $empresa->cuenta_id = $cuenta->id;
            $empresa->save();

            $this->crearRolesBase->ejecutar($empresa);

            $this->context->run($empresa, function (Empresa $empresa) use ($administrador): void {
                EmpresaIntegracion::create(['estado' => EmpresaIntegracion::ESTADO_SIN_CONFIGURAR]);
                $this->organizacionInicial->ejecutar($empresa);

                $empresa->usuarios()->attach($administrador->id, ['estado' => User::ESTADO_ACTIVO]);
                $administrador->unsetRelation('roles');
                $administrador->assignRole(config('permisos.rol_administrador'));
            });

            return $empresa;
        });
    }
}
