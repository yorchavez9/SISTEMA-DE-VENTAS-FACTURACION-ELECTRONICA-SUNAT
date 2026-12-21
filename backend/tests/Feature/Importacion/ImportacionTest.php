<?php

namespace Tests\Feature\Importacion;

use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Tercero;
use App\Models\User;
use App\Modules\Importacion\Support\LibroExcel;
use Database\Seeders\PlataformaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class ImportacionTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $owner;

    /** @var list<string> */
    private array $temporales = [];

    protected function setUp(): void
    {
        parent::setUp();
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario();
        $this->seed(PlataformaSeeder::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->temporales as $ruta) {
            @unlink($ruta); // Windows puede tenerlo aún abierto
        }
    }

    /** @param list<list<mixed>> $filas */
    private function excel(array $filas): UploadedFile
    {
        $this->temporales[] = $ruta = tempnam(sys_get_temp_dir(), 'imp');
        $w = new Writer;
        $w->openToFile($ruta);
        foreach ($filas as $f) {
            $w->addRow(Row::fromValues($f));
        }
        $w->close();

        return new UploadedFile($ruta, 'datos.xlsx', null, null, true);
    }

    private function importar(string $recurso, array|UploadedFile $filas, bool $simular = false, bool $actualizar = false, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->owner)->post("/api/importaciones/{$recurso}", [
            'archivo' => is_array($filas) ? $this->excel($filas) : $filas, 'simular' => $simular ? '1' : '0', 'actualizar' => $actualizar ? '1' : '0',
        ], $this->headersEmpresa($this->empresa));
    }

    private function producto(string $sku): Producto
    {
        return Producto::withoutGlobalScopes()->where('sku', $sku)->sole();
    }

    public function test_importa_productos_con_tipos_de_excel(): void
    {
        $filas = [
            ['Código interno', 'NOMBRE *', 'tipo', 'Unidad', 'Categoria', 'Código de barras', 'Precio de venta', 'Precio de compra', 'Código de detracción', 'Afectación IGV', 'Bolsa plástica', 'Notas'],
            ['A1', 'Teclado', null, null, 'Accesorios', 7751234567890, 39.9, 22.1, null, null, null, 'x'],
            [],
            ['S1', 'Soporte', 'servicio', 'hora', 'Servicios', null, 120, null, 37, 'gravado', 'no', null],
            [null, 'Papa', null, 'KGM', 'accesorios', null, '3.20', null, null, 'exonerado', true, null],
        ];
        $this->importar('productos', $filas, simular: true)->assertOk()
            ->assertJsonPath('data.creados', 3)->assertJsonPath('data.aplicado', false)->assertJsonPath('data.columnas_ignoradas', ['Notas']);
        $this->assertSame(0, DB::table('productos')->count() + DB::table('categorias')->count());

        $this->importar('productos', $filas)->assertOk()->assertJsonPath('data.creados', 3)->assertJsonPath('data.aplicado', true);
        $a = $this->producto('A1');
        $this->assertSame(['7751234567890', '39.900000', '22.100000', 'NIU', '10'], [$a->codigo_barras, $a->precio_venta, $a->precio_compra, $a->unidad, $a->tip_afe_igv]);
        $s = $this->producto('S1');
        $this->assertSame(['servicio', 'HUR'], [$s->tipo, $s->unidad]);
        $this->assertNotNull($s->detraccion_tasa_id);
        $papa = Producto::withoutGlobalScopes()->where('nombre', 'Papa')->sole();
        $this->assertSame(['20', true], [$papa->tip_afe_igv, $papa->afecto_icbper]);

        // Repetir el archivo no duplica, tampoco el producto sin código.
        $this->importar('productos', $filas)->assertJsonPath('data.creados', 0)->assertJsonPath('data.omitidos', 3);
        $this->assertSame(3, DB::table('productos')->count());
    }

    public function test_un_error_revierte_todo_e_indica_la_fila(): void
    {
        $r = $this->importar('productos', [
            ['Código interno', 'Nombre', 'Unidad', 'Precio de venta', 'Categoría'],
            ['A1', 'Bueno', null, 10, 'Nueva'],
            ['A2', null, null, 10, null],
            ['A3', 'Unidad mala', 'mililitros cuadrados', 10, null],
            ['A4', 'Ambigua', 'met', 10, null],
            ['A5', 'Coma decimal', null, '12,50', null],
            ['A1', 'Repetido', null, 10, null],
        ])->assertOk()->assertJsonPath('data.aplicado', false)->assertJsonPath('data.total_errores', 5);

        $this->assertSame([3, 4, 5, 6, 7], array_column($r->json('data.errores'), 'fila'));
        $this->assertStringContainsString('fila 2', $r->json('data.errores.4.mensajes.0'));
        $this->assertSame(0, DB::table('productos')->count() + DB::table('categorias')->count());
    }

    public function test_actualizar_conserva_celdas_vacias_y_precios_por_lista(): void
    {
        $this->importar('productos', [['Código interno', 'Nombre', 'Precio de venta', 'Precio de compra', 'Marca'], ['A1', 'Mouse', 35, 18, 'Kusi']]);
        $p = $this->producto('A1');
        $lista = DB::table('listas_precio')->insertGetId(['empresa_id' => $this->empresa->id, 'nombre' => 'May']);
        DB::table('producto_precios')->insert(['producto_id' => $p->id, 'lista_precio_id' => $lista, 'cantidad_minima' => 6, 'precio' => 30]);

        $cambio = [['Código interno', 'Precio de venta', 'Marca'], ['A1', 40, null]];
        $this->importar('productos', $cambio)->assertJsonPath('data.omitidos', 1);
        $this->assertSame('35.000000', $p->fresh()->precio_venta);
        $this->importar('productos', $cambio, actualizar: true)->assertJsonPath('data.actualizados', 1)->assertJsonPath('data.aplicado', true);

        $n = $p->fresh();
        $this->assertSame(['40.000000', '18.000000', 'Mouse', $p->marca_id], [$n->precio_venta, $n->precio_compra, $n->nombre, $n->marca_id]);
        $this->assertSame(1, DB::table('producto_precios')->count());
    }

    public function test_importa_terceros(): void
    {
        $filas = [
            ['Tipo de documento', 'Número de documento', 'Nombre o razón social', 'Proveedor', 'Ubigeo', 'Días de crédito'],
            [null, 20131312955, 'SUNAT', null, 10101, 30],
            ['DNI', 1234567, 'Ana', null, null, null], // Excel quitó el cero inicial
            ['RUC', '20100070970', 'Solo proveedor', 'Sí', null, null],
        ];
        $this->importar('terceros', $filas)->assertOk()->assertJsonPath('data.creados', 3);
        $t = fn (string $n) => Tercero::withoutGlobalScopes()->where('num_doc', $n)->sole();
        $this->assertSame(['6', '010101', 30, true], [$t('20131312955')->tipo_doc, $t('20131312955')->ubigeo, $t('20131312955')->dias_credito, $t('20131312955')->es_cliente]);
        $this->assertSame('1', $t('01234567')->tipo_doc);
        $this->assertSame([false, true], [$t('20100070970')->es_cliente, $t('20100070970')->es_proveedor]);

        $this->importar('terceros', [['Número de documento', 'Nombre o razón social'], ['20131312954', 'RUC malo'], [null, 'Sin número']])
            ->assertJsonPath('data.total_errores', 2)->assertJsonPath('data.aplicado', false);
    }

    public function test_archivos_invalidos(): void
    {
        $this->importar('productos', UploadedFile::fake()->createWithContent('datos.xlsx', 'no soy excel'))->assertJsonValidationErrors('archivo');
        $this->importar('productos', UploadedFile::fake()->create('datos.csv', 1))->assertJsonValidationErrors('archivo');
        $this->importar('productos', [['Otra cosa'], ['x']])->assertJsonValidationErrors('archivo');
        $this->importar('productos', [['Nombre']])->assertJsonValidationErrors('archivo');
        $this->importar('productos', [['Nombre'], ...array_fill(0, LibroExcel::MAX_FILAS + 1, ['x'])])->assertJsonValidationErrors('archivo');
    }

    public function test_permisos_costos_y_aislamiento(): void
    {
        $datos = [['Código interno', 'Nombre', 'Precio de venta', 'Precio de compra'], ['A1', 'Mouse', 35, 18]];
        $vendedor = $this->crearUsuarioConRol($this->empresa, 'Vendedor', 'v@test.pe');
        $this->importar('productos', $datos, user: $vendedor)->assertForbidden();
        $this->importar('terceros', [['Nombre'], ['x']], actualizar: true, user: $vendedor)->assertForbidden();

        $almacenero = $this->crearUsuarioConRol($this->empresa, 'Almacenero', 'a@test.pe');
        $this->importar('productos', $datos, user: $almacenero)->assertOk()->assertJsonPath('data.columnas_ignoradas', ['Precio de compra']);
        $this->assertNull($this->producto('A1')->precio_compra);

        // Otra empresa puede usar el mismo código sin tocar el producto ajeno.
        ['empresa' => $this->empresa, 'owner' => $this->owner] = $this->crearEscenario('20100000002');
        $this->importar('productos', $datos, actualizar: true)->assertJsonPath('data.creados', 1);
        $this->assertSame(2, DB::table('productos')->where('sku', 'A1')->count());
    }

    public function test_plantilla_se_puede_importar(): void
    {
        foreach (['productos' => 'Código interno', 'terceros' => 'Tipo de documento'] as $recurso => $primera) {
            $r = $this->actingAs($this->owner)->get("/api/importaciones/{$recurso}/plantilla", $this->headersEmpresa($this->empresa))->assertOk();
            $this->temporales[] = $ruta = tempnam(sys_get_temp_dir(), 'pla');
            copy($r->baseResponse->getFile()->getPathname(), $ruta);
            $this->temporales[] = $r->baseResponse->getFile()->getPathname();

            $reader = new Reader;
            $reader->open($ruta);
            $hojas = [];
            foreach ($reader->getSheetIterator() as $hoja) {
                foreach ($hoja->getRowIterator() as $fila) {
                    $hojas[$hoja->getName()] ??= $fila->toArray();
                }
            }
            $reader->close();
            $this->assertSame(['Datos', 'Instrucciones'], array_keys($hojas));
            $this->assertSame($primera, $hojas['Datos'][0]);
            // Todos los títulos se reconocen: solo falla por no tener filas.
            $this->importar($recurso, new UploadedFile($ruta, 'p.xlsx', null, null, true))->assertJsonPath('errors.archivo.0', 'El archivo no tiene filas con datos.');
        }
    }
}
