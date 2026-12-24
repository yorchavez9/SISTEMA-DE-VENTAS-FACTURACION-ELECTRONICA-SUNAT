<?php

namespace App\Modules\Seguridad\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Models\Empresa;
use App\Models\User;
use App\Modules\Auth\Support\RecuperacionCuenta;
use App\Modules\Saas\Support\LimitesPlan;
use App\Modules\Seguridad\Http\Requests\UsuarioRequest;
use App\Modules\Seguridad\Http\Resources\UsuarioResource;
use App\Modules\Seguridad\Support\Delegacion;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Usuarios con acceso a la empresa activa. Un usuario pertenece a una sola cuenta
 * y puede tener acceso (con distinto rol) a varias empresas de esa cuenta.
 */
final class UsuarioController extends Controller
{
    public function __construct(
        private readonly EmpresaContext $context,
        private readonly LimitesPlan $limites,
        private readonly Delegacion $delegacion,
        private readonly RecuperacionCuenta $recuperacion,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        // getQuery() pierde el select de la relación: sin él, id, estado y fechas de empresa_user pisan los del usuario.
        $query = $this->usuarios()->getQuery()
            ->select('users.*', 'empresa_user.estado as estado_empresa')
            ->with(['roles', 'cuenta:id,owner_user_id', 'almacenes:id']);

        return UsuarioResource::collection(
            ListQuery::paginate($query, $request, ['users.name', 'users.email'], ['name', 'email', 'created_at'], 'name')
        );
    }

    public function show(int $usuario): UsuarioResource
    {
        return new UsuarioResource($this->buscar($usuario));
    }

    public function store(UsuarioRequest $request): JsonResponse
    {
        $empresa = $this->empresa();
        $rol = $this->rol($request->integer('rol_id'));
        $this->delegacion->exigirRol($request->user(), $rol);

        $user = DB::transaction(function () use ($request, $empresa, $rol): User {
            if ($request->validated('estado') === User::ESTADO_ACTIVO) {
                $this->limites->exigirUsuario($empresa->cuenta);
            }
            $user = new User($request->safe()->only(['name', 'email', 'password']));
            $user->cuenta_id = $empresa->cuenta_id;
            $user->estado = User::ESTADO_ACTIVO;
            $user->save();

            $empresa->usuarios()->attach($user->id, ['estado' => $request->validated('estado')]);
            $user->syncRoles([$rol]);
            $this->asignarAlmacenes($request, $user);

            return $user;
        });

        return (new UsuarioResource($this->buscar($user->id)))->response()->setStatusCode(201);
    }

    public function update(UsuarioRequest $request, int $usuario): UsuarioResource
    {
        $user = $this->buscar($usuario);
        $rol = $this->rol($request->integer('rol_id'));
        $this->delegacion->exigirUsuario($request->user(), $user);
        $this->delegacion->exigirRol($request->user(), $rol);
        $this->protegerCambiosCriticos($request, $user);
        $this->protegerIdentidad($request, $user);

        DB::transaction(function () use ($request, $user, $rol): void {
            $datos = $request->safe()->only(['name', 'email']);
            if ($request->filled('password')) {
                $datos['password'] = $request->validated('password');
            }
            if ($request->validated('estado') === User::ESTADO_ACTIVO) {
                $this->limites->exigirUsuario($this->empresa()->cuenta, $user);
            }
            $user->update($datos);

            $this->empresa()->usuarios()->updateExistingPivot($user->id, ['estado' => $request->validated('estado')]);
            $user->unsetRelation('roles');
            $user->syncRoles([$rol]);
            $this->asignarAlmacenes($request, $user);
        });

        activity('usuarios')->performedOn($user)->event('updated')
            ->withProperties(['rol_id' => $request->integer('rol_id'), 'estado' => $request->validated('estado'), 'almacenes' => $request->validated('almacenes')])
            ->log('Acceso de usuario actualizado');

        if ($request->filled('password')) {
            // Puesta por otro: se cierran sus sesiones abiertas. En cualquier caso, le llega el aviso.
            if ($request->user()->id !== $user->id) {
                $this->recuperacion->cerrarSesiones($user);
            }
            $this->recuperacion->avisar($user, 'Su contraseña cambió', $request->user()->id === $user->id
                ? 'Usted cambió la contraseña de su cuenta.'
                : "{$request->user()->name} le asignó una nueva contraseña. Se cerraron sus sesiones abiertas.");
        }

        return new UsuarioResource($this->buscar($user->id));
    }

