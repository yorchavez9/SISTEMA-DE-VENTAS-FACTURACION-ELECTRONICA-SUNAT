<?php

namespace Tests\Feature\Saas;

use App\Core\Rules\RucValido;
use App\Models\Cuenta;
use App\Models\Empresa;
use App\Models\PlanSaas;
use App\Models\TasaTributaria;
use App\Models\User;
use App\Modules\Empresas\Actions\CrearEmpresa;
use App\Modules\Saas\Actions\AsignarSuscripcion;
use Database\Seeders\PlataformaSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SaasTest extends TestCase
{
    use RefreshDatabase;

    private const RUC = '20131312955';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPermisos();
        $this->seed(PlataformaSeeder::class);
        Notification::fake();
        $this->withHeader('Referer', 'http://localhost:5173');
    }

    private function plan(string $slug = 'emprendedor'): PlanSaas
    {
        return PlanSaas::where('slug', $slug)->firstOrFail();
    }

    private function registrar(array $extra = [])
    {
        return $this->postJson('/api/saas/registro', [
            'name' => 'Ana', 'email' => 'ana@negocio.pe', 'password' => 'Clave1234', 'ruc' => self::RUC,
            'razon_social' => 'NEGOCIO SAC', 'plan_id' => $this->plan()->id, ...$extra,
        ]);
    }

    private function superadmin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['es_superadmin' => true, 'two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_confirmed_at' => now()])->save();

        return $u;
    }

    public function test_ruc_modulo_11(): void
    {
        $this->assertTrue(RucValido::esValido('20131312955')); // SUNAT
        $this->assertTrue(RucValido::esValido('20100070970'));
        $this->assertFalse(RucValido::esValido('20131312954'));
        $this->assertFalse(RucValido::esValido('99131312955'));
    }

    public function test_registro_crea_cuenta_en_prueba_con_empresa_y_sesion(): void
    {
        $this->registrar()->assertCreated()
            ->assertJsonPath('data.cuenta.estado', 'trial')
            ->assertJsonPath('data.cuenta.vence', today()->addDays(14)->toDateString())
            ->assertJsonPath('data.user.es_propietario', true)
            ->assertJsonPath('data.empresa_activa.ruc', self::RUC);

        $user = User::where('email', 'ana@negocio.pe')->sole();
        $this->assertAuthenticatedAs($user);
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_registro_valida_ruc_y_duplicados(): void
    {
        $this->registrar(['ruc' => '20131312954'])->assertJsonValidationErrors('ruc');
        $this->assertSame(0, Cuenta::count());
        $this->registrar()->assertCreated();
        $this->registrar(['email' => 'otro@negocio.pe'])->assertJsonValidationErrors('ruc');
        $this->registrar(['ruc' => '20100070970'])->assertJsonValidationErrors('email');
    }

    public function test_cuenta_vencida_es_solo_lectura(): void
    {
        $this->registrar()->assertCreated();
        $empresa = Empresa::sole();
        $h = $this->headersEmpresa($empresa);
        $caja = ['sucursal_id' => 1, 'nombre' => 'Caja 2', 'activo' => true];

        $this->travel(14)->days();
        $this->postJson('/api/cajas', $caja, $h)->assertCreated(); // el último día es inclusive

        $this->travel(1)->days();
        $this->getJson('/api/cajas', $h)->assertOk();
        $this->postJson('/api/cajas', [...$caja, 'nombre' => 'Caja 3'], $h)->assertForbidden()->assertJsonPath('code', 'cuenta_vencida');
        $this->postJson('/api/cuenta/empresas', ['ruc' => '20100070970', 'razon_social' => 'X'])->assertForbidden();

        $this->actingAs($this->superadmin())->postJson("/api/admin/cuentas/{$empresa->cuenta_id}/suscripcion", [
            'plan_id' => $this->plan('negocio')->id, 'ciclo' => 'mensual', 'inicio' => today()->toDateString(), 'monto' => '89.00', 'referencia' => 'OP-1',
        ])->assertCreated();

        $this->actingAs(User::where('email', 'ana@negocio.pe')->sole())->postJson('/api/cajas', [...$caja, 'nombre' => 'Caja 3'], $h)->assertCreated();
        $this->assertSame(['reemplazada', 'vigente'], Cuenta::sole()->suscripciones()->orderBy('id')->pluck('estado')->all());
    }

    public function test_limites_del_plan(): void
    {
        $this->registrar()->assertCreated();
        $h = $this->headersEmpresa(Empresa::sole());

        $this->postJson('/api/cuenta/empresas', ['ruc' => '20100070970', 'razon_social' => 'OTRA'])->assertUnprocessable()->assertJsonPath('code', 'limite_plan');
        $this->postJson('/api/sucursales', ['nombre' => 'N', 'cod_local' => '0001', 'direccion' => 'A', 'ubigeo' => '150101', 'activo' => true], $h)
            ->assertUnprocessable()->assertJsonPath('code', 'limite_plan');

        $rol = \DB::table('roles')->where('name', 'Vendedor')->value('id');
        $alta = fn (int $n) => $this->postJson('/api/usuarios', [
            'name' => "U{$n}", 'email' => "u{$n}@negocio.pe", 'password' => 'Clave1234', 'rol_id' => $rol, 'estado' => 'activo',
        ], $h);
        $alta(1)->assertCreated();
        $alta(2)->assertCreated();
        $alta(3)->assertUnprocessable()->assertJsonPath('code', 'limite_plan');
        $this->getJson('/api/cuenta')->assertOk()->assertJsonPath('data.uso.usuarios', 3);
    }

    public function test_acceso_de_usuario_existente_a_otra_empresa_y_proteccion_de_identidad(): void
    {
        ['cuenta' => $cuenta, 'owner' => $owner, 'empresa' => $a] = $this->crearEscenario();
        $b = app(CrearEmpresa::class)->ejecutar($cuenta, Empresa::factory()->make()->toArray(), $owner);
        $ana = $this->crearUsuarioConRol($a, 'Vendedor', 'ana@test.pe');
        $adminB = $this->crearUsuarioConRol($b, 'Administrador', 'adminb@test.pe');
        $rolB = \DB::table('roles')->where(['name' => 'Cajero', 'empresa_id' => $b->id])->value('id');
        $rolA = \DB::table('roles')->where(['name' => 'Cajero', 'empresa_id' => $a->id])->value('id');
        $h = $this->headersEmpresa($b);

        $this->actingAs($adminB)->getJson('/api/usuarios/disponibles', $h)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ana->id);
        $this->postJson('/api/usuarios/acceso', ['usuario_id' => $ana->id, 'rol_id' => $rolA], $h)->assertNotFound();
        $this->postJson('/api/usuarios/acceso', ['usuario_id' => $ana->id, 'rol_id' => $rolB], $h)->assertCreated()->assertJsonPath('data.rol.name', 'Cajero');

        // El administrador de B no puede apropiarse de la cuenta de Ana (también usa A) ni de la del propietario.
        $datos = ['name' => $ana->name, 'email' => $ana->email, 'rol_id' => $rolB, 'estado' => 'activo'];
        $this->putJson("/api/usuarios/{$ana->id}", [...$datos, 'password' => 'Robada123'], $h)->assertJsonValidationErrors('email');
        $this->putJson("/api/usuarios/{$ana->id}", [...$datos, 'email' => 'mio@test.pe'], $h)->assertJsonValidationErrors('email');
        $this->putJson("/api/usuarios/{$ana->id}", $datos, $h)->assertOk();
        $rolAdmin = \DB::table('roles')->where(['name' => 'Administrador', 'empresa_id' => $b->id])->value('id');
        $this->putJson("/api/usuarios/{$owner->id}", ['name' => $owner->name, 'email' => $owner->email, 'password' => 'Robada123', 'rol_id' => $rolAdmin, 'estado' => 'activo'], $h)
            ->assertJsonValidationErrors('email');
    }

    public function test_solo_superadmin_entra_a_plataforma_y_solo_propietario_a_cuenta(): void
    {
        ['owner' => $owner, 'empresa' => $empresa] = $this->crearEscenario();
        $this->actingAs($owner);
        foreach (['metricas', 'cuentas', 'planes', 'tasas'] as $ruta) {
            $this->getJson("/api/admin/{$ruta}")->assertForbidden();
        }
        $this->actingAs($this->crearUsuarioConRol($empresa, 'Administrador'))->getJson('/api/cuenta')->assertForbidden();
    }

    public function test_plataforma_gestiona_planes_tasas_y_suspension(): void
    {
        ['cuenta' => $cuenta, 'owner' => $owner] = $this->crearEscenario();
        app(AsignarSuscripcion::class)->prueba($cuenta, $this->plan());
        $this->actingAs($this->superadmin());

        $this->getJson('/api/admin/metricas')->assertOk()->assertJsonPath('data.en_prueba', 1);
        $this->getJson('/api/admin/cuentas')->assertOk()->assertJsonPath('data.0.suscripcion.plan', 'Emprendedor');
        $this->postJson('/api/admin/planes', [
            'nombre' => 'Pro', 'precio_mensual' => '10.50', 'precio_anual' => '100', 'max_empresas' => 2, 'max_usuarios' => null,
            'max_sucursales' => null, 'max_comprobantes_mes' => null, 'activo' => true,
        ])->assertCreated();

        $tasa = TasaTributaria::where(['tipo' => 'detraccion', 'codigo' => '037'])->sole();
        $this->putJson("/api/admin/tasas/{$tasa->id}", ['descripcion' => 'X', 'porcentaje' => 10, 'umbral' => 700, 'activo' => true, 'codigo' => '999'])->assertOk();
        $this->seed(PlataformaSeeder::class);
        $this->assertSame('10.0000', $tasa->fresh()->porcentaje);
        $this->assertSame('037', $tasa->fresh()->codigo);

        $this->patchJson("/api/admin/cuentas/{$cuenta->id}/suspension", ['suspendida' => true])->assertOk();
        $this->assertFalse($owner->fresh()->puedeIngresar());
        $this->patchJson("/api/admin/cuentas/{$cuenta->id}/suspension", ['suspendida' => false])->assertOk();
        $this->assertSame('trial', $cuenta->fresh()->estado);
    }

    public function test_plan_sin_un_modulo_lo_niega_tambien_al_administrador(): void
    {
        $this->registrar()->assertCreated();
        $h = $this->headersEmpresa(Empresa::sole());
        $this->getJson('/api/cotizaciones', $h)->assertOk();

        $plan = $this->plan();
        $this->actingAs($this->superadmin())->getJson('/api/admin/modulos')->assertOk()->assertJsonFragment(['modulo' => 'cotizaciones']);
        $datos = [...$plan->only(['nombre', 'descripcion', 'max_empresas', 'max_usuarios', 'max_sucursales', 'max_comprobantes_mes', 'activo']),
            'precio_mensual' => '10', 'precio_anual' => '100'];
        $this->putJson("/api/admin/planes/{$plan->id}", [...$datos, 'modulos' => ['caja']])->assertJsonValidationErrors('modulos.0');
        $this->putJson("/api/admin/planes/{$plan->id}", [...$datos, 'modulos' => ['pos', 'compras']])->assertOk()->assertJsonPath('data.modulos', ['pos', 'compras']);

        $this->actingAs(User::where('email', 'ana@negocio.pe')->sole());
        $this->getJson('/api/cotizaciones', $h)->assertForbidden();
        $this->postJson('/api/ventas/notas-venta', [], $h)->assertForbidden();
        $permisos = $this->getJson('/api/auth/me', $h)->assertOk()->json('data.empresa_activa.permisos');
        $this->assertContains('pos.usar', $permisos);
        $this->assertContains('ventas.crear', $permisos, 'lo que va en todos los planes sigue');
        $this->assertNotContains('cotizaciones.ver', $permisos);
        $this->assertNotContains('sire.ver', $permisos);

        $this->actingAs($this->superadmin())->putJson("/api/admin/planes/{$plan->id}", [...$datos, 'modulos' => null])->assertOk();
        $this->actingAs(User::where('email', 'ana@negocio.pe')->sole())->getJson('/api/cotizaciones', $h)->assertOk();
    }

    public function test_ficha_edicion_vigencia_y_pagos_del_cliente(): void
    {
        $this->registrar()->assertCreated();
        $cuenta = Cuenta::sole();
        $this->flushSession(); // la sesión del registro es de la clienta
        $this->actingAs($this->superadmin());
        $ficha = fn () => $this->getJson("/api/admin/cuentas/{$cuenta->id}")->assertOk();
        $ficha()->assertJsonPath('data.empresas.0.ruc', self::RUC)->assertJsonPath('data.usuarios.0.es_propietario', true)
            ->assertJsonPath('data.uso.1.usado', 1)->assertJsonPath('data.suscripcion.ciclo', 'prueba')->assertJsonPath('data.saldo', '0.00');

        $this->putJson("/api/admin/cuentas/{$cuenta->id}", ['nombre' => 'Negocio Renombrado', 'email' => 'pagos@negocio.pe', 'telefono' => '999888777'])->assertOk();
        $ficha()->assertJsonPath('data.nombre', 'Negocio Renombrado')->assertJsonPath('data.telefono', '999888777');

        // Extender la prueba: el cliente sigue entrando después de los 14 días.
        $this->patchJson("/api/admin/cuentas/{$cuenta->id}/vigencia", ['fin' => today()->subYear()->toDateString()])->assertUnprocessable();
        $this->patchJson("/api/admin/cuentas/{$cuenta->id}/vigencia", ['fin' => today()->addDays(30)->toDateString()])->assertOk();
        $this->assertSame(today()->addDays(30)->toDateString(), $cuenta->fresh()->trial_hasta->toDateString());
        $this->travel(20)->days();
        $this->assertSame('trial', $cuenta->fresh()->estadoEfectivo());
        $this->travelBack();

        // Plan asignado sin pago: queda como deuda hasta registrarlo.
        $this->postJson("/api/admin/cuentas/{$cuenta->id}/suscripcion", [
            'plan_id' => $this->plan('negocio')->id, 'ciclo' => 'mensual', 'inicio' => today()->toDateString(), 'monto' => '89.00', 'pagado' => false,
        ])->assertCreated();
        $this->getJson('/api/admin/cuentas')->assertJsonPath('data.0.saldo', '89.00');
        $this->getJson('/api/admin/metricas')->assertJsonPath('data.por_cobrar', '89.00');
        $this->postJson("/api/admin/cuentas/{$cuenta->id}/pagos", ['fecha' => today()->toDateString(), 'monto' => 50, 'medio' => 'yape'])->assertStatus(428);
        $this->postJson("/api/admin/cuentas/{$cuenta->id}/pagos", ['fecha' => today()->addDay()->toDateString(), 'monto' => 50, 'medio' => 'yape'], ['Idempotency-Key' => 'pago-1'])
            ->assertJsonValidationErrors('fecha');
        $datosPago = ['fecha' => today()->toDateString(), 'monto' => '50.00', 'medio' => 'yape', 'referencia' => 'OP-9'];
        $pago = $this->postJson("/api/admin/cuentas/{$cuenta->id}/pagos", $datosPago, ['Idempotency-Key' => 'pago-2'])->assertCreated()->json('data.id');
        // Doble clic: la misma clave devuelve el mismo pago, sin registrar otro.
        $this->postJson("/api/admin/cuentas/{$cuenta->id}/pagos", $datosPago, ['Idempotency-Key' => 'pago-2'])->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $pago);
        $ficha()->assertJsonPath('data.saldo', '39.00')->assertJsonPath('data.pagos.0.medio', 'yape')->assertJsonCount(2, 'data.suscripciones');
        $this->deleteJson("/api/admin/cuentas/{$cuenta->id}/pagos/{$pago}")->assertOk();
        $ficha()->assertJsonPath('data.saldo', '89.00');

        // Como antes: asignar con pago lo deja registrado.
        $this->postJson("/api/admin/cuentas/{$cuenta->id}/suscripcion", [
            'plan_id' => $this->plan('negocio')->id, 'ciclo' => 'mensual', 'inicio' => today()->toDateString(), 'monto' => '89.00', 'medio' => 'transferencia',
        ])->assertCreated();
        $ficha()->assertJsonPath('data.saldo', '89.00')->assertJsonPath('data.pagos.0.medio', 'transferencia');

        $otra = $this->crearEscenario('20100000002')['cuenta'];
        $this->deleteJson("/api/admin/cuentas/{$otra->id}/pagos/".$cuenta->pagos()->value('id'))->assertNotFound();
        $this->actingAs(User::where('email', 'ana@negocio.pe')->sole())->getJson("/api/admin/cuentas/{$cuenta->id}")->assertForbidden();
    }

    public function test_verificacion_de_correo_y_enlace_alterado(): void
    {
        $this->registrar()->assertCreated();
        $user = User::where('email', 'ana@negocio.pe')->sole();
        $url = (new VerifyEmail)->toMail($user)->actionUrl;
        $this->assertStringStartsWith(config('app.frontend_url').'/api/auth/verificar-correo/', $url);
        $ruta = substr($url, strlen(config('app.frontend_url')));

        $this->get($ruta.'0')->assertForbidden();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->get($ruta)->assertRedirect(config('app.frontend_url').'/login?correo=verificado');
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_recuperar_contrasena(): void
    {
        ['owner' => $owner] = $this->crearEscenario();
        $mensaje = $this->postJson('/api/auth/olvide', ['email' => 'nadie@test.pe'])->assertOk()->json('message');
        $this->postJson('/api/auth/olvide', ['email' => $owner->email])->assertOk()->assertJsonPath('message', $mensaje);

        $token = null;
        Notification::assertSentTo($owner, ResetPassword::class, function (ResetPassword $n) use (&$token) {
            $token = $n->token;

            return true;
        });
        $datos = ['email' => $owner->email, 'password' => 'Nueva1234'];
        $this->postJson('/api/auth/restablecer', [...$datos, 'token' => 'malo'])->assertJsonValidationErrors('email');
        $this->postJson('/api/auth/restablecer', [...$datos, 'token' => $token])->assertOk();
        $this->postJson('/api/auth/restablecer', [...$datos, 'token' => $token])->assertUnprocessable();
        $this->postJson('/api/auth/login', $datos)->assertOk();
    }
}
