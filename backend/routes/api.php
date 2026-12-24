<?php

use App\Modules\Auditoria\Http\Controllers\AuditoriaController;
use App\Modules\Auth\Http\Controllers\AuthController;
use App\Modules\Auth\Http\Controllers\CuentaUsuarioController;
use App\Modules\Auth\Http\Controllers\DosPasosController;
use App\Modules\Auth\Http\Controllers\InstalacionController;
use App\Modules\Caja\Http\Controllers\CuentaBancariaController;
use App\Modules\Caja\Http\Controllers\TurnoController;
use App\Modules\Catalogo\Http\Controllers\ClasificacionController;
use App\Modules\Catalogo\Http\Controllers\ProductoController;
use App\Modules\Catalogo\Http\Controllers\ProductoSunatController;
use App\Modules\Catalogo\Http\Controllers\UbigeoController;
use App\Modules\Compras\Http\Controllers\CompraController;
use App\Modules\Compras\Http\Controllers\LiquidacionController;
use App\Modules\Compras\Http\Controllers\OrdenCompraController;
use App\Modules\Cuentas\Http\Controllers\CobrarController;
use App\Modules\Cuentas\Http\Controllers\PagarController;
use App\Modules\Cuentas\Http\Controllers\ReversionController;
use App\Modules\Empresas\Http\Controllers\ConsultaTokenController;
use App\Modules\Empresas\Http\Controllers\EmpresaController;
use App\Modules\Empresas\Http\Controllers\IntegracionController;
use App\Modules\Empresas\Http\Controllers\TipoCambioController;
use App\Modules\Guias\Http\Controllers\GuiaController;
use App\Modules\Importacion\Http\Controllers\ImportacionController;
use App\Modules\Inventario\Http\Controllers\InventarioController;
use App\Modules\Inventario\Http\Controllers\OperacionController;
use App\Modules\Organizacion\Http\Controllers\AlmacenController;
use App\Modules\Organizacion\Http\Controllers\CajaController;
use App\Modules\Organizacion\Http\Controllers\SerieController;
use App\Modules\Organizacion\Http\Controllers\SucursalController;
use App\Modules\Reportes\Http\Controllers\AlertasController;
use App\Modules\Reportes\Http\Controllers\DashboardController;
use App\Modules\Reportes\Http\Controllers\ReporteAlmacenController;
use App\Modules\Reportes\Http\Controllers\ReporteKardexController;
use App\Modules\Reportes\Http\Controllers\ReporteTributarioController;
use App\Modules\Reportes\Http\Controllers\ReporteVentasController;
use App\Modules\Saas\Http\Controllers\CuentaController;
use App\Modules\Saas\Http\Controllers\PlataformaController;
use App\Modules\Saas\Http\Controllers\RegistroController;
use App\Modules\Seguridad\Http\Controllers\PermisoController;
use App\Modules\Seguridad\Http\Controllers\RolController;
use App\Modules\Seguridad\Http\Controllers\UsuarioController;
use App\Modules\Sire\Http\Controllers\SireController;
use App\Modules\Terceros\Http\Controllers\TerceroController;
use App\Modules\Ventas\Http\Controllers\BajaController;
use App\Modules\Ventas\Http\Controllers\ComprobanteController;
use App\Modules\Ventas\Http\Controllers\ConsultaCpeController;
use App\Modules\Ventas\Http\Controllers\CotizacionController;
use App\Modules\Ventas\Http\Controllers\MonitorController;
use App\Modules\Ventas\Http\Controllers\NotaCreditoController;
use App\Modules\Ventas\Http\Controllers\NotaDebitoController;
use App\Modules\Ventas\Http\Controllers\ResumenController;
use Illuminate\Support\Facades\Route;