    /**
     * Perdió el teléfono y los códigos de recuperación: quien manda sobre él (con las mismas reglas que para cambiarle
     * la contraseña) le quita los dos pasos, confirmando con su propia contraseña. Queda auditado y se le avisa.
     */
    public function quitarDosPasos(Request $request, int $usuario): JsonResponse
    {
        $request->validate(['password' => ['required', 'current_password']], [], ['password' => 'contraseña']);
        $user = $this->buscar($usuario);
        $actor = $request->user();
        abort_if($actor->id === $user->id, 422, 'Sus propios dos pasos se cambian desde «Seguridad».');
        abort_unless($user->tieneDosPasos(), 422, 'Ese usuario no tiene activa la verificación en dos pasos.');
        $this->delegacion->exigirUsuario($actor, $user);
        $this->exigirAutoridadSobreIdentidad($actor, $user, 'password');
        $this->recuperacion->quitarDosPasos($user, $actor, "lo hizo {$actor->name}");

        return response()->json(['message' => 'Se quitó la verificación en dos pasos. El usuario debe volver a activarla.']);
    }

    /** Usuarios de la misma cuenta que aún no tienen acceso a la empresa activa. */
    public function disponibles(): JsonResponse
    {
        $empresa = $this->empresa();

        return response()->json(['data' => User::query()->deCuenta($empresa->cuenta_id)->where('estado', User::ESTADO_ACTIVO)
            ->whereNotIn('id', $empresa->usuarios()->select('users.id'))
            ->orderBy('name')->limit(200)->get(['id', 'name', 'email'])]);
    }

    /** Da acceso a un usuario existente de la cuenta, sin tocar sus datos ni su contraseña. */
    public function darAcceso(Request $request): JsonResponse
    {
        $d = $request->validate(['usuario_id' => ['required', 'integer'], 'rol_id' => ['required', 'integer']]);
        $empresa = $this->empresa();
        $rol = $this->rol((int) $d['rol_id']);
        $this->delegacion->exigirRol($request->user(), $rol);
        $user = User::query()->deCuenta($empresa->cuenta_id)->where('estado', User::ESTADO_ACTIVO)->findOrFail($d['usuario_id']);

        DB::transaction(function () use ($empresa, $user, $rol): void {
            $this->limites->exigirUsuario($empresa->cuenta, $user);
            abort_if($empresa->usuarios()->whereKey($user->id)->exists(), 422, 'El usuario ya tiene acceso a esta empresa.');
            $empresa->usuarios()->attach($user->id, ['estado' => User::ESTADO_ACTIVO]);
            $user->syncRoles([$rol]);
        });
        activity('usuarios')->performedOn($user)->event('created')->withProperties(['rol_id' => $rol->id])->log('Acceso a la empresa otorgado');

        return (new UsuarioResource($this->buscar($user->id)))->response()->setStatusCode(201);
    }

    /**
     * Quita el acceso a la empresa activa (no elimina al usuario de la cuenta).
     */
    public function destroy(Request $request, int $usuario): JsonResponse
    {
        $user = $this->buscar($usuario);

        if ($user->id === $request->user()->id) {
            abort(422, 'No puede quitarse el acceso a sí mismo.');
        }
        abort_if($this->esPropietario($user), 422, 'No se puede quitar el acceso al propietario de la cuenta.');
        $this->delegacion->exigirUsuario($request->user(), $user);

        DB::transaction(function () use ($user): void {
            $user->syncRoles([]);
            $this->empresa()->usuarios()->detach($user->id);
        });

        activity('usuarios')->performedOn($user)->event('deleted')->log('Acceso a la empresa retirado');

        return response()->json(['message' => 'Acceso retirado.']);
    }

