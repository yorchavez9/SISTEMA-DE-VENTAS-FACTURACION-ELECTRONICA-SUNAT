import {
  BarChart3Icon,
  BoxesIcon,
  HandCoinsIcon,
  LayoutDashboardIcon,
  type LucideIcon,
  ReceiptTextIcon,
  SettingsIcon,
  ShoppingBagIcon,
  ShoppingCartIcon,
  UsersIcon,
  WalletIcon,
} from 'lucide-react'

export interface NavItem {
  titulo: string
  ruta: string
  permiso?: string | string[]
  /** Fase del plan en la que se implementa; si existe, se muestra como "próximamente". */
  fase?: string
}

export interface NavGroup {
  titulo: string
  icono: LucideIcon
  items: NavItem[]
}

/** Navegación del plan maestro §10. Los ítems sin `fase` ya están implementados. */
export const navegacion: NavGroup[] = [
  {
    titulo: 'Inicio',
    icono: LayoutDashboardIcon,
    items: [{ titulo: 'Dashboard', ruta: '/' }],
  },
  {
    titulo: 'Ventas',
    icono: ShoppingCartIcon,
    items: [
      { titulo: 'Punto de venta', ruta: '/pos', permiso: 'pos.usar', fase: 'F5' },
      { titulo: 'Comprobantes', ruta: '/ventas/comprobantes', permiso: 'ventas.ver', fase: 'F4' },
      { titulo: 'Notas de crédito/débito', ruta: '/ventas/notas', permiso: 'ventas.ver', fase: 'F6' },
      { titulo: 'Cotizaciones', ruta: '/ventas/cotizaciones', permiso: 'cotizaciones.ver', fase: 'F9' },
      { titulo: 'Notas de venta', ruta: '/ventas/notas-venta', permiso: 'cotizaciones.ver', fase: 'F9' },
      { titulo: 'Guías de remisión', ruta: '/ventas/guias', permiso: 'guias.ver', fase: 'F11' },
    ],
  },
  {
    titulo: 'Facturación SUNAT',
    icono: ReceiptTextIcon,
    items: [
      { titulo: 'Monitor', ruta: '/facturacion/monitor', permiso: 'facturacion.ver', fase: 'F4' },
      { titulo: 'Resúmenes diarios', ruta: '/facturacion/resumenes', permiso: 'facturacion.resumenes', fase: 'F4' },
      { titulo: 'Bajas y reversiones', ruta: '/facturacion/bajas', permiso: 'facturacion.bajas', fase: 'F6' },
      { titulo: 'Retenciones', ruta: '/facturacion/retenciones', permiso: 'facturacion.retenciones', fase: 'F10' },
      { titulo: 'Percepciones', ruta: '/facturacion/percepciones', permiso: 'facturacion.percepciones', fase: 'F10' },
      { titulo: 'Consultar CPE', ruta: '/facturacion/consultas', permiso: 'facturacion.consultas', fase: 'F4' },
    ],
  },
  {
    titulo: 'Compras',
    icono: ShoppingBagIcon,
    items: [
      { titulo: 'Compras', ruta: '/compras', permiso: 'compras.ver', fase: 'F8' },
      { titulo: 'Liquidaciones de compra', ruta: '/compras/liquidaciones', permiso: 'compras.ver', fase: 'F13' },
      { titulo: 'SIRE RCE', ruta: '/compras/sire', permiso: 'sire.ver', fase: 'F13' },
    ],
  },
  {
    titulo: 'Inventario',
    icono: BoxesIcon,
    items: [
      { titulo: 'Productos', ruta: '/inventario/productos', permiso: 'productos.ver', fase: 'F2' },
      { titulo: 'Stock y kardex', ruta: '/inventario/stock', permiso: 'inventario.ver', fase: 'F3' },
      { titulo: 'Ajustes y transferencias', ruta: '/inventario/movimientos', permiso: ['inventario.ajustar', 'inventario.transferir'], fase: 'F3' },
    ],
  },
  {
    titulo: 'Caja',
    icono: WalletIcon,
    items: [{ titulo: 'Turnos y movimientos', ruta: '/caja', permiso: 'caja.ver', fase: 'F5' }],
  },
  {
    titulo: 'Cuentas',
    icono: HandCoinsIcon,
    items: [
      { titulo: 'Por cobrar', ruta: '/cuentas/cobrar', permiso: 'cuentas.ver', fase: 'F7' },
      { titulo: 'Por pagar', ruta: '/cuentas/pagar', permiso: 'cuentas.ver', fase: 'F7' },
    ],
  },
  {
    titulo: 'Terceros',
    icono: UsersIcon,
    items: [{ titulo: 'Clientes y proveedores', ruta: '/terceros', permiso: 'terceros.ver', fase: 'F2' }],
  },
  {
    titulo: 'Reportes',
    icono: BarChart3Icon,
    items: [
      { titulo: 'Comerciales', ruta: '/reportes/comerciales', permiso: 'reportes.comerciales', fase: 'F12' },
      { titulo: 'Tributarios', ruta: '/reportes/tributarios', permiso: 'reportes.tributarios', fase: 'F12' },
    ],
  },
  {
    titulo: 'Configuración',
    icono: SettingsIcon,
    items: [
      { titulo: 'Empresa', ruta: '/configuracion/empresa', permiso: 'empresa.ver' },
      { titulo: 'Facturación electrónica', ruta: '/configuracion/facturacion', permiso: 'empresa.integracion' },
      { titulo: 'Sucursales y series', ruta: '/configuracion/sucursales', permiso: ['sucursales.ver', 'series.ver'] },
      { titulo: 'Usuarios', ruta: '/configuracion/usuarios', permiso: 'usuarios.ver' },
      { titulo: 'Roles y permisos', ruta: '/configuracion/roles', permiso: 'roles.ver' },
      { titulo: 'Auditoría', ruta: '/configuracion/auditoria', permiso: 'auditoria.ver' },
    ],
  },
]


/** El superadmin administra la plataforma; no tiene empresas propias. */
export const navegacionPlataforma: NavGroup[] = [
  { titulo: 'Plataforma', icono: LayoutDashboardIcon, items: [{ titulo: 'Clientes y planes', ruta: '/plataforma' }] },
]
