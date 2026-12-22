import { useState, type ReactNode } from 'react'
import { useSearchParams } from 'react-router'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { BotonExcel } from './TablaReporte'
import { KardexSunatReporte } from './KardexSunatReporte'
import { useSesion } from '@/features/auth/sesion-context'
import { http } from '@/lib/http'
import { guardarArchivo, TIPOS_COMPROBANTE } from '@/features/ventas/api'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatMoneda, hoyLima } from '@/lib/format'

/** Lo que devuelve la API se muestra como texto: no se confía en su forma más allá de lo verificado. */
type Datos = Record<string, unknown>

const REPORTES = {
  'registro-ventas': 'Registro de ventas',
  'ventas-consolidado': 'Consolidado',
  notas: 'Notas',
  'por-sucursal': 'Por sucursal',
  'por-cliente': 'Por cliente',
} as const
type Reporte = keyof typeof REPORTES
const PESTANAS = { ...REPORTES, xml: 'Archivos XML', 'kardex-sunat': 'Inventario valorizado' } as const
/** Se arma con el kardex de este sistema, no con la API, y usa su propio período. */
const KARDEX = 'kardex-sunat'

const TIPOS = { '01': 'Facturas', '03': 'Boletas', '07': 'Notas de crédito', '08': 'Notas de débito' } as const
const TODOS = 'todos'

const obj = (v: unknown): Datos => (v && typeof v === 'object' && !Array.isArray(v) ? (v as Datos) : {})
const lista = (v: unknown): Datos[] => (Array.isArray(v) ? v.filter((x) => x && typeof x === 'object') : [])
const texto = (v: unknown) => (v === null || v === undefined ? '' : typeof v === 'object' ? JSON.stringify(v) : String(v))
const soles = (v: unknown) => formatMoneda(Number(v ?? 0))

export function ReportesTributariosPage() {
  const hoy = hoyLima()
  const [params, setParams] = useSearchParams()
  const { puede } = useSesion()
  const conKardex = puede('productos.ver_costos')
  const pestanas = Object.entries(PESTANAS).filter(([v]) => v !== KARDEX || conKardex)
  const actual = pestanas.find(([r]) => r === params.get('reporte'))?.[0] ?? 'registro-ventas'
  const [desde, setDesde] = useState(`${hoy.slice(0, 8)}01`)
  const [hasta, setHasta] = useState(hoy)
  const valido = desde !== '' && hasta !== '' && desde <= hasta

  return (
    <>
      <PageHeader
        titulo="Reportes tributarios"
        descripcion="Los arma la API de facturación con los comprobantes que recibió. No incluyen notas de venta ni ventas sin enviar."
      />
      <div className={`flex flex-wrap items-center gap-2 ${actual === KARDEX ? 'hidden' : ''}`}>
        <Input type="date" className="w-40" aria-label="Desde" value={desde} max={hasta} onChange={(e) => setDesde(e.target.value)} />
        <Input type="date" className="w-40" aria-label="Hasta" value={hasta} min={desde} onChange={(e) => setHasta(e.target.value)} />
      </div>
      <Tabs value={actual} onValueChange={(v) => setParams({ reporte: v }, { replace: true })}>
        <TabsList className="flex-wrap">
          {pestanas.map(([v, t]) => (
            <TabsTrigger key={v} value={v}>
              {t}
            </TabsTrigger>
          ))}
        </TabsList>
        {conKardex && (
          <TabsContent value={KARDEX} className="grid gap-4">
            <KardexSunatReporte />
          </TabsContent>
        )}
        {actual === KARDEX ? null : !valido ? (
          <Alert className="mt-2">
            <AlertDescription>Elija un rango de fechas válido.</AlertDescription>
          </Alert>
        ) : (
          <>
            <TabsContent value="registro-ventas" className="grid gap-4">
              <RegistroVentas desde={desde} hasta={hasta} />
            </TabsContent>
            <TabsContent value="ventas-consolidado" className="grid gap-4">
              <Consulta reporte="ventas-consolidado" filtros={{ desde, hasta }} vista={Consolidado} />
            </TabsContent>
            <TabsContent value="notas" className="grid gap-4">
              <Consulta reporte="notas" filtros={{ desde, hasta }} vista={Notas} />
            </TabsContent>
            <TabsContent value="por-sucursal" className="grid gap-4">
              <Consulta reporte="por-sucursal" filtros={{ desde, hasta }} vista={PorSucursal} />
            </TabsContent>
            <TabsContent value="xml" className="grid gap-4">
              <ArchivosXml desde={desde} hasta={hasta} />
            </TabsContent>
            <TabsContent value="por-cliente" className="grid gap-4">
              <PorClienteBuscar desde={desde} hasta={hasta} />
            </TabsContent>
          </>
        )}
      </Tabs>
    </>
  )
}