    /** Solo toca los almacenes de la empresa activa: las asignaciones en otras empresas de la cuenta se conservan. */
    private function asignarAlmacenes(UsuarioRequest $request, User $user): void
    {
        if (! $request->has('almacenes')) {
            return;
        }
        $propios = Almacen::query()->pluck('id')->all();
        $user->almacenes()->detach($propios);
        $user->almacenes()->attach(array_values(array_intersect(array_map('intval', $request->validated('almacenes')), $propios)));
        $user->unsetRelation('almacenes');
    }

    private function usuarios(): BelongsToMany
    {
        return $this->empresa()->usuarios()->where('users.cuenta_id', $this->empresa()->cuenta_id);
    }

    private function buscar(int $id): User
    {
        /** @var User */
        return $this->usuarios()->with(['roles', 'cuenta:id,owner_user_id', 'almacenes:id'])->findOrFail($id);
    }

    private function empresa(): Empresa
    {
        return $this->context->require();
    }

    private function rol(int $id): Role
    {
        return Role::query()->where('empresa_id', $this->context->id())->findOrFail($id);
    }

    private function esPropietario(User $user): bool
    {
        return $user->id === $user->cuenta?->owner_user_id;
    }

    /**
     * Correo y contraseña valen para todas las empresas del usuario: solo los cambia él mismo, el propietario
     * de la cuenta, o el administrador de la única empresa a la que tiene acceso. De lo contrario, el
     * administrador de una empresa podría entrar a otra con la cuenta de un compañero.
     */
    private function protegerIdentidad(UsuarioRequest $request, User $user): void
    {
        $cambia = $request->filled('password') || $user->name !== $request->validated('name') || $user->email !== $request->validated('email');
        $actor = $request->user();
        // Con una sesión robada no se puede fijar otra contraseña ni otro correo (y luego usar «olvidé»).
        $credenciales = $request->filled('password') || $user->email !== $request->validated('email');
        if ($actor->id === $user->id && $credenciales && ! Hash::check((string) $request->input('password_actual'), $user->password)) {
            throw ValidationException::withMessages(['password_actual' => 'Ingrese su contraseña actual para cambiar su correo o contraseña.']);
        }
        if (! $cambia || $actor->id === $user->id) {
            return;
        }
        $this->exigirAutoridadSobreIdentidad($actor, $user, 'email');
    }

    private function exigirAutoridadSobreIdentidad(User $actor, User $user, string $campo): void
    {
        if ($this->esPropietario($actor)) {
            return;
        }
        if ($this->esPropietario($user) || $user->empresas()->where('empresas.id', '!=', $this->context->id())->exists()) {
            throw ValidationException::withMessages([
                $campo => 'Solo el usuario o el propietario de la cuenta pueden cambiar su nombre, correo, contraseña o verificación en dos pasos.',
            ]);
        }
    }

    /**
     * Evita que un usuario se bloquee a sí mismo o al propietario.
     */
    private function protegerCambiosCriticos(UsuarioRequest $request, User $user): void
    {
        $esUnoMismo = $user->id === $request->user()->id;
        $rolActual = $user->roles->first()?->id;
        $cambiaRol = $rolActual !== $request->integer('rol_id');
        $desactiva = $request->validated('estado') !== User::ESTADO_ACTIVO;

        if (($esUnoMismo || $this->esPropietario($user)) && ($cambiaRol || $desactiva)) {
            throw ValidationException::withMessages([
                'rol_id' => $esUnoMismo
                    ? 'No puede cambiar su propio rol ni desactivarse.'
                    : 'No se puede cambiar el rol ni desactivar al propietario de la cuenta.',
            ]);
        }
    }
}
