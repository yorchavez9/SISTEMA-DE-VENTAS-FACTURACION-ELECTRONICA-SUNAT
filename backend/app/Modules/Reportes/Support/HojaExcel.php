<?php

namespace App\Modules\Reportes\Support;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Libro de una hoja con títulos en negrita. Las columnas numéricas se escriben como número para poder sumarlas en Excel. */
final class HojaExcel
{
    /**
     * @param  array<string, string>  $columnas  clave => título
     * @param  iterable<array<string, mixed>>  $filas
     * @param  list<string>  $numericas
     * @param  list<array{0: string, 1: string}>  $encabezado  filas «dato: valor» antes de los títulos
     */
    public static function descargar(string $archivo, string $hoja, array $columnas, iterable $filas, array $numericas, array $encabezado = []): BinaryFileResponse
    {
        $ruta = tempnam(sys_get_temp_dir(), 'reporte');
        $writer = new Writer;
        $writer->openToFile($ruta);
        $writer->getCurrentSheet()->setName($hoja)->setColumnWidthForRange(16, 1, count($columnas));
        foreach ($encabezado as [$dato, $valor]) {
            $writer->addRow(Row::fromValues([$dato, $valor]));
        }
        if ($encabezado !== []) {
            $writer->addRow(Row::fromValues([]));
        }
        $writer->addRow(Row::fromValuesWithStyle(array_values($columnas), new Style(fontBold: true)));
        foreach ($filas as $fila) {
            $writer->addRow(Row::fromValues(array_map(
                fn (string $c) => in_array($c, $numericas, true) && isset($fila[$c]) ? (float) $fila[$c] : (string) ($fila[$c] ?? ''),
                array_keys($columnas))));
        }
        $writer->close();

        return response()->download($ruta, $archivo, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
    }
}
