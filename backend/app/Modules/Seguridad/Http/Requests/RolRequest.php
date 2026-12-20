<?php

namespace App\Modules\Seguridad\Http\Requests;

use App\Core\Tenancy\EmpresaContext;
use App\Modules\Seguridad\Support\CatalogoPermisos;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RolRequest extends FormRequest
{
    public function rules(): array
    {
        $rolId = $this->route('rol');

        return [
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('roles', 'name')
                    ->where('empresa_id', app(EmpresaContext::class)->id())
                    ->where('guard_name', CatalogoPermisos::GUARD)
                    ->ignore($rolId),
            ],
            'permisos' => ['present', 'array'],
            'permisos.*' => ['string', 'distinct', Rule::in(app(CatalogoPermisos::class)->nombres())],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nombre'];
    }
}