/*
| API interna del sistema (prefijo /api). Autenticación: Sanctum SPA (cookie de sesión).
| Contexto de empresa: cabecera X-Empresa-Id (middleware "empresa").
*/

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('dos-pasos', [DosPasosController::class, 'verificar'])->middleware('throttle:login');

    Route::get('verificar-correo/{id}/{hash}', [CuentaUsuarioController::class, 'verificarCorreo'])
        ->middleware(['signed:relative', 'throttle:login'])->whereNumber('id')->name('correo.verificar');
    Route::post('olvide', [CuentaUsuarioController::class, 'olvide'])->middleware('throttle:correo');
    Route::post('restablecer', [CuentaUsuarioController::class, 'restablecer'])->middleware('throttle:login');

    // Sin 'activo': siempre se puede volver a la plataforma.
    Route::post('impersonacion/terminar', [AuthController::class, 'terminarImpersonacion'])->middleware('auth:sanctum');

    Route::middleware(['auth:sanctum', 'activo'])->group(function () {
        Route::post('reenviar-verificacion', [CuentaUsuarioController::class, 'reenviarVerificacion'])->middleware('throttle:correo');
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::post('empresa-activa', [AuthController::class, 'cambiarEmpresa']);
        Route::controller(DosPasosController::class)->prefix('dos-pasos')->middleware('throttle:dos-pasos')->group(function () {
            Route::get('/', 'estado');
            Route::post('activar', 'activar');
            Route::post('confirmar', 'confirmar');
            Route::post('codigos', 'codigos');
            Route::post('desactivar', 'desactivar');
        });
    });
});

// Fotos de productos: URL firmada (la genera el servidor), sin sesión, para <img> con caché
Route::get('media/productos/{empresa}/{archivo}', [ProductoController::class, 'imagen'])->name('productos.imagen')
    ->middleware('signed:relative')->where(['empresa' => '[0-9a-f-]{36}', 'archivo' => '[A-Za-z0-9]{40}\.webp']);

// Primer arranque: crear el superadmin (solo mientras no exista ninguno)
Route::get('instalacion', [InstalacionController::class, 'estado']);
Route::post('instalacion/superadmin', [InstalacionController::class, 'superadmin'])->middleware('throttle:registro');

// Registro público
Route::get('saas/planes', [RegistroController::class, 'planes']);
Route::post('saas/registro', [RegistroController::class, 'registrar'])->middleware('throttle:registro');

// Mi cuenta (propietario)
Route::middleware(['auth:sanctum', 'activo', 'vigente'])->group(function () {
    Route::get('cuenta', [CuentaController::class, 'show']);
    Route::post('cuenta/empresas', [CuentaController::class, 'crearEmpresa']);
    Route::patch('cuenta/empresas/{id}/estado', [CuentaController::class, 'estadoEmpresa'])->whereNumber('id');
    Route::delete('cuenta/empresas/{id}', [CuentaController::class, 'eliminarEmpresa'])->whereNumber('id');
});

// Plataforma (superadmin)
Route::prefix('admin')->middleware(['auth:sanctum', 'activo', 'superadmin'])->controller(PlataformaController::class)->group(function () {
    Route::get('metricas', 'metricas');
    Route::get('cuentas', 'cuentas');
    Route::get('cuentas/{id}', 'cuenta')->whereNumber('id');
    Route::put('cuentas/{id}', 'actualizarCuenta')->whereNumber('id');
    Route::patch('cuentas/{id}/vigencia', 'vigencia')->whereNumber('id');
    Route::post('cuentas/{id}/pagos', 'registrarPago')->whereNumber('id')->middleware('idempotente');
    Route::delete('cuentas/{id}/pagos/{pago}', 'eliminarPago')->whereNumber(['id', 'pago']);
    Route::get('modulos', 'modulos');
    Route::patch('cuentas/{id}/suspension', 'suspender')->whereNumber('id');
    Route::post('cuentas/{id}/suscripcion', 'suscribir')->whereNumber('id');
    Route::post('cuentas/{id}/impersonar', 'impersonar')->whereNumber('id');
    Route::post('cuentas/{id}/dos-pasos/quitar', 'quitarDosPasos')->whereNumber('id')->middleware('throttle:login');
    Route::get('planes', 'planes');
    Route::post('planes', 'guardarPlan');
    Route::put('planes/{id}', 'guardarPlan')->whereNumber('id');
    Route::get('tasas', 'tasas');
    Route::post('tasas', 'guardarTasa');
    Route::put('tasas/{id}', 'guardarTasa')->whereNumber('id');
});

