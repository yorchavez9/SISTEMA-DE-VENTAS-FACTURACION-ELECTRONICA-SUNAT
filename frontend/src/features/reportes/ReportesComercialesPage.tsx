import { useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AGRUPACIONES_CAJA, AGRUPACIONES_COMPRAS, AGRUPACIONES_INVENTARIO, reportesApi, reportesKeys, type Fila, type FiltrosCaja, type FiltrosCompras, type FiltrosInventario } from './api'
import { ReporteVentas } from './ReporteVentasPage'
import { BotonExcel, TablaReporte, type Columna } from './TablaReporte'
import { useSesion } from '@/features/auth/sesion-context'
import { guardarArchivo } from '@/features/ventas/api'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatFechaHora, formatMoneda, hoyLima } from '@/lib/format'
import { METODOS, type Metodo } from '@/features/caja/api'

const TODAS = 'todas'

export function ReportesComercialesPage() {
  const { puede } = useSesion()
  const [params, setParams] = useSearchParams()
  const pestanas = [
    { valor: 'ventas', titulo: 'Ventas', visible: true },
    { valor: 'compras', titulo: 'Compras', visible: puede('compras.ver') },
    { valor: 'caja', titulo: 'Caja', visible: puede('caja.ver') },
    { valor: 'inventario', titulo: 'Inventario valorizado', visible: puede('productos.ver_costos') },
  ].filter((p) => p.visible)
  const actual = pestanas.find((p) => p.valor === params.get('reporte'))?.valor ?? 'ventas'

  return (
    <>
      <PageHeader titulo="Reportes comerciales" descripcion="Con los datos registrados en el sistema. Montos en soles." />
      <Tabs value={actual} onValueChange={(v) => setParams({ reporte: v }, { replace: true })}>
        {pestanas.length > 1 && (
          <TabsList>
            {pestanas.map((p) => (
              <TabsTrigger key={p.valor} value={p.valor}>
                {p.titulo}
              </TabsTrigger>
            ))}
          </TabsList>
        )}
        <TabsContent value="ventas" className="grid gap-4">
          <ReporteVentas />
        </TabsContent>
        <TabsContent value="compras" className="grid gap-4">
          <ReporteCompras />
        </TabsContent>
        <TabsContent value="caja" className="grid gap-4">
          <ReporteCaja />
        </TabsContent>
        <TabsContent value="inventario" className="grid gap-4">
          <ReporteInventario />
        </TabsContent>
      </Tabs>
    </>
  )
}

function useExcel(descargar: () => Promise<Blob>, nombre: string) {
  const [descargando, setDescargando] = useState(false)
  const bajar = async () => {
    setDescargando(true)
    try {
      guardarArchivo(await descargar(), nombre)
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setDescargando(false)
    }
  }
  return { descargando, bajar }
}

