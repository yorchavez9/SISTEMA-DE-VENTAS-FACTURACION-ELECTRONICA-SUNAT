<?php

/*
| Catálogo de permisos del sistema: "modulo.accion".
| Los permisos son globales; los roles son por empresa (Spatie teams = empresa_id).
| Tras modificar este archivo: php artisan permisos:sincronizar
*/

return [

    'modulos' => [
        'dashboard' => ['label' => 'Dashboard', 'acciones' => ['ver' => 'Ver indicadores']],
        'empresa' => ['label' => 'Empresa', 'acciones' => [
            'ver' => 'Ver datos', 'editar' => 'Editar datos', 'integracion' => 'Configurar facturación electrónica (SUNAT/API)',
        ]],
        'sucursales' => ['label' => 'Sucursales, almacenes y cajas', 'acciones' => [
            'ver' => 'Ver', 'crear' => 'Crear', 'editar' => 'Editar', 'eliminar' => 'Eliminar',
        ]],
        'series' => ['label' => 'Series', 'acciones' => ['ver' => 'Ver', 'gestionar' => 'Gestionar']],
        'usuarios' => ['label' => 'Usuarios', 'acciones' => [
            'ver' => 'Ver', 'crear' => 'Crear', 'editar' => 'Editar', 'eliminar' => 'Quitar acceso',
        ]],
        'roles' => ['label' => 'Roles y permisos', 'acciones' => [
            'ver' => 'Ver', 'crear' => 'Crear', 'editar' => 'Editar', 'eliminar' => 'Eliminar',
        ]],
        'terceros' => ['label' => 'Clientes y proveedores', 'acciones' => [
            'ver' => 'Ver', 'crear' => 'Crear', 'editar' => 'Editar', 'eliminar' => 'Eliminar',
        ]],
        'productos' => ['label' => 'Productos y servicios', 'acciones' => [
            'ver' => 'Ver', 'crear' => 'Crear', 'editar' => 'Editar', 'eliminar' => 'Eliminar', 'ver_costos' => 'Ver costos',
        ]],
        'inventario' => ['label' => 'Inventario y kardex', 'acciones' => [
            'ver' => 'Ver stock y kardex', 'ajustar' => 'Ajustes de inventario', 'transferir' => 'Transferencias',
            'inventario_fisico' => 'Inventario físico',
        ]],
        'compras' => ['label' => 'Compras', 'acciones' => [
            'ver' => 'Ver', 'crear' => 'Registrar', 'anular' => 'Anular', 'ordenes' => 'Órdenes de compra',
        ]],
        'ventas' => ['label' => 'Ventas y comprobantes', 'acciones' => [
            'ver' => 'Ver', 'crear' => 'Emitir', 'anular' => 'Anular', 'corregir' => 'Corregir rechazados',
            'descuento_extra' => 'Descuento sobre el máximo', 'override_credito' => 'Vender sobre límite de crédito',
        ]],
        'pos' => ['label' => 'Punto de venta', 'acciones' => ['usar' => 'Usar POS']],
        'cotizaciones' => ['label' => 'Cotizaciones y notas de venta', 'acciones' => [
            'ver' => 'Ver', 'crear' => 'Crear', 'editar' => 'Editar cotizaciones', 'anular' => 'Descartar cotizaciones',
        ]],
        'facturacion' => ['label' => 'Facturación electrónica', 'acciones' => [
            'ver' => 'Monitor SUNAT', 'enviar' => 'Enviar/reenviar', 'resumenes' => 'Resúmenes diarios',
            'bajas' => 'Comunicaciones de baja', 'retenciones' => 'Retenciones', 'percepciones' => 'Percepciones',
            'consultas' => 'Consultar CPE/CDR',
        ]],
        'guias' => ['label' => 'Guías de remisión', 'acciones' => ['ver' => 'Ver', 'crear' => 'Emitir', 'anular' => 'Anular']],
        'caja' => ['label' => 'Caja', 'acciones' => [
            'ver' => 'Ver', 'abrir' => 'Abrir turno', 'cerrar' => 'Cerrar turno', 'cerrar_ajeno' => 'Cerrar turnos de otros usuarios', 'movimientos' => 'Ingresos y egresos', 'cuentas_bancarias' => 'Cuentas bancarias',
        ]],
        'cuentas' => ['label' => 'Cuentas por cobrar y pagar', 'acciones' => [
            'ver' => 'Ver', 'cobrar' => 'Registrar cobros', 'pagar' => 'Registrar pagos',
        ]],
        'reportes' => ['label' => 'Reportes', 'acciones' => ['comerciales' => 'Comerciales', 'tributarios' => 'Tributarios']],
        'sire' => ['label' => 'SIRE', 'acciones' => ['ver' => 'Ver', 'gestionar' => 'Gestionar']],
        'configuracion' => ['label' => 'Configuración', 'acciones' => ['ver' => 'Ver', 'editar' => 'Editar']],
        'auditoria' => ['label' => 'Auditoría', 'acciones' => ['ver' => 'Ver auditoría y logs de integración']],
    ],

    // Módulos que un plan SaaS puede incluir o no. El resto (ventas, caja, inventario, configuración...) va en todos los planes.
    'modulos_opcionales' => ['pos', 'cotizaciones', 'compras', 'guias', 'cuentas', 'reportes', 'sire'],

    // Rol con acceso total (Gate::before). No editable ni eliminable.
    'rol_administrador' => 'Administrador',

    // Roles creados en cada empresa nueva. '*' = todos los permisos.
    'roles_base' => [
        'Administrador' => '*',
        'Vendedor' => [
            'dashboard.ver', 'terceros.ver', 'terceros.crear', 'productos.ver', 'inventario.ver',
            'ventas.ver', 'ventas.crear', 'pos.usar', 'cotizaciones.ver', 'cotizaciones.crear',
            'cotizaciones.editar', 'guias.ver', 'cuentas.ver',
        ],
        'Cajero' => [
            'dashboard.ver', 'terceros.ver', 'terceros.crear', 'productos.ver', 'ventas.ver', 'ventas.crear',
            'pos.usar', 'caja.ver', 'caja.abrir', 'caja.cerrar', 'caja.movimientos', 'cuentas.ver', 'cuentas.cobrar',
        ],
        'Almacenero' => [
            'productos.ver', 'productos.crear', 'productos.editar', 'inventario.ver', 'inventario.ajustar',
            'inventario.transferir', 'inventario.inventario_fisico', 'compras.ver', 'guias.ver', 'guias.crear',
        ],
        'Contador' => [
            'dashboard.ver', 'empresa.ver', 'series.ver', 'terceros.ver', 'productos.ver', 'productos.ver_costos',
            'inventario.ver', 'compras.ver', 'ventas.ver', 'facturacion.ver', 'facturacion.consultas',
            'caja.ver', 'cuentas.ver', 'reportes.comerciales', 'reportes.tributarios', 'sire.ver', 'sire.gestionar',
            'auditoria.ver',
        ],
    ],
];
