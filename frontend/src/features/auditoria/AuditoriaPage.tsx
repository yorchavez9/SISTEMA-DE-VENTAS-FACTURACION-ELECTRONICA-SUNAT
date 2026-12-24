import { useState } from 'react'
import { http } from '@/lib/http'
import { formatFechaHora } from '@/lib/format'
import type { ListParams, Paginated } from '@/types/api'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'

interface Actividad {
  id: number
  log_name: string | null
  event: string | null
  description: string
  subject_type: string | null
  subject_id: number | null
  causer: { id: number; name: string; email: string } | null
  properties: { impersonado_por?: number } | null
  ip: string | null
  created_at: string
}

interface IntegracionLog {
  id: number
  correlation_id: string
  metodo: string
  endpoint: string
  http_status: number | null
  resultado: string
  duracion_ms: number
  created_at: string
}

const actividadesApi = async (params: ListParams) => (await http.get<Paginated<Actividad>>('/auditoria', { params })).data
const logsApi = async (params: ListParams) => (await http.get<Paginated<IntegracionLog>>('/integracion/logs', { params })).data

/** Nombres legibles de los módulos (log_name) y de los eventos automáticos de los modelos. Solo cambia cómo se muestran. */
const NOMBRES_MODULO: Record<string, string> = {
  auth: 'Acceso',
  cuenta: 'Mi cuenta',
  usuarios: 'Usuarios',
  roles: 'Roles',
  empresa: 'Empresa',
  empresas: 'Datos de empresa',
  organizacion: 'Organización',
  facturacion: 'Facturación',
  ventas: 'Ventas',
  guias: 'Guías de remisión',
  compras: 'Compras',
  caja: 'Caja',
  cuentas: 'Cobros y pagos',
  productos: 'Productos',
  terceros: 'Clientes y proveedores',
}
const EVENTOS: Record<string, string> = { created: 'Creado', updated: 'Actualizado', deleted: 'Eliminado', restored: 'Restaurado' }
const nombreModulo = (m: string) => NOMBRES_MODULO[m] ?? m

const columnasActividad: DataTableColumn<Actividad>[] = [
  { id: 'created_at', header: 'Fecha', sortKey: 'created_at', cell: ({ row }) => formatFechaHora(row.original.created_at) },
  { id: 'log', header: 'Módulo', cell: ({ row }) => <Badge variant="outline">{row.original.log_name ? nombreModulo(row.original.log_name) : '-'}</Badge> },
  { id: 'description', header: 'Acción', cell: ({ row }) => EVENTOS[row.original.description] ?? row.original.description },
  {
    id: 'subject',
    header: 'Registro',
    cell: ({ row: { original: a } }) => (a.subject_type ? `${a.subject_type} #${a.subject_id}` : '-'),
  },
  {
    id: 'causer',
    header: 'Usuario',
    cell: ({ row: { original: a } }) => (
      <span className="flex flex-wrap items-center gap-1.5">
        {a.causer?.name ?? 'Sistema'}
        {a.properties?.impersonado_por != null && <Badge variant="outline">Vía soporte</Badge>}
      </span>
    ),
  },
  { id: 'ip', header: 'IP', cell: ({ row }) => row.original.ip ?? '-' },
]

const columnasLogs: DataTableColumn<IntegracionLog>[] = [
  { id: 'created_at', header: 'Fecha', sortKey: 'created_at', cell: ({ row }) => formatFechaHora(row.original.created_at) },
  {
    id: 'endpoint',
    header: 'Llamada',
    cell: ({ row: { original: l } }) => (
      <span className="font-mono text-xs">
        {l.metodo} {l.endpoint}
      </span>
    ),
  },
  { id: 'http_status', header: 'HTTP', cell: ({ row }) => row.original.http_status ?? '-' },
  {
    id: 'resultado',
    header: 'Resultado',
    cell: ({ row }) => <Badge variant={row.original.resultado === 'ok' ? 'default' : 'destructive'}>{row.original.resultado}</Badge>,
  },
  { id: 'duracion_ms', header: 'Duración', sortKey: 'duracion_ms', cell: ({ row }) => `${row.original.duracion_ms} ms` },
  { id: 'correlation_id', header: 'Correlation ID', cell: ({ row }) => <span className="font-mono text-xs">{row.original.correlation_id}</span> },
]

// Los log_name que registra el backend para la empresa (plataforma es solo del superadmin).
const MODULOS = Object.keys(NOMBRES_MODULO)

export function AuditoriaPage() {
  const [modulo, setModulo] = useState<string>('todos')

  return (
    <>
      <PageHeader titulo="Auditoría" />
      <Tabs defaultValue="actividad">
        <TabsList>
          <TabsTrigger value="actividad">Actividad</TabsTrigger>
          <TabsTrigger value="integracion">Integración SUNAT/API</TabsTrigger>
        </TabsList>
        <TabsContent value="actividad" className="pt-2">
          <DataTable
            queryKey={['auditoria']}
            fetcher={actividadesApi}
            columns={columnasActividad}
            defaultSort="-created_at"
            filtros={{ log_name: modulo === 'todos' ? undefined : modulo }}
            buscador="Buscar acción…"
            toolbar={
              <Select value={modulo} onValueChange={setModulo}>
                <SelectTrigger className="w-48">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="todos">Todos los módulos</SelectItem>
                  {MODULOS.map((m) => (
                    <SelectItem key={m} value={m}>
                      {nombreModulo(m)}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            }
          />
        </TabsContent>
        <TabsContent value="integracion" className="pt-2">
          <DataTable
            queryKey={['integracion-logs']}
            fetcher={logsApi}
            columns={columnasLogs}
            defaultSort="-created_at"
            buscador="Buscar endpoint…"
            vacio="Aún no hay llamadas a la API de facturación."
          />
        </TabsContent>
      </Tabs>
    </>
  )
}
