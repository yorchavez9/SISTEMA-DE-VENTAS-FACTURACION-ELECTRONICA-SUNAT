<?php

namespace Tests;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\User;
use App\Modules\Empresas\Actions\CrearEmpresa;
use App\Modules\Seguridad\Support\CatalogoPermisos;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUpPermisos(): void
    {
        app(CatalogoPermisos::class)->sincronizar();
    }

    /**
     * Crea cuenta + propietario (Administrador) + empresa.
     *
     * @return array{cuenta: Cuenta, owner: User, empresa: Empresa}
     */
    protected function crearEscenario(string $ruc = '20100000001'): array
    {
        $this->setUpPermisos();

        $cuenta = Cuenta::factory()->create();
        $owner = User::factory()->create(['email' => 'owner'.$ruc.'@test.pe']);
        $owner->forceFill(['cuenta_id' => $cuenta->id])->save();
        $cuenta->update(['owner_user_id' => $owner->id]);

        $empresa = app(CrearEmpresa::class)->ejecutar(
            $cuenta, Empresa::factory()->make(['ruc' => $ruc])->toArray(), $owner,
        );

        return ['cuenta' => $cuenta, 'owner' => $owner->fresh(), 'empresa' => $empresa];
    }

    protected function crearUsuarioConRol(Empresa $empresa, string $rol, string $email = 'user@test.pe'): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->forceFill(['cuenta_id' => $empresa->cuenta_id])->save();

        app(EmpresaContext::class)->run($empresa, function (Empresa $empresa) use ($user, $rol): void {
            $empresa->usuarios()->attach($user->id, ['estado' => User::ESTADO_ACTIVO]);
            $user->assignRole($rol);
        });

        return $user->fresh();
    }

    /** @return array<string, string> */
    protected function headersEmpresa(Empresa $empresa): array
    {
        return ['X-Empresa-Id' => (string) $empresa->id, 'Accept' => 'application/json'];
    }
}
