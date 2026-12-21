<?php

namespace App\Modules\Importacion\Support;

use DateTimeInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Throwable;

/** Lectura de la primera hoja de un .xlsx y creación de plantillas. */
final class LibroExcel
{
    public const MAX_FILAS = 1000;

    /** Un archivo puede declarar celdas vacías hasta la fila 1 048 576: se deja de leer mucho antes. */
    private const MAX_VACIAS_SEGUIDAS = 200;

    /**
     * @param  array<string, array{titulo: string}>  $columnas
     * @return array{filas: array<int, array<string, scalar|null>>, ignoradas: list<string>} filas por número de fila en Excel
     */
    public function leer(string $ruta, array $columnas): array
    {
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));
        try {
            $reader->open($ruta);
            foreach ($reader->getSheetIterator() as $hoja) {
                return $this->leerHoja($hoja->getRowIterator(), $columnas);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            $this->fallar('No se pudo leer el archivo. Guárdelo como Libro de Excel (.xlsx) e inténtelo de nuevo.');
        } finally {
            $reader->close();
        }

        return $this->fallar('El archivo no tiene hojas.');
    }

    /**
     * @param  array<string, array{titulo: string, ayuda: string, obligatoria?: bool}>  $columnas
     * @return string ruta temporal
     */
    public function plantilla(array $columnas): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'plantilla');
        $negrita = new Style(fontBold: true);
        $writer = new Writer;
        $writer->openToFile($ruta);

        $hoja = $writer->getCurrentSheet()->setName('Datos');
        $hoja->setColumnWidthForRange(22, 1, count($columnas));
        $writer->addRow(Row::fromValuesWithStyle(array_values(array_map(
            fn (array $c) => $c['titulo'].(($c['obligatoria'] ?? false) ? ' *' : ''), $columnas)), $negrita));

        $ayuda = $writer->addNewSheetAndMakeItCurrent()->setName('Instrucciones');
        $ayuda->setColumnWidth(28, 1);
        $ayuda->setColumnWidth(100, 2);
        $writer->addRow(Row::fromValuesWithStyle(['Columna', 'Qué escribir'], $negrita));
        foreach ($columnas as $c) {
            $writer->addRow(Row::fromValues([$c['titulo'], (($c['obligatoria'] ?? false) ? 'Obligatoria. ' : '').$c['ayuda']]));
        }
        $writer->addRow(Row::fromValues(['', '']));
        $writer->addRow(Row::fromValues(['Importante', 'Escriba los datos en la hoja "Datos", desde la fila 2. Máximo '.self::MAX_FILAS.' filas por archivo.']));
        $writer->close();

        return $ruta;
    }

    /**
     * @param  iterable<int, Row>  $filas
     * @param  array<string, array{titulo: string}>  $columnas
     * @return array{filas: array<int, array<string, scalar|null>>, ignoradas: list<string>}
     */
    private function leerHoja(iterable $filas, array $columnas): array
    {
        $porTitulo = [];
        foreach ($columnas as $clave => $c) {
            $porTitulo[$this->normalizar($c['titulo'])] = $clave;
        }

        $mapa = null;
        $resultado = [];
        $ignoradas = [];
        $vacias = 0;
        $n = 0;
        foreach ($filas as $fila) {
            $n++;
            $valores = array_filter(array_map($this->valor(...), $fila->cells), fn ($v) => $v !== null && $v !== '');
            if ($valores === []) {
                if (++$vacias > self::MAX_VACIAS_SEGUIDAS) {
                    break;
                }

                continue;
            }
            $vacias = 0;

            if ($mapa === null) {
                $mapa = [];
                foreach ($valores as $i => $titulo) {
                    $clave = $porTitulo[$this->normalizar((string) $titulo)] ?? null;
                    if ($clave === null) {
                        $ignoradas[] = Str::limit((string) $titulo, 50);
                    } elseif (in_array($clave, $mapa, true)) {
                        $this->fallar("La columna \"{$titulo}\" está repetida.");
                    } else {
                        $mapa[$i] = $clave;
                    }
                }
                if ($mapa === []) {
                    $this->fallar('No se reconoció ninguna columna. La primera fila debe tener los títulos de la plantilla.');
                }

                continue;
            }

            $datos = array_fill_keys(array_values($mapa), null);
            foreach (array_intersect_key($valores, $mapa) as $i => $valor) {
                $datos[$mapa[$i]] = $valor;
            }
            if (array_filter($datos, fn ($v) => $v !== null) === []) {
                continue; // solo había datos en columnas ignoradas
            }
            if (count($resultado) >= self::MAX_FILAS) {
                $this->fallar('El archivo supera las '.self::MAX_FILAS.' filas. Divídalo en varios.');
            }
            $resultado[$n] = $datos;
        }

        return $resultado === [] ? $this->fallar('El archivo no tiene filas con datos.') : ['filas' => $resultado, 'ignoradas' => $ignoradas];
    }

    /** Conserva int/float para distinguir un número de Excel de un texto. */
    private function valor(Cell $celda): string|int|float|bool|null
    {
        $v = $celda instanceof FormulaCell ? $celda->getComputedValue() : $celda->getValue();

        return match (true) {
            is_string($v) => trim($v),
            is_scalar($v), $v === null => $v,
            $v instanceof DateTimeInterface => $v->format('Y-m-d'),
            is_array($v) => trim(implode('', array_map(fn ($t) => $t->text ?? '', $v))),
            default => null,
        };
    }

    private function normalizar(string $texto): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($texto))));
    }

    private function fallar(string $mensaje): never
    {
        throw ValidationException::withMessages(['archivo' => $mensaje]);
    }
}