function Elegir({ valor, opciones, alCambiar, etiqueta, todas }: { valor: string; opciones: [string, string][]; alCambiar: (v: string) => void; etiqueta: string; todas?: string }) {
  return (
    <Select value={valor} onValueChange={alCambiar}>
      <SelectTrigger className="w-44" aria-label={etiqueta}>
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        {todas && <SelectItem value={TODAS}>{todas}</SelectItem>}
        {opciones.map(([v, t]) => (
          <SelectItem key={v} value={v}>
            {t}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  )
}

function Estado({ error, cargando, children }: { error: unknown; cargando: boolean; children: React.ReactNode }) {
  if (error)
    return (
      <Alert variant="destructive">
        <AlertDescription>{mensajeError(error)}</AlertDescription>
      </Alert>
    )
  return cargando ? <Skeleton className="h-64" /> : children
}

const nombreConCodigo = (codigo: string) => (f: Fila) => (
  <div className="grid leading-tight">
    <span>{f.nombre}</span>
    <span className="text-muted-foreground font-mono text-xs">{f[codigo]}</span>
  </div>
)

function ReporteCompras() {
  const hoy = hoyLima()
  const [desde, setDesde] = useState(`${hoy.slice(0, 8)}01`)
  const [hasta, setHasta] = useState(hoy)
  const [agrupar, setAgrupar] = useState<FiltrosCompras['agrupar']>('proveedor')
  const [sucursal, setSucursal] = useState(TODAS)
  const filtros: FiltrosCompras = { desde, hasta, agrupar, sucursal_id: sucursal === TODAS ? undefined : Number(sucursal) }
  const valido = desde !== '' && hasta !== '' && desde <= hasta
  const q = useQuery({ queryKey: reportesKeys.compras(filtros), queryFn: () => reportesApi.compras(filtros), enabled: valido, placeholderData: keepPreviousData })
  const excel = useExcel(() => reportesApi.comprasExcel(filtros), `compras-${agrupar}-${desde}-al-${hasta}.xlsx`)

  const primera: Columna[] = {
    dia: [{ clave: 'nombre', titulo: 'Día', celda: (f: Fila) => formatFecha(String(f.clave)) }],
    mes: [{ clave: 'nombre', titulo: 'Mes' }],
    proveedor: [{ clave: 'nombre', titulo: 'Proveedor', celda: nombreConCodigo('clave') }],
    producto: [
      { clave: 'nombre', titulo: 'Producto', celda: nombreConCodigo('codigo') },
      { clave: 'cantidad', titulo: 'Cantidad', tipo: 'cantidad' as const },
    ],
    comprobante: [
      {
        clave: 'nombre',
        titulo: 'Comprobante',
        celda: (f: Fila) => (
          <div className="grid leading-tight">
            <Link to={`/compras?ver=${f.clave}`} className="font-mono underline">
              {f.nombre}
            </Link>
            <span className="text-muted-foreground text-xs">
              {formatFecha(String(f.fecha))} · {f.proveedor}
            </span>
          </div>
        ),
      },
    ],
  }[agrupar]
  const columnas: Columna[] = [
    ...primera,
    { clave: 'documentos', titulo: 'Documentos', tipo: 'entero' },
    { clave: 'base', titulo: 'Valor sin IGV', tipo: 'moneda' },
    { clave: 'igv', titulo: 'IGV', tipo: 'moneda' },
    { clave: 'total', titulo: 'Total', tipo: 'moneda' },
    ...(agrupar === 'producto' ? [{ clave: 'costo', titulo: 'Costo al kardex', tipo: 'moneda' as const }] : []),
  ]

  return (
    <>
      <div className="flex flex-wrap items-center gap-2">
        <Elegir etiqueta="Agrupar" valor={agrupar} alCambiar={(v) => setAgrupar(v as FiltrosCompras['agrupar'])} opciones={Object.entries(AGRUPACIONES_COMPRAS)} />
        <Input type="date" className="w-40" aria-label="Desde" value={desde} max={hasta} onChange={(e) => setDesde(e.target.value)} />
        <Input type="date" className="w-40" aria-label="Hasta" value={hasta} min={desde} onChange={(e) => setHasta(e.target.value)} />
        {(q.data?.sucursales?.length ?? 0) > 1 && (
          <Elegir etiqueta="Sucursal" valor={sucursal} alCambiar={setSucursal} todas="Todas las sucursales" opciones={q.data!.sucursales!.map((s) => [String(s.id), s.nombre])} />
        )}
        <BotonExcel className="ml-auto" disabled={!valido} descargando={excel.descargando} onClick={excel.bajar} />
      </div>
      <p className="text-muted-foreground text-sm">Compras registradas y no anuladas, por la fecha del comprobante del proveedor.</p>
      {!valido ? (
        <Alert>
          <AlertDescription>Elija un rango de fechas válido.</AlertDescription>
        </Alert>
      ) : (
        <Estado error={q.error} cargando={!q.data}>
          {q.data && <TablaReporte columnas={columnas} filas={q.data.filas} totales={q.data.totales} truncado={q.data.truncado} vacio="No hay compras en ese periodo." atenuada={q.isPlaceholderData} />}
        </Estado>
      )}
    </>
  )
}

function ReporteCaja() {
  const hoy = hoyLima()
  const [desde, setDesde] = useState(`${hoy.slice(0, 8)}01`)
  const [hasta, setHasta] = useState(hoy)
  const [agrupar, setAgrupar] = useState<FiltrosCaja['agrupar']>('turno')
  const [sucursal, setSucursal] = useState(TODAS)
  const filtros: FiltrosCaja = { desde, hasta, agrupar, sucursal_id: sucursal === TODAS ? undefined : Number(sucursal) }
  const valido = desde !== '' && hasta !== '' && desde <= hasta
  const q = useQuery({ queryKey: reportesKeys.caja(filtros), queryFn: () => reportesApi.caja(filtros), enabled: valido, placeholderData: keepPreviousData })
  const excel = useExcel(() => reportesApi.cajaExcel(filtros), `caja-${agrupar}-${desde}-al-${hasta}.xlsx`)

  const montos: Columna[] = [
    { clave: 'ingresos', titulo: 'Ingresos', tipo: 'moneda' },
    { clave: 'egresos', titulo: 'Egresos', tipo: 'moneda' },
    { clave: 'neto', titulo: 'Neto', tipo: 'moneda' },
  ]
  const columnas: Columna[] =
    agrupar === 'turno'
      ? [
          {
            clave: 'nombre',
            titulo: 'Turno',
            celda: (f) => (
              <div className="grid leading-tight">
                <span className="font-medium">{f.nombre}</span>
                <span className="text-muted-foreground text-xs">
                  {f.usuario} · {formatFechaHora(String(f.abierto_at))}
                  {f.cerrado_at ? ` a ${formatFechaHora(String(f.cerrado_at))}` : ' · abierto'}
                </span>
              </div>
            ),
          },
          { clave: 'monto_apertura', titulo: 'Monto inicial', tipo: 'moneda' },
          ...montos,
          { clave: 'monto_esperado', titulo: 'Efectivo esperado', tipo: 'moneda' },
          { clave: 'monto_declarado', titulo: 'Efectivo contado', tipo: 'moneda' },
          {
            clave: 'diferencia',
            titulo: 'Diferencia',
            tipo: 'moneda',
            celda: (f) =>
              f.diferencia === null ? '' : <span className={Number(f.diferencia) !== 0 ? 'text-destructive' : ''}>{formatMoneda(String(f.diferencia))}</span>,
          },
        ]
      : [
          {
            clave: 'nombre',
            titulo: agrupar === 'metodo' ? 'Método' : 'Día',
            celda: (f) => (agrupar === 'metodo' ? (METODOS[f.nombre as Metodo] ?? String(f.nombre)) : formatFecha(String(f.nombre))),
          },
          { clave: 'documentos', titulo: 'Movimientos', tipo: 'entero' },
          ...montos,
        ]

  return (
    <>
      <div className="flex flex-wrap items-center gap-2">
        <Elegir etiqueta="Agrupar" valor={agrupar} alCambiar={(v) => setAgrupar(v as FiltrosCaja['agrupar'])} opciones={Object.entries(AGRUPACIONES_CAJA)} />
        <Input type="date" className="w-40" aria-label="Desde" value={desde} max={hasta} onChange={(e) => setDesde(e.target.value)} />
        <Input type="date" className="w-40" aria-label="Hasta" value={hasta} min={desde} onChange={(e) => setHasta(e.target.value)} />
        {(q.data?.sucursales?.length ?? 0) > 1 && (
          <Elegir etiqueta="Sucursal" valor={sucursal} alCambiar={setSucursal} todas="Todas las sucursales" opciones={q.data!.sucursales!.map((s) => [String(s.id), s.nombre])} />
        )}
        <BotonExcel className="ml-auto" disabled={!valido} descargando={excel.descargando} onClick={excel.bajar} />
      </div>
      <p className="text-muted-foreground text-sm">
        Movimientos de los turnos abiertos en el rango, por todos los medios de pago. El cuadre (esperado, contado y diferencia) es solo del efectivo.
      </p>
      {!valido ? (
        <Alert>
          <AlertDescription>Elija un rango de fechas válido.</AlertDescription>
        </Alert>
      ) : (
        <Estado error={q.error} cargando={!q.data}>
          {q.data && <TablaReporte columnas={columnas} filas={q.data.filas} totales={q.data.totales} truncado={q.data.truncado} vacio="No hubo turnos de caja en ese periodo." atenuada={q.isPlaceholderData} />}
        </Estado>
      )}
    </>
  )
}

function ReporteInventario() {
  const [fecha, setFecha] = useState(hoyLima())
  const [agrupar, setAgrupar] = useState<FiltrosInventario['agrupar']>('producto')
  const [almacen, setAlmacen] = useState(TODAS)
  const filtros: FiltrosInventario = { fecha, agrupar, almacen_id: almacen === TODAS ? undefined : Number(almacen) }
  const valido = fecha !== '' && fecha <= hoyLima()
  const q = useQuery({ queryKey: reportesKeys.inventario(filtros), queryFn: () => reportesApi.inventario(filtros), enabled: valido, placeholderData: keepPreviousData })
  const excel = useExcel(() => reportesApi.inventarioExcel(filtros), `inventario-${agrupar}-al-${fecha}.xlsx`)

  const columnas: Columna[] =
    agrupar === 'producto'
      ? [
          { clave: 'nombre', titulo: 'Producto', celda: nombreConCodigo('codigo') },
          { clave: 'cantidad', titulo: 'Cantidad', tipo: 'cantidad' },
          { clave: 'costo_promedio', titulo: 'Costo promedio', tipo: 'costo' },
          { clave: 'valor', titulo: 'Valor', tipo: 'moneda', celda: (f) => <Valor f={f} /> },
        ]
      : [
          { clave: 'nombre', titulo: agrupar === 'almacen' ? 'Almacén' : 'Categoría' },
          { clave: 'existencias', titulo: 'Productos', tipo: 'entero' },
          { clave: 'valor', titulo: 'Valor', tipo: 'moneda', celda: (f) => <Valor f={f} /> },
        ]

  return (
    <>
      <div className="flex flex-wrap items-center gap-2">
        <Elegir etiqueta="Agrupar" valor={agrupar} alCambiar={(v) => setAgrupar(v as FiltrosInventario['agrupar'])} opciones={Object.entries(AGRUPACIONES_INVENTARIO)} />
        <Input type="date" className="w-40" aria-label="Al cierre del día" value={fecha} max={hoyLima()} onChange={(e) => setFecha(e.target.value)} />
        {(q.data?.almacenes?.length ?? 0) > 1 && (
          <Elegir etiqueta="Almacén" valor={almacen} alCambiar={setAlmacen} todas="Todos los almacenes" opciones={q.data!.almacenes!.map((a) => [String(a.id), a.nombre])} />
        )}
        <BotonExcel className="ml-auto" disabled={!valido} descargando={excel.descargando} onClick={excel.bajar} />
      </div>
      <p className="text-muted-foreground text-sm">
        Existencias al cierre del día elegido, valorizadas al costo promedio del kardex.
        {q.data?.totales.sin_costo && ' Hay productos sin costo conocido (marcados con *): no suman al valor.'}
      </p>
      {!valido ? (
        <Alert>
          <AlertDescription>Elija una fecha que no sea futura.</AlertDescription>
        </Alert>
      ) : (
        <Estado error={q.error} cargando={!q.data}>
          {q.data && <TablaReporte columnas={columnas} filas={q.data.filas} totales={q.data.totales} truncado={q.data.truncado} vacio="No había existencias ese día." atenuada={q.isPlaceholderData} />}
        </Estado>
      )}
    </>
  )
}

function Valor({ f }: { f: Fila }) {
  return (
    <>
      {formatMoneda(String(f.valor))}
      {f.sin_costo && ' *'}
    </>
  )
}
