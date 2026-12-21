<?php

namespace App\Modules\Importacion\Services;

use App\Models\User;
use App\Modules\Importacion\Support\LibroExcel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Importación todo o nada: si una fila tiene errores no se guarda ninguna. La simulación ejecuta lo mismo
 * y revierte, por lo que su resultado es el de la importación real.
 */
abstract class Importador
{
    private const MAX_ERRORES = 100;

    protected User $user;

    public function __construct(private readonly LibroExcel $libro) {}

    /** @return array<string, array{titulo: string, ayuda: string, obligatoria?: bool}> */
    abstract public function columnas(User $user): array;

    abstract protected function log(): string;

    /** @param array<string, scalar|null> $fila */
    abstract protected function buscar(array $fila): ?Model;

    /**
     * Valida y guarda. En una actualización, las celdas vacías conservan el valor actual.
     *
     * @param  array<string, scalar|null>  $fila
     */
    abstract protected function guardar(array $fila, ?Model $actual): Model;

    public function plantilla(User $user): string
    {
        return $this->libro->plantilla($this->columnas($user));
    }

    /** @return array<string, mixed> */
    public function ejecutar(string $ruta, User $user, bool $simular, bool $actualizar): array
    {
        $this->user = $user;
        ['filas' => $filas, 'ignoradas' => $ignoradas] = $this->libro->leer($ruta, $this->columnas($user));

        $r = ['creados' => 0, 'actualizados' => 0, 'omitidos' => 0];
        $errores = [];
        $vistos = [];

        DB::beginTransaction();
        try {
            foreach ($filas as $n => $fila) {
                try {
                    $actual = $this->buscar($fila);
                    if ($actual && isset($vistos[$actual->getKey()])) {
                        $this->error("Repite el registro de la fila {$vistos[$actual->getKey()]}.");
                    }
                    if ($actual && ! $actualizar) {
                        $r['omitidos']++;
                    } else {
                        $guardado = $this->guardar($fila, $actual);
                        $r[$actual ? 'actualizados' : 'creados']++;
                    }
                    $vistos[($actual ?? $guardado)->getKey()] = $n;
                } catch (ValidationException $e) {
                    $errores[] = ['fila' => $n, 'mensajes' => array_values(array_unique(Arr::flatten($e->errors())))];
                }
            }

            $aplicar = ! $simular && $errores === [];
            if ($aplicar) {
                activity($this->log())->withProperties($r)->log('Importación desde Excel');
            }
            $aplicar ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return [
            ...$r,
            'aplicado' => $aplicar,
            'total_errores' => count($errores),
            'errores' => array_slice($errores, 0, self::MAX_ERRORES),
            'columnas_ignoradas' => $ignoradas,
        ];
    }

    // ---------- Conversión de celdas ----------

    /** Excel guarda 7751234567890 o 118.5 como número: se devuelven sin ".0" ni error binario. */
    protected function texto(string|int|float|bool|null $v): ?string
    {
        if (is_float($v)) {
            $v = rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.');
        }
        $v = is_bool($v) ? ($v ? '1' : '0') : trim((string) $v);

        return $v === '' ? null : $v;
    }

    /** Código con longitud fija: repone los ceros iniciales que Excel quita a los números. */
    protected function codigo(string|int|float|bool|null $v, int $largo): ?string
    {
        $texto = $this->texto($v);

        return (is_int($v) || is_float($v)) && ctype_digit((string) $texto) ? str_pad($texto, $largo, '0', STR_PAD_LEFT) : $texto;
    }

    protected function siNo(string|int|float|bool|null $v, string $columna): ?bool
    {
        return match ($this->clave($this->texto($v))) {
            '' => null,
            'si', 's', 'x', '1', 'verdadero', 'true' => true,
            'no', 'n', '0', 'falso', 'false' => false,
            default => $this->error("{$columna}: escriba Sí o No."),
        };
    }

    /**
     * Acepta el código o el nombre (completo o su inicio, si no es ambiguo).
     *
     * @param  array<int|string, string>  $catalogo
     */
    protected function opcion(string|int|float|bool|null $v, array $catalogo, string $columna): ?string
    {
        $texto = $this->texto($v);
        if ($texto === null) {
            return null;
        }
        $buscado = $this->clave($texto);
        $parciales = [];
        foreach ($catalogo as $codigo => $nombre) {
            $nombre = $this->clave($nombre);
            if ($buscado === $this->clave((string) $codigo) || $buscado === $nombre) {
                return (string) $codigo;
            }
            if (str_starts_with($nombre, $buscado)) {
                $parciales[] = (string) $codigo;
            }
        }

        return count($parciales) === 1 ? $parciales[0] : $this->error("{$columna}: \"".Str::limit($texto, 40).'" no es un valor válido.');
    }

    protected function error(string $mensaje): never
    {
        throw ValidationException::withMessages(['fila' => $mensaje]);
    }

    private function clave(?string $texto): string
    {
        return trim(Str::lower(Str::ascii((string) $texto)));
    }
}
