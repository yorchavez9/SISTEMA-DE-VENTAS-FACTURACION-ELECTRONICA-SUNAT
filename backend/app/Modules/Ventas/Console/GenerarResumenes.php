<?php

namespace App\Modules\Ventas\Console;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Modules\Ventas\Services\ResumenBoletas;
use Illuminate\Console\Command;

/** Tarea nocturna de plataforma: un resumen por empresa y fecha con boletas pendientes, dentro del plazo de SUNAT. */
final class GenerarResumenes extends Command
{
    protected $signature = 'ventas:resumenes';

    protected $description = 'Genera los resúmenes diarios de boletas pendientes de todas las empresas';

    public function handle(EmpresaContext $context, ResumenBoletas $resumenes): int
    {
        $grupos = ResumenBoletas::pendientes(Comprobante::query()->withoutGlobalScopes())
            ->where('envio_modo', 'resumen') // si solo hay diferidas, las envía el usuario
            ->whereDate('fecha_emision', '>=', today()->subDays(ResumenBoletas::PLAZO_DIAS))
            ->toBase()->select(['empresa_id', 'fecha_emision'])->distinct()->orderBy('empresa_id')->orderBy('fecha_emision')->get();

        foreach ($grupos as $g) {
            // El fallo de una empresa no debe detener a las demás.
            rescue(fn () => $context->run(Empresa::findOrFail($g->empresa_id), fn () => $resumenes->generar(substr($g->fecha_emision, 0, 10), null)));
        }
        $this->info("Grupos: {$grupos->count()}");

        return self::SUCCESS;
    }
}