Route::middleware(['auth:sanctum', 'activo', 'vigente', 'empresa'])->group(function () {
    // Seguridad
    Route::get('permisos', [PermisoController::class, 'index'])->middleware('can:roles.ver');

    Route::get('roles', [RolController::class, 'index'])->middleware('can:roles.ver');
    Route::get('roles/{rol}', [RolController::class, 'show'])->middleware('can:roles.ver')->whereNumber('rol');
    Route::post('roles', [RolController::class, 'store'])->middleware('can:roles.crear');
    Route::put('roles/{rol}', [RolController::class, 'update'])->middleware('can:roles.editar')->whereNumber('rol');
    Route::delete('roles/{rol}', [RolController::class, 'destroy'])->middleware('can:roles.eliminar')->whereNumber('rol');

    Route::get('usuarios', [UsuarioController::class, 'index'])->middleware('can:usuarios.ver');
    Route::get('usuarios/{usuario}', [UsuarioController::class, 'show'])->middleware('can:usuarios.ver')->whereNumber('usuario');
    Route::post('usuarios', [UsuarioController::class, 'store'])->middleware(['can:usuarios.crear', 'idempotente:opcional']);
    Route::get('usuarios/disponibles', [UsuarioController::class, 'disponibles'])->middleware('can:usuarios.crear');
    Route::post('usuarios/acceso', [UsuarioController::class, 'darAcceso'])->middleware('can:usuarios.crear');
    Route::put('usuarios/{usuario}', [UsuarioController::class, 'update'])->middleware('can:usuarios.editar')->whereNumber('usuario');
    Route::post('usuarios/{usuario}/dos-pasos/quitar', [UsuarioController::class, 'quitarDosPasos'])->middleware(['can:usuarios.editar', 'throttle:login'])->whereNumber('usuario');
    Route::delete('usuarios/{usuario}', [UsuarioController::class, 'destroy'])->middleware('can:usuarios.eliminar')->whereNumber('usuario');

    // Empresa y facturación electrónica
    Route::get('empresa', [EmpresaController::class, 'show'])->middleware('can:empresa.ver');
    Route::put('empresa', [EmpresaController::class, 'update'])->middleware('can:empresa.editar');
    Route::put('empresa/datos-pago', [EmpresaController::class, 'datosPago'])->middleware('can:empresa.editar');
    Route::get('empresa/tipos-cambio', [TipoCambioController::class, 'index'])->middleware('can:empresa.ver');
    Route::post('empresa/tipos-cambio', [TipoCambioController::class, 'store'])->middleware('can:empresa.editar');
    Route::get('empresa/logo', [EmpresaController::class, 'logo']);
    Route::post('empresa/logo', [EmpresaController::class, 'subirLogo'])->middleware('can:empresa.editar');
    Route::get('empresa/icono', [EmpresaController::class, 'icono']);
    Route::post('empresa/icono', [EmpresaController::class, 'subirIcono'])->middleware('can:empresa.editar');
    Route::delete('empresa/icono', [EmpresaController::class, 'eliminarIcono'])->middleware('can:empresa.editar');

    Route::prefix('empresa/integracion')->middleware('can:empresa.integracion')->controller(IntegracionController::class)->group(function () {
        Route::get('/', 'show');
        // Llaman a la API externa: límite propio para no agotar el suyo.
        Route::middleware('throttle:integracion')->group(function () {
            Route::put('/', 'conectar');
            Route::post('probar', 'probar');
            Route::get('suscripcion', 'suscripcion');
            Route::post('registrar', 'registrar');
            Route::put('sunat', 'sunat');
            Route::put('sol', 'sol');
            Route::put('webhook', 'webhook');
            Route::get('perfil-api', 'perfilApi');
            Route::put('regimen', 'regimen');
            Route::post('certificado', 'certificado');
            Route::post('credenciales/regenerar', 'regenerar');
            Route::post('credenciales/recuperar', 'solicitarRecuperacion');
            Route::post('credenciales/recuperar/verificar', 'verificarRecuperacion');
        });
    });

    Route::prefix('empresa/consulta-token')->middleware('can:empresa.integracion')->controller(ConsultaTokenController::class)->group(function () {
        Route::get('/', 'show');
        Route::put('/', 'update')->middleware('throttle:integracion');
        Route::delete('/', 'destroy');
    });

    // Clientes y proveedores
    Route::controller(TerceroController::class)->prefix('terceros')->group(function () {
        Route::get('/', 'index')->middleware('can:terceros.ver');
        Route::get('consulta-documento', 'consultar')->middleware('throttle:consulta'); // permiso: crear o editar
        Route::post('/', 'store')->middleware('can:terceros.crear');
        Route::put('{id}', 'update')->middleware('can:terceros.editar')->whereNumber('id');
        Route::delete('{id}', 'destroy')->middleware('can:terceros.eliminar')->whereNumber('id');
    });

    // Importación desde Excel (permisos del módulo importado, en el controlador)
    Route::controller(ImportacionController::class)->prefix('importaciones/{recurso}')->middleware('throttle:importacion')
        ->whereIn('recurso', array_keys(ImportacionController::IMPORTADORES))->group(function () {
            Route::get('plantilla', 'plantilla');
            Route::post('/', 'importar');
        });

    // Productos y precios
    Route::controller(ProductoController::class)->prefix('productos')->group(function () {
        Route::get('/', 'index')->middleware('can:productos.ver');
        Route::get('opciones', 'opciones')->middleware('can:productos.ver');
        Route::post('/', 'store')->middleware('can:productos.crear');
        Route::put('{id}', 'update')->middleware('can:productos.editar')->whereNumber('id');
        Route::delete('{id}', 'destroy')->middleware('can:productos.eliminar')->whereNumber('id');
        Route::post('{id}/imagen', 'subirImagen')->middleware('can:productos.editar')->whereNumber('id');
        Route::delete('{id}/imagen', 'quitarImagen')->middleware('can:productos.editar')->whereNumber('id');
    });
    // Llama a la API de facturación (con caché)
    Route::controller(ProductoSunatController::class)->prefix('catalogos/producto-sunat')
        ->middleware(['can:productos.ver', 'throttle:catalogo'])->group(function () {
            Route::get('/', 'index');
            Route::get('{codigo}', 'show')->where('codigo', '[0-9]{8}');
        });
    Route::controller(UbigeoController::class)->prefix('catalogos/ubigeo')->middleware('throttle:catalogo')->group(function () {
        Route::get('regiones', 'regiones');
        Route::get('regiones/{region}/provincias', 'provincias')->where('region', '[0-9]{2}');
        Route::get('provincias/{provincia}/distritos', 'distritos')->where('provincia', '[0-9]{4}');
    });
    Route::controller(ClasificacionController::class)->prefix('{recurso}')
        ->whereIn('recurso', array_keys(ClasificacionController::MODELOS))->group(function () {
            Route::get('/', 'index')->middleware('can:productos.ver');
            Route::post('/', 'store')->middleware('can:productos.crear');
            Route::put('{id}', 'update')->middleware('can:productos.editar')->whereNumber('id');
            Route::delete('{id}', 'destroy')->middleware('can:productos.eliminar')->whereNumber('id');
        });

    // Inventario
    Route::prefix('inventario')->middleware('can:inventario.ver')->group(function () {
        Route::get('almacenes', [InventarioController::class, 'almacenes']);
        Route::get('stocks', [InventarioController::class, 'stocks']);
        Route::get('kardex', [InventarioController::class, 'kardex']);
        Route::get('operaciones', [OperacionController::class, 'index']);
        Route::get('operaciones/{id}', [OperacionController::class, 'show'])->whereNumber('id');
        Route::post('operaciones', [OperacionController::class, 'store'])->middleware('idempotente'); // permiso según el tipo
    });

    // Caja
    Route::controller(CuentaBancariaController::class)->prefix('caja/cuentas-bancarias')->group(function () {
        Route::middleware('can:caja.ver')->group(function () {
            Route::get('/', 'index');
            Route::get('{id}/movimientos', 'movimientos')->whereNumber('id');
        });
        Route::middleware('can:caja.cuentas_bancarias')->group(function () {
            Route::post('/', 'store');
            Route::put('{id}', 'update')->whereNumber('id');
            Route::delete('{id}', 'destroy')->whereNumber('id');
        });
    });
    Route::controller(TurnoController::class)->prefix('caja')->group(function () {
        Route::middleware('can:caja.ver')->group(function () {
            Route::get('actual', 'actual');
            Route::get('turnos', 'index');
            Route::get('turnos/{id}', 'show')->whereNumber('id');
            Route::get('turnos/{id}/movimientos', 'movimientos')->whereNumber('id');
        });
        Route::post('turnos', 'abrir')->middleware('can:caja.abrir');
        Route::post('turnos/{id}/cerrar', 'cerrar')->middleware('can:caja.cerrar')->whereNumber('id');
        Route::post('movimientos', 'registrar')->middleware(['can:caja.movimientos', 'idempotente']);
    });

    // Compras y cuentas por pagar
    Route::controller(OrdenCompraController::class)->prefix('compras/ordenes')->middleware('can:compras.ordenes')->group(function () {
        Route::get('/', 'index');
        Route::get('{id}', 'show')->whereNumber('id');
        Route::post('/', 'store')->middleware('idempotente');
        Route::put('{id}', 'update')->whereNumber('id');
        Route::post('{id}/anular', 'anular')->whereNumber('id');
    });
    Route::controller(LiquidacionController::class)->prefix('compras/liquidaciones')->group(function () {
        Route::get('/', 'index')->middleware('can:compras.ver');
        Route::middleware('can:compras.crear')->group(function () {
            Route::get('opciones', 'opciones');
            Route::post('/', 'store')->middleware(['idempotente', 'throttle:integracion']);
            Route::post('{id}/reintentar', 'reintentar')->whereNumber('id')->middleware('throttle:integracion');
        });
        Route::get('{id}', 'show')->whereNumber('id')->middleware('can:compras.ver');
        Route::get('{id}/{archivo}', 'archivo')->whereNumber('id')->whereIn('archivo', ['pdf', 'xml', 'cdr'])->middleware(['can:compras.ver', 'throttle:consulta']);
        Route::post('{id}/descartar', 'descartar')->whereNumber('id')->middleware('can:compras.anular');
        Route::post('{id}/pagar', 'pagar')->whereNumber('id')->middleware(['can:cuentas.pagar', 'idempotente']);
        Route::post('{id}/revertir', 'revertir')->whereNumber('id')->middleware(['can:compras.anular', 'throttle:integracion']);
        Route::get('retenciones', 'retenciones')->middleware(['can:reportes.tributarios', 'throttle:consulta']);
    });
    Route::controller(CompraController::class)->prefix('compras')->group(function () {
        Route::get('/', 'index')->middleware('can:compras.ver');
        Route::middleware('can:compras.crear')->group(function () {
            Route::get('opciones', 'opciones');
            Route::get('productos', 'productos');
            Route::post('/', 'store')->middleware('idempotente');
        });
        Route::get('{id}', 'show')->whereNumber('id'); // compras.ver o cuentas.ver
        Route::post('{id}/anular', 'anular')->whereNumber('id')->middleware('can:compras.anular');
    });
    Route::controller(PagarController::class)->prefix('cuentas/pagar')->group(function () {
        Route::get('/', 'index')->middleware('can:cuentas.ver');
        Route::get('resumen', 'resumen')->middleware('can:cuentas.ver');
        Route::post('{id}/pagos', 'pagar')->whereNumber('id')->middleware(['can:cuentas.pagar', 'idempotente']);
        Route::post('pagos', 'pagarVarias')->middleware(['can:cuentas.pagar', 'idempotente']);
        Route::post('retenciones/{id}/reintentar', 'reintentar')->whereNumber('id')->middleware(['can:cuentas.pagar', 'throttle:integracion']);
        Route::get('retenciones', 'retenciones')->middleware('can:facturacion.retenciones');
        Route::post('retenciones/{id}/revertir', [ReversionController::class, 'retencion'])->whereNumber('id')->middleware(['can:facturacion.retenciones', 'throttle:integracion']);
        Route::get('retenciones/{id}/{archivo}', 'archivo')->whereNumber('id')->whereIn('archivo', ['pdf', 'xml', 'cdr'])->middleware('throttle:integracion'); // cuentas.ver o facturacion.retenciones
    });

    // Cuentas por cobrar
    Route::controller(CobrarController::class)->prefix('cuentas/cobrar')->group(function () {
        Route::middleware('can:cuentas.ver')->group(function () {
            Route::get('/', 'index');
            Route::get('resumen', 'resumen');
            Route::get('estado/{terceroId}', 'estado')->whereNumber('terceroId');
            Route::get('{id}', 'show')->whereNumber('id');
        });
        Route::post('{id}/cobros', 'cobrar')->whereNumber('id')->middleware(['can:cuentas.cobrar', 'idempotente']);
        Route::get('percepciones', 'percepciones')->middleware('can:facturacion.percepciones');
        Route::post('percepciones/{id}/revertir', [ReversionController::class, 'percepcion'])->whereNumber('id')->middleware(['can:facturacion.percepciones', 'throttle:integracion']);
        Route::post('percepciones/{id}/devolver', [ReversionController::class, 'devolverPercepcion'])->whereNumber('id')->middleware(['can:cuentas.cobrar', 'idempotente']);
        Route::post('percepciones/{id}/reintentar', 'reintentarPercepcion')->whereNumber('id')->middleware(['can:cuentas.cobrar', 'throttle:integracion']);
        Route::get('percepciones/{id}/{archivo}', 'archivoPercepcion')->whereNumber('id')->whereIn('archivo', ['pdf', 'xml', 'cdr'])->middleware('throttle:integracion'); // cuentas.ver o facturacion.percepciones
    });

    // Cotizaciones
    // Guías de remisión remitente (tipo 09)
    Route::get('ventas/guias', [GuiaController::class, 'disponibles'])->middleware('can:ventas.crear'); // para declararlas en la factura
    Route::controller(GuiaController::class)->prefix('guias')->group(function () {
        Route::middleware('can:guias.ver')->group(function () {
            Route::get('/', 'index');
            Route::get('{id}', 'show')->whereNumber('id'); // consulta el ticket como mucho cada 5 s
            Route::get('{id}/{archivo}', 'archivo')->whereNumber('id')->whereIn('archivo', ['pdf', 'xml', 'cdr'])->middleware('throttle:integracion');
        });
        Route::middleware('can:guias.crear')->group(function () {
            Route::get('opciones', 'opciones');
            Route::get('venta/{id}', 'venta')->whereNumber('id');
            Route::get('transferencia/{id}', 'transferencia')->whereNumber('id');
            Route::post('/', 'store')->middleware('idempotente');
            Route::put('{id}', 'update')->whereNumber('id')->middleware('throttle:integracion');
            Route::post('{id}/reintentar', 'reintentar')->whereNumber('id')->middleware('throttle:integracion');
        });
        Route::post('{id}/descartar', 'descartar')->whereNumber('id')->middleware('can:guias.anular');
    });

    Route::controller(CotizacionController::class)->prefix('cotizaciones')->group(function () {
        Route::get('/', 'index')->middleware('can:cotizaciones.ver');
        Route::middleware('can:cotizaciones.ver')->group(function () {
            Route::get('opciones', 'opciones');
            Route::post('calcular', 'calcular');
            Route::get('productos', [ComprobanteController::class, 'productos']);
        });
        Route::post('/', 'store')->middleware(['can:cotizaciones.crear', 'idempotente']);
        Route::get('{id}', 'show')->whereNumber('id'); // cotizaciones.ver o ventas.crear
        Route::put('{id}', 'update')->whereNumber('id')->middleware('can:cotizaciones.editar');
        Route::patch('{id}/estado', 'estado')->whereNumber('id'); // permiso según el estado
        Route::post('{id}/registrar', 'registrar')->whereNumber('id')->middleware(['can:cotizaciones.editar', 'throttle:integracion']);
        Route::get('{id}/pdf', 'pdf')->whereNumber('id')->middleware('throttle:consulta'); // cotizaciones.ver o ventas.crear
    });

    // Ventas
    Route::controller(ComprobanteController::class)->prefix('ventas')->group(function () {
        Route::middleware('can:ventas.crear')->group(function () {
            Route::get('opciones', 'opciones');
            Route::get('productos', 'productos');
            Route::get('categorias', 'categorias');
            Route::get('anticipos', 'anticipos');
            Route::post('calcular', 'calcular');
            Route::post('comprobantes', 'store')->middleware('idempotente');
            Route::post('notas-venta', 'notaVenta')->middleware(['can:cotizaciones.crear', 'idempotente']);
            Route::post('notas-venta/{id}/convertir', 'convertir')->whereNumber('id');
        });
        Route::get('comprobantes', 'index')->middleware('can:ventas.ver');
        Route::get('notas-venta/{id}/pdf', 'pdfNotaVenta')->whereNumber('id')->middleware(['can:ventas.ver', 'throttle:consulta']);
        Route::post('notas-venta/{id}/registrar', 'registrarNotaVenta')->whereNumber('id')->middleware(['can:cotizaciones.crear', 'throttle:integracion']);
        Route::prefix('comprobantes/{id}')->whereNumber('id')->group(function () {
            Route::get('/', 'show')->middleware('can:ventas.ver');
            Route::get('{archivo}', 'archivo')->middleware(['can:ventas.ver', 'throttle:consulta'])->whereIn('archivo', ['pdf', 'xml', 'cdr']);
            Route::post('correo', 'enviarCorreo')->middleware(['can:ventas.ver', 'throttle:correo']);
            Route::put('/', 'corregir')->middleware('can:ventas.corregir');
            Route::post('enviar', 'enviar')->middleware(['can:facturacion.enviar', 'throttle:integracion']);
            Route::post('anular', 'anular')->middleware('can:ventas.anular');
            Route::post('devolver', 'devolver')->middleware('can:ventas.anular');
            Route::get('nota-credito', [NotaCreditoController::class, 'opciones'])->middleware('can:ventas.anular');
            Route::post('nota-credito', [NotaCreditoController::class, 'store'])->middleware(['can:ventas.anular', 'idempotente']);
            Route::get('nota-debito', [NotaDebitoController::class, 'opciones'])->middleware('can:ventas.crear');
            Route::post('nota-debito', [NotaDebitoController::class, 'store'])->middleware(['can:ventas.crear', 'idempotente']);
            Route::post('baja', [BajaController::class, 'store'])->middleware(['can:facturacion.bajas', 'throttle:integracion']);
        });
    });

    Route::controller(MonitorController::class)->prefix('facturacion/monitor')->group(function () {
        Route::get('/', 'index')->middleware('can:facturacion.ver');
        Route::get('api', 'api')->middleware('can:facturacion.ver');
        Route::post('reenviar', 'reenviar')->middleware(['can:facturacion.enviar', 'throttle:integracion']);
    });
    Route::controller(ConsultaCpeController::class)->prefix('facturacion/consultas')->middleware(['can:facturacion.consultas', 'throttle:integracion'])->group(function () {
        Route::get('cpe', 'estado');
        Route::post('cdr', 'cdr');
    });
    Route::controller(BajaController::class)->prefix('facturacion/bajas')->middleware('can:facturacion.bajas')->group(function () {
        Route::get('/', 'index');
        Route::post('{id}/consultar', 'consultar')->whereNumber('id')->middleware('throttle:integracion');
        Route::get('{id}/{archivo}', 'archivo')->whereNumber('id')->whereIn('archivo', ['xml', 'cdr'])->middleware('throttle:consulta');
    });
    Route::controller(ResumenController::class)->prefix('facturacion/resumenes')->middleware('can:facturacion.resumenes')->group(function () {
        Route::get('/', 'index');
        Route::get('pendientes', 'pendientes');
        Route::post('/', 'store')->middleware('throttle:integracion');
        Route::get('{id}', 'show')->whereNumber('id');
        Route::post('{id}/consultar', 'consultar')->whereNumber('id')->middleware('throttle:integracion');
        Route::get('{id}/{archivo}', 'archivo')->whereNumber('id')->whereIn('archivo', ['xml', 'cdr'])->middleware('throttle:consulta');
    });

    // Panel y reportes
    Route::get('dashboard', DashboardController::class)->middleware('can:dashboard.ver');
    // Sin permiso propio: cada alerta se filtra por el permiso de su módulo.
    Route::get('alertas', AlertasController::class);
    Route::controller(ReporteVentasController::class)->prefix('reportes/ventas')->middleware('can:reportes.comerciales')->group(function () {
        Route::get('/', 'index');
        Route::get('excel', 'excel');
    });
    Route::controller(ReporteTributarioController::class)->prefix('reportes/sunat')->middleware(['can:reportes.tributarios', 'throttle:integracion'])->group(function () {
        Route::get('registro-ventas/excel', 'registroVentasExcel');
        Route::get('exportar-zip', 'exportarZip');
        Route::get('{reporte}', 'show');
    });
    // Libro tributario desde el kardex: exige ver costos.
    Route::controller(ReporteKardexController::class)->prefix('reportes/kardex-sunat')->middleware(['can:reportes.tributarios', 'can:productos.ver_costos'])->group(function () {
        Route::get('/', 'index');
        Route::get('excel', 'excel');
    });
    Route::controller(ReporteAlmacenController::class)->prefix('reportes')->middleware('can:reportes.comerciales')->group(function () {
        Route::get('compras', 'compras')->middleware('can:compras.ver');
        Route::get('compras/excel', 'comprasExcel')->middleware('can:compras.ver');
        Route::get('caja', 'caja')->middleware('can:caja.ver');
        Route::get('caja/excel', 'cajaExcel')->middleware('can:caja.ver');
        Route::get('inventario', 'inventario')->middleware('can:productos.ver_costos');
        Route::get('inventario/excel', 'inventarioExcel')->middleware('can:productos.ver_costos');
    });

    // Organización
    foreach (['sucursales' => SucursalController::class, 'almacenes' => AlmacenController::class, 'cajas' => CajaController::class] as $ruta => $controlador) {
        Route::get($ruta, [$controlador, 'index'])->middleware('can:sucursales.ver');
        Route::post($ruta, [$controlador, 'store'])->middleware('can:sucursales.crear');
        Route::put($ruta.'/{id}', [$controlador, 'update'])->middleware('can:sucursales.editar')->whereNumber('id');
        Route::delete($ruta.'/{id}', [$controlador, 'destroy'])->middleware('can:sucursales.eliminar')->whereNumber('id');
    }
    Route::get('series', [SerieController::class, 'index'])->middleware('can:series.ver');
    Route::middleware('can:series.gestionar')->group(function () {
        Route::post('series', [SerieController::class, 'store']);
        Route::post('series/por-defecto', [SerieController::class, 'porDefecto']);
        Route::post('series/sincronizar', [SerieController::class, 'sincronizar'])->middleware('throttle:integracion');
        Route::patch('series/{id}/estado', [SerieController::class, 'cambiarEstado'])->whereNumber('id');
        Route::delete('series/{id}', [SerieController::class, 'destroy'])->whereNumber('id');
    });

    // Auditoría
    Route::controller(SireController::class)->prefix('sire')->middleware('throttle:integracion')->group(function () {
        Route::get('/', 'estado')->middleware('can:sire.ver');
        Route::post('activar', 'activar')->middleware('can:sire.gestionar');
        Route::post('desactivar', 'desactivar')->middleware('can:sire.gestionar');
    });
    Route::get('auditoria', [AuditoriaController::class, 'actividades'])->middleware('can:auditoria.ver');
    Route::get('integracion/logs', [AuditoriaController::class, 'integracionLogs'])->middleware('can:auditoria.ver');
});