function useReporte(reporte: Reporte, filtros: Record<string, unknown>, enabled = true) {
  return useQuery({
    queryKey: ['reportes', 'sunat', reporte, filtros],
    queryFn: async () => (await http.get<{ data: Datos }>(`/reportes/sunat/${reporte}`, { params: filtros })).data.data,
    enabled,
    placeholderData: keepPreviousData,
    staleTime: 60_000,
    retry: false,
  })
}

function Consulta({ reporte, filtros, vista: Vista }: { reporte: Reporte; filtros: Record<string, unknown>; vista: (p: { d: Datos }) => ReactNode }) {
  const q = useReporte(reporte, filtros)
  if (q.error)
    return (
      <Alert variant="destructive">
        <AlertDescription>{mensajeError(q.error)}</AlertDescription>
      </Alert>
    )
  if (!q.data) return <Skeleton className="h-64" />
  return (
    <div className={`grid gap-4 ${q.isPlaceholderData ? 'opacity-60' : ''}`}>
      <Vista d={q.data} />
    </div>
  )
}

function RegistroVentas({ desde, hasta }: { desde: string; hasta: string }) {
  const [tipo, setTipo] = useState(TODOS)
  const [estado, setEstado] = useState(TODOS)
  const [descargando, setDescargando] = useState(false)
  const filtros = { desde, hasta, tipos: tipo === TODOS ? undefined : [tipo], estado_sunat: estado === TODOS ? undefined : estado }

  const excel = async () => {
    setDescargando(true)
    try {
      const r = await http.get<Blob>('/reportes/sunat/registro-ventas/excel', { params: filtros, responseType: 'blob' })
      guardarArchivo(r.data, `registro-ventas-${desde}-al-${hasta}.xlsx`)
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setDescargando(false)
    }
  }

  return (
    <>
      <div className="flex flex-wrap items-center gap-2">
        <Elegir etiqueta="Tipo" valor={tipo} alCambiar={setTipo} opciones={[[TODOS, 'Todos los tipos'], ...Object.entries(TIPOS)]} />
        <Elegir
          etiqueta="Estado SUNAT"
          valor={estado}
          alCambiar={setEstado}
          opciones={[
            [TODOS, 'Todos los estados'],
            ['aceptado', 'Aceptados'],
            ['rechazado', 'Rechazados'],
            ['pendiente', 'Pendientes'],
            ['enviado', 'Enviados'],
          ]}
        />
        <BotonExcel className="ml-auto" descargando={descargando} onClick={excel} />
      </div>
      <Consulta reporte="registro-ventas" filtros={filtros} vista={Registro} />
    </>
  )
}

