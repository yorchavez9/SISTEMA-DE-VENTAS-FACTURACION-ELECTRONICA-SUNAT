import type { LucideIcon } from 'lucide-react'
import {
  ArrowLeftRightIcon,
  Building2Icon,
  GaugeIcon,
  HistoryIcon,
  LandmarkIcon,
  PlugZapIcon,
  ReceiptTextIcon,
  ScaleIcon,
  ScanSearchIcon,
  ShieldCheckIcon,
  StoreIcon,
  UserCogIcon,
  UsersIcon,
} from 'lucide-react'

export interface SeccionAjustes {
  ruta: string
  titulo: string
  descripcion: string
  icono: LucideIcon
  /** Basta uno de ellos. */
  permiso: string | string[]
}

export interface GrupoAjustes {
  titulo: string
  secciones: SeccionAjustes[]
}

/** Navegación interna de Configuración, de lo más usado a lo más técnico. */
export const GRUPOS_AJUSTES: GrupoAjustes[] = [
  {
    titulo: 'Empresa',
    secciones: [
      { ruta: '/configuracion/empresa', titulo: 'Perfil', descripcion: 'Nombre, logo, contacto y dirección fiscal.', icono: Building2Icon, permiso: 'empresa.ver' },
      {
        ruta: '/configuracion/comprobantes',
        titulo: 'Comprobantes',
        descripcion: 'Cómo se envían a SUNAT y qué dicen al imprimirse.',
        icono: ReceiptTextIcon,
        permiso: 'empresa.ver',
      },
      { ruta: '/configuracion/tributos', titulo: 'Tributos', descripcion: 'Retención, percepción y detracciones.', icono: LandmarkIcon, permiso: 'empresa.ver' },
      {
        ruta: '/configuracion/tipo-cambio',
        titulo: 'Tipo de cambio',
        descripcion: 'Soles por dólar del día, para vender en dólares.',
        icono: ArrowLeftRightIcon,
        permiso: 'empresa.ver',
      },
    ],
  },
  {
    titulo: 'Facturación electrónica',
    secciones: [
      {
        ruta: '/configuracion/facturacion',
        titulo: 'Conexión',
        descripcion: 'Enlace de esta empresa con la API de facturación.',
        icono: PlugZapIcon,
        permiso: 'empresa.integracion',
      },
      {
        ruta: '/configuracion/facturacion/sunat',
        titulo: 'SUNAT y certificado',
        descripcion: 'Entorno de emisión, certificado digital y guías.',
        icono: ShieldCheckIcon,
        permiso: 'empresa.integracion',
      },
      {
        ruta: '/configuracion/facturacion/regimen',
        titulo: 'Régimen tributario',
        descripcion: 'Define el IGV y los comprobantes que puede emitir.',
        icono: ScaleIcon,
        permiso: 'empresa.integracion',
      },
      { ruta: '/configuracion/facturacion/plan', titulo: 'Plan de la API', descripcion: 'Consumo y pagos de la API de facturación.', icono: GaugeIcon, permiso: 'empresa.integracion' },
      {
        ruta: '/configuracion/consulta-dni-ruc',
        titulo: 'Consulta DNI y RUC',
        descripcion: 'Completa automáticamente los datos de clientes y proveedores.',
        icono: ScanSearchIcon,
        permiso: 'empresa.integracion',
      },
    ],
  },
  {
    titulo: 'Organización',
    secciones: [
      {
        ruta: '/configuracion/sucursales',
        titulo: 'Sucursales y series',
        descripcion: 'Establecimientos, almacenes, cajas y numeración.',
        icono: StoreIcon,
        permiso: ['sucursales.ver', 'series.ver'],
      },
    ],
  },
  {
    titulo: 'Usuarios y seguridad',
    secciones: [
      { ruta: '/configuracion/usuarios', titulo: 'Usuarios', descripcion: 'Personas con acceso y su rol.', icono: UsersIcon, permiso: 'usuarios.ver' },
      { ruta: '/configuracion/roles', titulo: 'Roles y permisos', descripcion: 'Qué puede hacer cada rol.', icono: UserCogIcon, permiso: 'roles.ver' },
      { ruta: '/configuracion/auditoria', titulo: 'Auditoría', descripcion: 'Historial de acciones y llamadas a la API.', icono: HistoryIcon, permiso: 'auditoria.ver' },
    ],
  },
]

/** Todos los permisos que dan acceso a alguna sección (para mostrar Configuración en el menú). */
export const PERMISOS_AJUSTES = [...new Set(GRUPOS_AJUSTES.flatMap((g) => g.secciones.flatMap((s) => (Array.isArray(s.permiso) ? s.permiso : [s.permiso]))))]
