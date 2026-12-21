<?php

namespace App\Modules\Importacion\Services;

use App\Models\Tercero;
use App\Models\User;
use App\Modules\Importacion\Support\LibroExcel;
use App\Modules\Terceros\Support\ValidadorTercero;
use Illuminate\Database\Eloquent\Model;

/** No consulta DNI/RUC: gastaría una consulta del cliente por fila. */
final class ImportadorTerceros extends Importador
{
    private const TIPOS_DOC = [
        '6' => 'RUC', '1' => 'DNI', '4' => 'Carnet de extranjería', '7' => 'Pasaporte', '0' => 'Otro',
    ];

    public function __construct(LibroExcel $libro, private readonly ValidadorTercero $validador)
    {
        parent::__construct($libro);
    }

    public function columnas(User $user): array
    {
        return [
            'tipo_doc' => ['titulo' => 'Tipo de documento', 'ayuda' => 'RUC, DNI, Carnet de extranjería, Pasaporte u Otro. Vacío = RUC si el número tiene 11 dígitos; en otro caso, DNI.'],
            'num_doc' => ['titulo' => 'Número de documento', 'ayuda' => 'Junto con el tipo, identifica al cliente o proveedor.', 'obligatoria' => true],
            'razon_social' => ['titulo' => 'Nombre o razón social', 'ayuda' => 'Nombre completo o razón social.', 'obligatoria' => true],
            'nombre_comercial' => ['titulo' => 'Nombre comercial', 'ayuda' => 'Opcional.'],
            'direccion' => ['titulo' => 'Dirección', 'ayuda' => 'Opcional.'],
            'departamento' => ['titulo' => 'Departamento', 'ayuda' => 'Opcional.'],
            'provincia' => ['titulo' => 'Provincia', 'ayuda' => 'Opcional.'],
            'distrito' => ['titulo' => 'Distrito', 'ayuda' => 'Opcional.'],
            'ubigeo' => ['titulo' => 'Ubigeo', 'ayuda' => '6 dígitos.'],
            'email' => ['titulo' => 'Correo', 'ayuda' => 'Opcional.'],
            'telefono' => ['titulo' => 'Teléfono', 'ayuda' => 'Opcional.'],
            'es_cliente' => ['titulo' => 'Cliente', 'ayuda' => 'Sí o No. Si deja vacías Cliente y Proveedor, se registra como cliente.'],
            'es_proveedor' => ['titulo' => 'Proveedor', 'ayuda' => 'Sí o No.'],
            'es_agente_retencion' => ['titulo' => 'Agente de retención', 'ayuda' => 'Sí o No. Vacío = No.'],
            'es_agente_percepcion' => ['titulo' => 'Agente de percepción', 'ayuda' => 'Sí o No. Vacío = No.'],
            'limite_credito' => ['titulo' => 'Límite de crédito', 'ayuda' => 'En soles, hasta 2 decimales.'],
            'dias_credito' => ['titulo' => 'Días de crédito', 'ayuda' => 'De 0 a 365. Vacío = 0.'],
            'activo' => ['titulo' => 'Activo', 'ayuda' => 'Sí o No. Vacío = Sí.'],
        ];
    }

    protected function log(): string
    {
        return 'terceros';
    }

    protected function buscar(array $fila): ?Model
    {
        [$tipo, $numero] = $this->documento($fila);

        return $numero === null ? null : Tercero::query()->where(['tipo_doc' => $tipo, 'num_doc' => $numero])->first();
    }

    protected function guardar(array $fila, ?Model $actual): Model
    {
        [$tipo, $numero] = $this->documento($fila);
        $v = fn (string $columna) => $fila[$columna] ?? null;
        $celdas = ['tipo_doc' => $tipo, 'num_doc' => $numero, 'ubigeo' => $this->codigo($v('ubigeo'), 6)];
        foreach (['razon_social', 'nombre_comercial', 'direccion', 'departamento', 'provincia', 'distrito', 'email', 'telefono', 'limite_credito', 'dias_credito'] as $c) {
            $celdas[$c] = $this->texto($v($c));
        }
        $titulos = $this->columnas($this->user);
        foreach (['es_cliente', 'es_proveedor', 'es_agente_retencion', 'es_agente_percepcion', 'activo'] as $c) {
            $celdas[$c] = $this->siNo($v($c), $titulos[$c]['titulo']);
        }

        $base = $actual?->only($actual->getFillable()) ?? [
            // Sin indicar nada es cliente; si solo se marca proveedor, no.
            'es_cliente' => $celdas['es_proveedor'] !== true, 'es_proveedor' => false,
            'es_agente_retencion' => false, 'es_agente_percepcion' => false, 'dias_credito' => 0, 'activo' => true,
        ];
        $datos = $this->validador->validar([...$base, ...array_filter($celdas, fn ($x) => $x !== null)], $actual instanceof Tercero ? $actual : null);

        if ($actual) {
            $actual->update($datos);

            return $actual;
        }

        return Tercero::create($datos);
    }

    /**
     * @param  array<string, scalar|null>  $fila
     * @return array{0: string, 1: string|null}
     */
    private function documento(array $fila): array
    {
        $numero = $fila['num_doc'] ?? null;
        $tipo = $this->opcion($fila['tipo_doc'] ?? null, self::TIPOS_DOC, 'Tipo de documento')
            ?? (strlen((string) $this->texto($numero)) === 11 ? Tercero::RUC : Tercero::DNI);

        return [$tipo, $tipo === Tercero::DNI ? $this->codigo($numero, 8) : $this->texto($numero)];
    }
}