function Registro({ d }: { d: Datos }) {
  const docs = lista(d.documentos)
  const total = obj(d.gran_total)
  const columnas: [string, string][] = [
    ['mto_oper_gravadas', 'Gravadas'],
    ['mto_oper_exoneradas', 'Exoneradas'],
    ['mto_oper_inafectas', 'Inafectas'],
    ['mto_igv', 'IGV'],
    ['mto_icbper', 'ICBPER'],
    ['mto_imp_venta', 'Total'],
  ]
  return (
    <>
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {Object.entries(obj(d.totales_por_tipo)).map(([t, v]) => (
          <Kpi key={t} titulo={TIPOS[t as keyof typeof TIPOS] ?? t} valor={soles(obj(v).mto_imp_venta)} detalle={`${texto(obj(v).cantidad)} documentos`} />
        ))}
      </div>
      <div className="min-w-0">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Fecha</TableHead>
              <TableHead>Comprobante</TableHead>
              <TableHead>Cliente</TableHead>
              {columnas.map(([, t]) => (
                <TableHead key={t} className="text-right">
                  {t}
                </TableHead>
              ))}
              <TableHead>SUNAT</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {docs.length === 0 ? (
              <TableRow>
                <TableCell colSpan={10} className="text-muted-foreground py-10 text-center">
                  La API no tiene comprobantes en ese periodo.
                </TableCell>
              </TableRow>
            ) : (
              docs.map((c, i) => (
                <TableRow key={`${texto(c.id)}-${i}`}>
                  <TableCell>{formatFecha(texto(c.fecha_emision))}</TableCell>
                  <TableCell>
                    <div className="grid leading-tight">
                      <span className="font-mono">{texto(c.numero_completo)}</span>
                      <span className="text-muted-foreground text-xs">{TIPOS_COMPROBANTE[texto(c.tipo_doc)] ?? texto(c.tipo_doc_nombre)}</span>
                    </div>
                  </TableCell>
                  <TableCell className="whitespace-normal">
                    <div className="grid max-w-64 leading-tight">
                      <span>{texto(c.client_razon_social)}</span>
                      <span className="text-muted-foreground text-xs">{texto(c.client_num_doc)}</span>
                    </div>
                  </TableCell>
                  {columnas.map(([k]) => (
                    <TableCell key={k} className="text-right tabular-nums">
                      {c.tipo_moneda && c.tipo_moneda !== 'PEN' ? `${texto(c.tipo_moneda)} ${Number(c[k] ?? 0).toFixed(2)}` : soles(c[k])}
                    </TableCell>
                  ))}
                  <TableCell>{texto(c.estado_sunat)}</TableCell>
                </TableRow>
              ))
            )}
          </TableBody>
          {docs.length > 0 && (
            <TableFooter>
              <TableRow className="font-medium">
                <TableCell colSpan={3}>Total ({texto(total.cantidad)} documentos)</TableCell>
                {columnas.map(([k]) => (
                  <TableCell key={k} className="text-right tabular-nums">
                    {soles(total[k])}
                  </TableCell>
                ))}
                <TableCell />
              </TableRow>
            </TableFooter>
          )}
        </Table>
      </div>
      <p className="text-muted-foreground text-sm">Venta neta según la API: {soles(d.venta_neta)}. Los totales suman todas las monedas tal como los entrega la API.</p>
    </>
  )
}

function Consolidado({ d }: { d: Datos }) {
  const k = obj(d.kpis)
  return (
    <>
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Kpi titulo="Total facturado" valor={soles(k.total_facturado)} detalle={`IGV ${soles(k.total_igv)}`} />
        <Kpi titulo="Venta neta" valor={soles(k.venta_neta)} detalle={`${texto(k.nc_emitidas)} NC · ${texto(k.nd_emitidas)} ND`} />
        <Kpi titulo="Documentos" valor={texto(k.docs_emitidos)} detalle={`Ticket promedio ${soles(k.ticket_promedio)}`} />
        <Kpi titulo="Cobrado según la API" valor={soles(k.total_cobrado)} detalle={`${texto(k.porcentaje_cobrado)} %. Los cobros se registran en este sistema, no en la API.`} />
      </div>
      <div className="grid gap-4 lg:grid-cols-2">
        <TablaSimple titulo="Por tipo" filas={lista(d.desglose_por_tipo)} columnas={[['nombre', 'Tipo'], ['cantidad', 'Cantidad', 'n'], ['monto', 'Monto', 'm']]} />
        <TablaSimple titulo="Por moneda" filas={lista(d.desglose_por_moneda)} columnas={[['moneda', 'Moneda'], ['cantidad', 'Cantidad', 'n'], ['monto', 'Monto', 'm']]} />
        <TablaSimple titulo="Mejores clientes" filas={lista(d.top_clientes)} columnas={[['razon_social', 'Cliente'], ['cantidad_docs', 'Docs', 'n'], ['monto_bruto', 'Monto', 'm']]} />
        <TablaSimple titulo="Más vendidos" filas={lista(d.top_productos)} columnas={[['descripcion', 'Producto'], ['cantidad', 'Cantidad', 'n'], ['monto', 'Monto', 'm']]} />
      </div>
    </>
  )
}

