<?php

namespace App\Modules\Seguridad\Http\Requests;

use App\Core\Tenancy\EmpresaContext;
use App\Models\User;
use App\Modules\Seguridad\Support\CatalogoPermisos;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

final class UsuarioRequest extends FormRequest
{
    public function rules(): array
    {
        $creando = $this->isMethod('post');
        $usuarioId = $this->route('usuario');

        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => [
                'required', 'string', 'email', 'max:150',
                Rule::unique('users', 'email')->ignore($usuarioId),
            ],
            'password' => [$creando ? 'required' : 'nullable', 'string', Password::min(8)->letters()->numbers()],
            'password_actual' => ['nullable', 'string', 'max:255'],
            'rol_id' => [
                'required', 'integer',
                Rule::exists('roles', 'id')
                    ->where('empresa_id', app(EmpresaContext::class)->id())
                    ->where('guard_name', CatalogoPermisos::GUARD),
            ],
            'estado' => ['required', Rule::in([User::ESTADO_ACTIVO, User::ESTADO_INACTIVO])],
            // Vacío: todos los almacenes. Si no se envía, no cambia.
            'almacenes' => ['sometimes', 'array', 'max:200'],
            'almacenes.*' => ['integer', 'distinct', Rule::exists('almacenes', 'id')->where('empresa_id', app(EmpresaContext::class)->id())],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nombre', 'rol_id' => 'rol', 'password' => 'contraseña'];
    }
}
