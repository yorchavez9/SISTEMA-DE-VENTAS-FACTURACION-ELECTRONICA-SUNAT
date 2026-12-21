<?php

namespace Database\Seeders;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Empresa;
use App\Models\Tercero;
use Illuminate\Database\Seeder;

/**
 * Clientes y proveedores de la empresa demo. Nombres y documentos ficticios: los RUC solo cumplen el
 * dígito verificador, así que "Buscar RUC" no los encontrará y no deben usarse en producción.
 * Repetible: solo agrega lo que falta, sin pisar cambios hechos a mano.
 */
class TercerosDemoSeeder extends Seeder
{
    private const CLIENTE = ['es_cliente' => true, 'es_proveedor' => false];

    private const PROVEEDOR = ['es_cliente' => false, 'es_proveedor' => true];

    private const AMBOS = ['es_cliente' => true, 'es_proveedor' => true];

    // tipo doc, número, nombre, dirección, correo, teléfono, rol, [extra]
    private const TERCEROS = [
        ['6', '20999999019', 'COMERCIAL DEMO UNO SAC', 'JR. FICTICIO 101', 'compras@demo-uno.test', '900000001', self::CLIENTE, ['limite_credito' => 5000, 'dias_credito' => 30]],
        ['6', '20999999027', 'CONSTRUCTORA DEMO DOS SAC', 'AV. FICTICIA 202', 'logistica@demo-dos.test', '900000002', self::CLIENTE, ['es_agente_retencion' => true, 'limite_credito' => 20000, 'dias_credito' => 45]],
        ['6', '20999999035', 'BODEGA DEMO TRES EIRL', 'CALLE FICTICIA 303', null, '900000003', self::CLIENTE, []],
        ['1', '00000001', 'PEREZ DEMO ANA', null, 'ana@demo.test', '900000004', self::CLIENTE, []],
        ['1', '00000002', 'QUISPE DEMO LUIS', null, null, '900000005', self::CLIENTE, []],
        ['4', 'CE0000001', 'SMITH DEMO JOHN', null, null, null, self::CLIENTE, []],
        ['6', '20999999043', 'IMPORTADORA DEMO CUATRO SAC', 'AV. FICTICIA 404', 'ventas@demo-cuatro.test', '900000006', self::PROVEEDOR, ['dias_credito' => 30]],
        ['6', '20999999051', 'PAPELERA DEMO CINCO SAC', 'JR. FICTICIO 505', 'pedidos@demo-cinco.test', '900000007', self::PROVEEDOR, ['es_agente_percepcion' => true, 'dias_credito' => 15]],
        ['6', '20999999060', 'ALIMENTOS DEMO SEIS SAC', 'AV. FICTICIA 606', null, '900000008', self::PROVEEDOR, []],
        ['6', '20999999078', 'SERVICIOS DEMO SIETE SRL', 'CALLE FICTICIA 707', 'contacto@demo-siete.test', '900000009', self::AMBOS, []],
    ];

    public function run(EmpresaContext $context): void
    {
        $empresa = Empresa::query()->where('ruc', DemoSeeder::RUC)
            ->whereRelation('cuenta', 'email', DemoSeeder::CUENTA)->firstOrFail();

        $context->run($empresa, function (): void {
            foreach (self::TERCEROS as [$tipo, $numero, $nombre, $direccion, $email, $telefono, $rol, $extra]) {
                $ubicacion = $direccion
                    ? ['direccion' => $direccion, 'ubigeo' => '150101', 'departamento' => 'LIMA', 'provincia' => 'LIMA', 'distrito' => 'LIMA'] : [];

                Tercero::firstOrCreate(['tipo_doc' => $tipo, 'num_doc' => $numero], [
                    'razon_social' => $nombre, 'email' => $email, 'telefono' => $telefono, ...$ubicacion, ...$rol, ...$extra,
                ]);
            }
        });
    }
}
