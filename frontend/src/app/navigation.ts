import {
  BarChart3Icon,
  BoxesIcon,
  Building2Icon,
  FileTextIcon,
  HandCoinsIcon,
  LayoutDashboardIcon,
  type LucideIcon,
  MonitorSmartphoneIcon,
  ReceiptTextIcon,
  SettingsIcon,
  ShoppingBagIcon,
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

/** Un enlace directo (con `ruta`) o un menú desplegable (con `items`). */
export type NavEntrada = { titulo: string; icono: LucideIcon } & (
  | { ruta: string; permiso?: string | string[]; items?: never }
  | { items: NavItem[]; ruta?: never }
)

export interface NavSeccion {
  titulo: string
  entradas: NavEntrada[]
}

/** Navegación del plan maestro §10, agrupada por propósito. Los ítems sin `fase` ya están implementados. */
export const navegacion: NavSeccion[] = [
  {
    titulo: 'General',
    entradas: [
      { titulo: 'Dashboard', icono: LayoutDashboardIcon, ruta: '/' },
      { titulo: 'Punto de venta', icono: MonitorSmartphoneIcon, ruta: '/pos', permiso: 'pos.usar' },
    ],
  },
  {
    titulo: 'Operaciones',
    entradas: [
      {
        titulo: 'Ventas',
        icono: FileTextIcon,
        items: [
          { titulo: 'Comprobantes', ruta: '/ventas/comprobantes', permiso: 'ventas.ver' },
          { titulo: 'Notas de crédito y débito', ruta: '/ventas/notas', permiso: 'ventas.ver' },
          { titulo: 'Notas de venta', ruta: '/ventas/notas-venta', permiso: 'ventas.ver' },
          { titulo: 'Cotizaciones', ruta: '/ventas/cotizaciones', permiso: 'cotizaciones.ver' },
          { titulo: 'Guías de remisión', ruta: '/ventas/guias', permiso: 'guias.ver', fase: 'F11' },
        ],
      },
      {
        titulo: 'Compras',
        icono: ShoppingBagIcon,
        items: [
          { titulo: 'Compras', ruta: '/compras', permiso: 'compras.ver' },
          { titulo: 'Órdenes de compra', ruta: '/compras/ordenes', permiso: 'compras.ordenes' },
          { titulo: 'Liquidaciones de compra', ruta: '/compras/liquidaciones', permiso: 'compras.ver', fase: 'F13' },
          { titulo: 'SIRE RCE', ruta: '/compras/sire', permiso: 'sire.ver', fase: 'F13' },
        ],
      },
      {
        titulo: 'Inventario',
        icono: BoxesIcon,
        items: [
          { titulo: 'Productos', ruta: '/inventario/productos', permiso: 'productos.ver' },
          { titulo: 'Stock y kardex', ruta: '/inventario/stock', permiso: 'inventario.ver' },
          { titulo: 'Ajustes y transferencias', ruta: '/inventario/movimientos', permiso: 'inventario.ver' },
        ],
      },
      { titulo: 'Clientes y proveedores', icono: UsersIcon, ruta: '/terceros', permiso: 'terceros.ver' },
    ],
  },
  {
    titulo: 'Finanzas',
    entradas: [
      { titulo: 'Caja', icono: WalletIcon, ruta: '/caja', permiso: 'caja.ver' },
      {
        titulo: 'Cuentas',
        icono: HandCoinsIcon,
        items: [
          { titulo: 'Por cobrar', ruta: '/cuentas/cobrar', permiso: 'cuentas.ver' },
          { titulo: 'Por pagar', ruta: '/cuentas/pagar', permiso: 'cuentas.ver' },
        ],
      },
      {
        titulo: 'Reportes',
        icono: BarChart3Icon,
        items: [
          { titulo: 'Comerciales', ruta: '/reportes/comerciales', permiso: 'reportes.comerciales' },
          { titulo: 'Tributarios', ruta: '/reportes/tributarios', permiso: 'reportes.tributarios' },
        ],
      },
    ],
  },
  {
    titulo: 'SUNAT',
    entradas: [
      {
        titulo: 'Facturación',
        icono: ReceiptTextIcon,
        items: [
          { titulo: 'Monitor', ruta: '/facturacion/monitor', permiso: 'facturacion.ver' },
          { titulo: 'Resúmenes diarios', ruta: '/facturacion/resumenes', permiso: 'facturacion.resumenes' },
          { titulo: 'Bajas', ruta: '/facturacion/bajas', permiso: 'facturacion.bajas' },
          { titulo: 'Retenciones', ruta: '/facturacion/retenciones', permiso: 'facturacion.retenciones' },
          { titulo: 'Percepciones', ruta: '/facturacion/percepciones', permiso: 'facturacion.percepciones' },
          { titulo: 'Consultar CPE', ruta: '/facturacion/consultas', permiso: 'facturacion.consultas' },
        ],
      },
    ],
  },
  {
    titulo: 'Sistema',
    entradas: [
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
    ],
  },
]

/** El superadmin administra la plataforma; no tiene empresas propias. */
export const navegacionPlataforma: NavSeccion[] = [
  { titulo: 'Plataforma', entradas: [{ titulo: 'Clientes y planes', icono: Building2Icon, ruta: '/plataforma' }] },
]