function Notas({ d }: { d: Datos }) {
  const k = obj(d.kpis)
  return (
    <>
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Kpi titulo="Notas de crédito" valor={soles(k.total_nc)} detalle={`${texto(k.cantidad_nc)} notas`} />
        <Kpi titulo="Notas de débito" valor={soles(k.total_nd)} detalle={`${texto(k.cantidad_nd)} notas`} />
        <Kpi titulo="IGV revertido" valor={soles(k.igv_revertido)} detalle={`Base gravada reducida ${soles(k.base_gravada_reducida)}`} />
      </div>
      <TablaGenerica titulo="Notas de crédito" filas={lista(d.notas_credito)} vacio="Sin notas de crédito en el periodo." />
      <TablaGenerica titulo="Notas de débito" filas={lista(d.notas_debito)} vacio="Sin notas de débito en el periodo." />
      <TablaGenerica titulo="Por motivo" filas={lista(d.resumen_por_motivo)} vacio="Sin datos." />
    </>
  )
}

function PorSucursal({ d }: { d: Datos }) {
  const filas = lista(d.comparativo).map((s) => ({
    ...s,
    facturas_monto: obj(s.facturas).monto,
    boletas_monto: obj(s.boletas).monto,
    nc_monto: obj(s.notas_credito).monto,
    nd_monto: obj(s.notas_debito).monto,
  }))
  return (
    <TablaSimple
      titulo={`Total ${soles(d.gran_total)}`}
      filas={filas}
      columnas={[
        ['nombre', 'Sucursal'],
        ['facturas_monto', 'Facturas', 'm'],
        ['boletas_monto', 'Boletas', 'm'],
        ['nc_monto', 'Notas de crédito', 'm'],
        ['nd_monto', 'Notas de débito', 'm'],
        ['neto', 'Neto', 'm'],
        ['igv', 'IGV', 'm'],
        ['ticket_promedio', 'Ticket promedio', 'm'],
        ['porcentaje_total', '% del total', 'n'],
      ]}
    />
  )
}

function PorClienteBuscar({ desde, hasta }: { desde: string; hasta: string }) {
  const [texto_, setTexto] = useState('')
  const [documento, setDocumento] = useState<string | null>(null)
  return (
    <>
      <form
        className="flex flex-wrap items-center gap-2"
        onSubmit={(e) => {
          e.preventDefault()
          setDocumento(/^\d{8}$|^\d{11}$/.test(texto_.trim()) ? texto_.trim() : null)
          if (!/^\d{8}$|^\d{11}$/.test(texto_.trim())) toast.error('Escriba un DNI (8 dígitos) o RUC (11 dígitos).')
        }}
      >
        <Input className="w-52" inputMode="numeric" maxLength={11} aria-label="DNI o RUC del cliente" placeholder="DNI o RUC del cliente" value={texto_} onChange={(e) => setTexto(e.target.value)} />
        <Button type="submit" variant="outline">
          Consultar
        </Button>
      </form>
      {documento && <Consulta reporte="por-cliente" filtros={{ desde, hasta, client_num_doc: documento }} vista={PorCliente} />}
    </>
  )
}

function PorCliente({ d }: { d: Datos }) {
  const c = obj(d.cliente)
  const r = obj(d.resumen)
  return (
    <>
      <p className="font-medium">
        {texto(c.razon_social)} <span className="text-muted-foreground font-mono text-sm">{texto(c.numero_documento)}</span>
      </p>
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Kpi titulo="Facturado" valor={soles(r.total_facturado)} detalle={`${texto(r.nc_emitidas)} NC · ${texto(r.nd_emitidas)} ND`} />
        <Kpi titulo="Neto" valor={soles(r.neto)} detalle="Según la API" />
      </div>
      <TablaGenerica titulo="Documentos" filas={lista(d.detalle_documentos)} vacio="La API no tiene comprobantes de este cliente en el periodo." />
    </>
  )
}

const DOCUMENTOS_ZIP = { facturas: 'Facturas', boletas: 'Boletas', 'notas-credito': 'Notas de crédito', 'notas-debito': 'Notas de débito' } as const

