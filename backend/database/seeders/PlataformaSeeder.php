<?php

namespace Database\Seeders;

use App\Models\PlanSaas;
use App\Models\TasaTributaria;
use Illuminate\Database\Seeder;

/** Datos base de la plataforma. Solo agrega lo que falta: nunca pisa cambios hechos por el superadmin. */
class PlataformaSeeder extends Seeder
{
    public function run(): void
    {
        // Planes de ejemplo; se ajustan desde el panel de plataforma.
        $planes = [
            ['emprendedor', 'Emprendedor', 39, 390, 1, 3, 1, 500],
            ['negocio', 'Negocio', 89, 890, 3, 10, 3, 2000],
            ['empresarial', 'Empresarial', 179, 1790, null, null, null, null],
        ];
        foreach ($planes as [$slug, $nombre, $mensual, $anual, $empresas, $usuarios, $sucursales, $comprobantes]) {
            PlanSaas::firstOrCreate(['slug' => $slug], [
                'nombre' => $nombre, 'precio_mensual' => $mensual, 'precio_anual' => $anual, 'max_empresas' => $empresas,
                'max_usuarios' => $usuarios, 'max_sucursales' => $sucursales, 'max_comprobantes_mes' => $comprobantes,
            ]);
        }

        // Activas: las acordadas en el plan maestro §11.1.
        $this->tasas('detraccion', true, 700, [
            ['004', 'Recursos hidrobiológicos', 4], ['012', 'Intermediación laboral y tercerización', 12],
            ['014', 'Carnes y despojos comestibles', 4], ['019', 'Arrendamiento de bienes', 10],
            ['020', 'Mantenimiento y reparación de bienes muebles', 12], ['022', 'Otros servicios empresariales', 12],
            ['030', 'Contratos de construcción', 4], ['037', 'Demás servicios gravados con el IGV', 12],
        ]);
        $this->tasas('detraccion', true, 400, [['027', 'Servicio de transporte de carga', 4]]);

        // Inactivas: un contador debe confirmar tasa y umbral antes de activarlas.
        $this->tasas('detraccion', false, 700, [
            ['001', 'Azúcar y melaza de caña', 10], ['003', 'Alcohol etílico', 10], ['005', 'Maíz amarillo duro', 4],
            ['008', 'Madera', 4], ['009', 'Arena y piedra', 10], ['010', 'Residuos, subproductos, desechos, recortes y desperdicios', 15],
            ['017', 'Harina, polvo y pellets de pescado', 4], ['021', 'Movimiento de carga', 10], ['024', 'Comisión mercantil', 10],
            ['025', 'Fabricación de bienes por encargo', 10], ['026', 'Servicio de transporte de personas', 10],
        ]);

        $this->tasas('percepcion', true, null, [
            ['01', 'Percepción venta interna', 2], ['02', 'Percepción a la adquisición de combustible', 1],
            ['03', 'Percepción a agente de percepción con tasa especial', 0.5],
        ]);
        // Se retiene si el comprobante supera S/ 700.
        $this->tasas('retencion', true, 700, [['01', 'Tasa 3%', 3]]);
    }

    /** @param list<array{0: string, 1: string, 2: int|float}> $filas */
    private function tasas(string $tipo, bool $activo, ?int $umbral, array $filas): void
    {
        foreach ($filas as [$codigo, $descripcion, $porcentaje]) {
            TasaTributaria::firstOrCreate(['tipo' => $tipo, 'codigo' => $codigo], [
                'descripcion' => $descripcion, 'porcentaje' => $porcentaje, 'umbral' => $umbral, 'activo' => $activo,
            ]);
        }
    }
}
