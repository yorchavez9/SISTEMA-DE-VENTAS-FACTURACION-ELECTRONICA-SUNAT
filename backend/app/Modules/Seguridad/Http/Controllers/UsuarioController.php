<?php

namespace App\Modules\Seguridad\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\User;
use App\Modules\Seguridad\Http\Requests\UsuarioRequest;
use App\Modules\Seguridad\Http\Resources\UsuarioResource;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Usuarios con acceso a la empresa activa. Un usuario pertenece a una sola cuenta
 * y puede tener acceso (con distinto rol) a varias empresas de esa cuenta.
 */
final class UsuarioController extends Controller
{
    public function __construct(private readonly EmpresaContext $context) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = $this->usuarios()->getQuery()->with(['roles', 'cuenta:id,owner_user_id']);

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

        $user = DB::transaction(function () use ($request, $empresa): User {
            $user = new User($request->safe()->only(['name', 'email', 'password']));
            $user->cuenta_id = $empresa->cuenta_id;
            $user->estado = User::ESTADO_ACTIVO;
            $user->save();

            $empresa->usuarios()->attach($user->id, ['estado' => $request->validated('estado')]);
            $user->syncRoles([$this->rol($request->integer('rol_id'))]);

            return $user;
        });

        return (new UsuarioResource($this->buscar($user->id)))->response()->setStatusCode(201);
    }

    public function update(UsuarioRequest $request, int $usuario): UsuarioResource
    {
        $user = $this->buscar($usuario);
        $this->protegerCambiosCriticos($request, $user);

        DB::transaction(function () use ($request, $user): void {
            $datos = $request->safe()->only(['name', 'email']);
            if ($request->filled('password')) {
                $datos['password'] = $request->validated('password');
            }
            $user->update($datos);

            $this->empresa()->usuarios()->updateExistingPivot($user->id, ['estado' => $request->validated('estado')]);
            $user->unsetRelation('roles');
            $user->syncRoles([$this->rol($request->integer('rol_id'))]);
        });

        activity('usuarios')->performedOn($user)->event('updated')
            ->withProperties(['rol_id' => $request->integer('rol_id'), 'estado' => $request->validated('estado')])
            ->log('Acceso de usuario actualizado');

        return new UsuarioResource($this->buscar($user->id));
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

        DB::transaction(function () use ($user): void {
            $user->syncRoles([]);
            $this->empresa()->usuarios()->detach($user->id);
        });

        activity('usuarios')->performedOn($user)->event('deleted')->log('Acceso a la empresa retirado');

        return response()->json(['message' => 'Acceso retirado.']);
    }

    private function usuarios(): BelongsToMany
    {
        return $this->empresa()->usuarios()->where('users.cuenta_id', $this->empresa()->cuenta_id);
    }

    private function buscar(int $id): User
    {
        /** @var User */
        return $this->usuarios()->with(['roles', 'cuenta:id,owner_user_id'])->findOrFail($id);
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