function ArchivosXml({ desde, hasta }: { desde: string; hasta: string }) {
  const [documentos, setDocumentos] = useState<string>('facturas')
  const [descargando, setDescargando] = useState(false)
  const descargar = async () => {
    setDescargando(true)
    try {
      const r = await http.get<Blob>('/reportes/sunat/exportar-zip', { params: { desde, hasta, documentos }, responseType: 'blob', timeout: 120_000 })
      guardarArchivo(r.data, `${documentos}-${desde}-al-${hasta}.zip`)
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setDescargando(false)
    }
  }
  return (
    <>
      <p className="text-muted-foreground text-sm">Descarga en un ZIP los XML firmados que guarda la API de facturación, de un tipo de documento a la vez.</p>
      <div className="flex flex-wrap items-center gap-2">
        <Elegir etiqueta="Documentos" valor={documentos} alCambiar={setDocumentos} opciones={Object.entries(DOCUMENTOS_ZIP)} />
        <Button disabled={descargando} onClick={descargar}>
          {descargando ? 'Descargando…' : 'Descargar ZIP'}
        </Button>
      </div>
    </>
  )
}

function Kpi({ titulo, valor, detalle }: { titulo: string; valor: string; detalle: string }) {
  return (
    <Card>
      <CardHeader>
        <CardDescription>{titulo}</CardDescription>
        <CardTitle className="text-2xl tabular-nums">{valor}</CardTitle>
        <p className="text-muted-foreground text-xs">{detalle}</p>
      </CardHeader>
    </Card>
  )
}

function Elegir({ valor, opciones, alCambiar, etiqueta }: { valor: string; opciones: [string, string][]; alCambiar: (v: string) => void; etiqueta: string }) {
  return (
    <Select value={valor} onValueChange={alCambiar}>
      <SelectTrigger className="w-44" aria-label={etiqueta}>
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        {opciones.map(([v, t]) => (
          <SelectItem key={v} value={v}>
            {t}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  )
}

/** Columnas conocidas: 'm' moneda, 'n' número. */
function TablaSimple({ titulo, filas, columnas }: { titulo: string; filas: Datos[]; columnas: [string, string, ('m' | 'n')?][] }) {
  return (
    <div className="grid gap-2">
      <h3 className="font-medium">{titulo}</h3>
      <div className="min-w-0">
        <Table>
          <TableHeader>
            <TableRow>
              {columnas.map(([k, t, tipo]) => (
                <TableHead key={k} className={tipo ? 'text-right' : ''}>
                  {t}
                </TableHead>
              ))}
            </TableRow>
          </TableHeader>
          <TableBody>
            {filas.length === 0 ? (
              <TableRow>
                <TableCell colSpan={columnas.length} className="text-muted-foreground py-6 text-center">
                  Sin datos.
                </TableCell>
              </TableRow>
            ) : (
              filas.map((f, i) => (
                <TableRow key={i}>
                  {columnas.map(([k, , tipo]) => (
                    <TableCell key={k} className={tipo ? 'text-right tabular-nums' : 'whitespace-normal'}>
                      {tipo === 'm' ? soles(f[k]) : texto(f[k])}
                    </TableCell>
                  ))}
                </TableRow>
              ))
            )}
          </TableBody>
        </Table>
      </div>
    </div>
  )
}

/** Para listas cuya forma la API no documenta: muestra sus campos tal como llegan. */
function TablaGenerica({ titulo, filas, vacio }: { titulo: string; filas: Datos[]; vacio: string }) {
  const claves = [...new Set(filas.flatMap((f) => Object.keys(f)))].slice(0, 10)
  const titulo_ = (k: string) => k.replace(/^mto_/, '').replaceAll('_', ' ').replace(/^./, (c) => c.toUpperCase())
  return (
    <div className="grid gap-2">
      <h3 className="font-medium">{titulo}</h3>
      {filas.length === 0 ? (
        <p className="text-muted-foreground text-sm">{vacio}</p>
      ) : (
        <div className="min-w-0">
          <Table>
            <TableHeader>
              <TableRow>
                {claves.map((k) => (
                  <TableHead key={k}>{titulo_(k)}</TableHead>
                ))}
              </TableRow>
            </TableHeader>
            <TableBody>
              {filas.map((f, i) => (
                <TableRow key={i}>
                  {claves.map((k) => (
                    <TableCell key={k} className="whitespace-normal">
                      {texto(f[k])}
                    </TableCell>
                  ))}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}
    </div>
  )
}
