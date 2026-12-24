<?php

namespace App\Modules\Seguridad\Http\Controllers;

use App\Core\Http\ListQuery;
use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Modules\Seguridad\Http\Requests\RolRequest;
use App\Modules\Seguridad\Http\Resources\RolResource;
use App\Modules\Seguridad\Support\CatalogoPermisos;
use App\Modules\Seguridad\Support\Delegacion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

final class RolController extends Controller
{
    public function __construct(
        private readonly EmpresaContext $context,
        private readonly CatalogoPermisos $catalogo,
        private readonly Delegacion $delegacion,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = $this->query()->with('permissions:id,name')->addSelect([
            'usuarios_count' => DB::table('model_has_roles')
                ->selectRaw('count(*)')
                ->whereColumn('model_has_roles.role_id', 'roles.id')
                ->where('model_has_roles.empresa_id', $this->context->id()),
        ]);

        return RolResource::collection(ListQuery::paginate($query, $request, ['name'], ['name', 'created_at'], 'name'));
    }

    public function show(int $rol): RolResource
    {
        return new RolResource($this->buscar($rol)->load('permissions:id,name'));
    }

    public function store(RolRequest $request): JsonResponse
    {
        $this->delegacion->exigirPermisos($request->user(), $request->validated('permisos'));
        $rol = DB::transaction(function () use ($request): Role {
            $rol = Role::create([
                'name' => $request->validated('name'),
                'guard_name' => CatalogoPermisos::GUARD,
                'empresa_id' => $this->context->id(),
            ]);
            $rol->syncPermissions($request->validated('permisos'));

            return $rol;
        });

        $this->auditar($rol, 'created', 'Rol creado', $request->validated());

        return (new RolResource($rol->load('permissions:id,name')))->response()->setStatusCode(201);
    }

    public function update(RolRequest $request, int $rol): RolResource
    {
        $modelo = $this->buscar($rol);
        $this->protegerAdministrador($modelo);
        $anteriores = $modelo->permissions->pluck('name')->all();
        // Ni sumar permisos que no tiene, ni tocar un rol que tiene más que él.
        $this->delegacion->exigirPermisos($request->user(), [...$anteriores, ...$request->validated('permisos')]);

        DB::transaction(function () use ($request, $modelo): void {
            $modelo->update(['name' => $request->validated('name')]);
            $modelo->syncPermissions($request->validated('permisos'));
        });

        $this->auditar($modelo, 'updated', 'Rol actualizado', [
            'attributes' => $request->validated(),
            'old' => ['permisos' => $anteriores],
        ]);

        return new RolResource($modelo->fresh()->load('permissions:id,name'));
    }

    public function destroy(int $rol): JsonResponse
    {
        $modelo = $this->buscar($rol);
        $this->protegerAdministrador($modelo);

        $enUso = DB::table('model_has_roles')
            ->where('role_id', $modelo->id)->where('empresa_id', $this->context->id())->exists();
        abort_if($enUso, 422, 'No se puede eliminar un rol asignado a usuarios.');

        $modelo->delete();
        $this->auditar($modelo, 'deleted', 'Rol eliminado', ['name' => $modelo->name]);

        return response()->json(['message' => 'Rol eliminado.']);
    }

    private function query(): Builder
    {
        return Role::query()
            ->select('roles.*')
            ->where('roles.empresa_id', $this->context->id())
            ->where('roles.guard_name', CatalogoPermisos::GUARD);
    }

    private function buscar(int $id): Role
    {
        return $this->query()->findOrFail($id);
    }

    private function protegerAdministrador(Role $rol): void
    {
        abort_if($this->catalogo->esAdministrador($rol->name), 422, 'El rol Administrador no se puede modificar ni eliminar.');
    }

    /** @param array<string, mixed> $propiedades */
    private function auditar(Role $rol, string $evento, string $descripcion, array $propiedades): void
    {
        activity('roles')->performedOn($rol)->event($evento)->withProperties($propiedades)->log($descripcion);
    }
}
