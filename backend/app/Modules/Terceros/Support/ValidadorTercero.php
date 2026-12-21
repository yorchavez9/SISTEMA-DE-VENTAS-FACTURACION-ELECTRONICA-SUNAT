<?php

namespace App\Modules\Terceros\Support;

use App\Core\Rules\RucValido;
use App\Core\Tenancy\EmpresaContext;
use App\Models\Tercero;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Las mismas reglas para el formulario y la importación. */
final class ValidadorTercero
{
    public function __construct(private readonly EmpresaContext $context) {}

    /**
     * @param  array<string, mixed>  $entrada
     * @return array<string, mixed>
     */
    public function validar(array $entrada, ?Tercero $actual = null): array
    {
        $tipo = $entrada['tipo_doc'] ?? null;

        return Validator::make($entrada, [
            'tipo_doc' => ['required', 'string', Rule::in(Tercero::TIPOS_DOC)],
            'num_doc' => [
                'required', 'string', ...$this->reglasNumero($tipo),
                Rule::unique('terceros')->where('empresa_id', $this->context->id())
                    ->where('tipo_doc', is_string($tipo) ? $tipo : '')->ignore($actual?->id),
            ],
            'razon_social' => ['required', 'string', 'max:200'],
            'nombre_comercial' => ['nullable', 'string', 'max:200'],
            'direccion' => ['nullable', 'string', 'max:250'],
            'ubigeo' => ['nullable', 'digits:6'],
            'departamento' => ['nullable', 'string', 'max:60'],
            'provincia' => ['nullable', 'string', 'max:60'],
            'distrito' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:150'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'es_cliente' => ['required', 'boolean'],
            'es_proveedor' => ['required', 'boolean', function (string $campo, mixed $valor, Closure $fail) use ($entrada): void {
                if (! $valor && ! filter_var($entrada['es_cliente'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $fail('Marque si es cliente, proveedor o ambos.');
                }
            }],
            'es_agente_retencion' => ['required', 'boolean'],
            'es_buen_contribuyente' => ['sometimes', 'boolean'],
            'es_agente_percepcion' => ['required', 'boolean'],
            'limite_credito' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999'],
            'dias_credito' => ['required', 'integer', 'min:0', 'max:365'],
            'estado_ruc' => ['nullable', 'string', 'max:40'],
            'condicion_ruc' => ['nullable', 'string', 'max:40'],
            'activo' => ['required', 'boolean'],
        ], ['num_doc.unique' => 'Ya existe un registro con ese documento.'])->validate();
    }

    /** @return list<mixed> */
    public function reglasNumero(mixed $tipo): array
    {
        return match ($tipo) {
            Tercero::DNI => ['digits:8'],
            Tercero::RUC => [new RucValido],
            Tercero::SIN_DOCUMENTO => ['regex:/^[A-Za-z0-9-]{1,15}$/'],
            default => ['regex:/^[A-Za-z0-9]{1,12}$/'],
        };
    }
}
