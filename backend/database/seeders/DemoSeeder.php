<?php

namespace Database\Seeders;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\PlanSaas;
use App\Models\User;
use App\Modules\Empresas\Actions\CrearEmpresa;
use App\Modules\Saas\Actions\AsignarSuscripcion;
use Illuminate\Database\Seeder;

/**
 * Datos de desarrollo. Contraseña de todos los usuarios: Password123
 */
class DemoSeeder extends Seeder
{
    public const CUENTA = 'demo@sistema.test';

    /** Empresa que recibe los datos de demostración. */
    public const RUC = '20161515648';

    public function run(CrearEmpresa $crearEmpresa, EmpresaContext $context, AsignarSuscripcion $asignar): void
    {
        User::updateOrCreate(['email' => 'superadmin@sistema.test'], [
            'name' => 'Superadmin Plataforma',
            'password' => 'Password123',
            'estado' => User::ESTADO_ACTIVO,
        ])->forceFill(['es_superadmin' => true])->save();

        if (Cuenta::where('email', self::CUENTA)->exists()) {
            return;
        }

        $cuenta = Cuenta::create(['nombre' => 'Cuenta Demo', 'email' => self::CUENTA, 'estado' => 'activa']);

        $owner = new User(['name' => 'Administrador Demo', 'email' => 'admin@demo.test', 'password' => 'Password123', 'estado' => User::ESTADO_ACTIVO]);
        $owner->cuenta_id = $cuenta->id;
        $owner->save();
        $cuenta->update(['owner_user_id' => $owner->id]);
        $asignar->pagada($cuenta, PlanSaas::where('slug', 'empresarial')->firstOrFail(), 'anual', today(), today()->addYear(), '0', 'Demo', $owner->id);

        $empresa = $crearEmpresa->ejecutar($cuenta, [
            'ruc' => self::RUC, 'razon_social' => 'EMPRESA EJEMPLOS SAC', 'nombre_comercial' => 'EJEMPLOS',
            'direccion' => 'AV. PRINCIPAL 123', 'ubigeo' => '150101', 'departamento' => 'LIMA',
            'provincia' => 'LIMA', 'distrito' => 'LIMA', 'entorno' => 'beta',
        ], $owner);

        $crearEmpresa->ejecutar($cuenta, [
            'ruc' => '20100000001', 'razon_social' => 'SEGUNDA EMPRESA DEMO SAC', 'direccion' => 'AV. LIMA 456',
            'ubigeo' => '150101', 'entorno' => 'beta',
        ], $owner);

        $vendedor = new User(['name' => 'Vendedor Demo', 'email' => 'vendedor@demo.test', 'password' => 'Password123', 'estado' => User::ESTADO_ACTIVO]);
        $vendedor->cuenta_id = $cuenta->id;
        $vendedor->save();

        $context->run($empresa, function (Empresa $empresa) use ($vendedor): void {
            $empresa->usuarios()->attach($vendedor->id, ['estado' => User::ESTADO_ACTIVO]);
            $vendedor->assignRole('Vendedor');
        });
    }
}
