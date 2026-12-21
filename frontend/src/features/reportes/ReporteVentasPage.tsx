import { useState } from 'react'
import { Link } from 'react-router'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AGRUPACIONES, reportesApi, reportesKeys, type Agrupacion, type FilaVentas, type FiltrosVentas } from './api'
import { guardarArchivo, TIPOS_COMPROBANTE } from '@/features/ventas/api'
import { BotonExcel } from './TablaReporte'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatFecha, formatMoneda, hoyLima } from '@/lib/format'

const TODAS = 'todas'

export function ReporteVentas() {
  const hoy = hoyLima()
  const [desde, setDesde] = useState(`${hoy.slice(0, 8)}01`)
  const [hasta, setHasta] = useState(hoy)
  const [agrupar, setAgrupar] = useState<Agrupacion>('dia')
  const [sucursal, setSucursal] = useState(TODAS)
  const [descargando, setDescargando] = useState(false)
  const filtros: FiltrosVentas = { desde, hasta, agrupar, sucursal_id: sucursal === TODAS ? undefined : Number(sucursal) }
  const valido = desde !== '' && hasta !== '' && desde <= hasta
  const q = useQuery({ queryKey: reportesKeys.ventas(filtros), queryFn: () => reportesApi.ventas(filtros), enabled: valido, placeholderData: keepPreviousData })
  const r = q.data

  const excel = async () => {
    setDescargando(true)
    try {
      guardarArchivo(await reportesApi.ventasExcel(filtros), `ventas-${agrupar}-${desde}-al-${hasta}.xlsx`)
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setDescargando(false)
    }
  }

  return (
    <>
      <div className="flex flex-wrap items-center gap-2">
        <Select value={agrupar} onValueChange={(v) => setAgrupar(v as Agrupacion)}>
          <SelectTrigger className="w-44" aria-label="Agrupar">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {Object.entries(AGRUPACIONES).map(([v, t]) => (
              <SelectItem key={v} value={v}>
                {t}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        <Input type="date" className="w-40" aria-label="Desde" value={desde} max={hasta} onChange={(e) => setDesde(e.target.value)} />
        <Input type="date" className="w-40" aria-label="Hasta" value={hasta} min={desde} onChange={(e) => setHasta(e.target.value)} />
        {r && r.sucursales.length > 1 && (
          <Select value={sucursal} onValueChange={setSucursal}>
            <SelectTrigger className="w-44" aria-label="Sucursal">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value={TODAS}>Todas las sucursales</SelectItem>
              {r.sucursales.map((s) => (
                <SelectItem key={s.id} value={String(s.id)}>
                  {s.nombre}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        )}
        <BotonExcel className="ml-auto" disabled={!valido} descargando={descargando} onClick={excel} />
      </div>
      <p className="text-muted-foreground text-sm">Facturas, boletas y notas de venta vigentes, menos las notas de crédito aceptadas. Montos en soles.</p>

      {!valido ? (
        <Alert>
          <AlertDescription>Elija un rango de fechas válido.</AlertDescription>
        </Alert>
      ) : q.error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(q.error)}</AlertDescription>
        </Alert>
      ) : !r ? (
        <Skeleton className="h-64" />
      ) : (
        <>
          {r.truncado && (
            <Alert>
              <AlertDescription>Se muestran las primeras 1000 filas. Descargue el Excel para verlas todas; los totales sí incluyen todo.</AlertDescription>
            </Alert>
          )}
          <div className={`rounded-lg border ${q.isPlaceholderData ? 'opacity-60' : ''}`}>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>{AGRUPACIONES[agrupar].replace('Por ', '').replace(/^./, (c) => c.toUpperCase())}</TableHead>
                  {agrupar === 'producto' && <TableHead className="text-right">Cantidad</TableHead>}
                  <TableHead className="text-right">Documentos</TableHead>
                  <TableHead className="text-right">Valor de venta</TableHead>
                  <TableHead className="text-right">IGV</TableHead>
                  <TableHead className="text-right">Total</TableHead>
                  {r.con_costos && (
                    <>
                      <TableHead className="text-right">Costo</TableHead>
                      <TableHead className="text-right">Utilidad</TableHead>
                    </>
                  )}
                </TableRow>
              </TableHeader>
              <TableBody>
                {r.filas.length === 0 ? (
                  <TableRow>
                    <TableCell colSpan={8} className="text-muted-foreground py-10 text-center">
                      No hay ventas en ese periodo.
                    </TableCell>
                  </TableRow>
                ) : (
                  r.filas.map((f) => (
                    <TableRow key={String(f.clave)}>
                      <TableCell className="whitespace-normal">
                        <Nombre f={f} agrupar={agrupar} />
                      </TableCell>
                      {agrupar === 'producto' && (
                        <TableCell className="text-right tabular-nums">
                          {formatCantidad(f.cantidad ?? 0)} {f.unidad}
                        </TableCell>
                      )}
                      <Montos f={f} costos={r.con_costos} />
                    </TableRow>
                  ))
                )}
              </TableBody>
              <TableFooter>
                <TableRow className="font-medium">
                  <TableCell colSpan={agrupar === 'producto' ? 2 : 1}>Total</TableCell>
                  <Montos f={r.totales} costos={r.con_costos} />
                </TableRow>
              </TableFooter>
            </Table>
          </div>
          {r.con_costos && (
            <p className="text-muted-foreground text-sm">
              Valor de venta sin IGV, ISC ni ICBPER. El costo es el registrado en el kardex al vender; las devoluciones lo restan.
              {r.totales.sin_costo && ' Hay productos que salieron sin costo conocido (marcados con *): su utilidad está sobrestimada.'}
            </p>
          )}
        </>
      )}
    </>
  )
}

function Nombre({ f, agrupar }: { f: FilaVentas; agrupar: Agrupacion }) {
  if (agrupar === 'dia') return formatFecha(String(f.clave))
  if (agrupar === 'comprobante')
    return (
      <div className="grid leading-tight">
        <Link to={`/ventas/${f.tipo === 'NV' ? 'notas-venta' : f.tipo === '07' ? 'notas' : 'comprobantes'}?ver=${f.clave}`} className="font-mono underline">
          {f.nombre}
        </Link>
        <span className="text-muted-foreground text-xs">
          {TIPOS_COMPROBANTE[f.tipo ?? ''] ?? f.tipo} · {formatFecha(f.fecha)} · {f.cliente}
        </span>
      </div>
    )
  if (agrupar === 'producto' || agrupar === 'cliente')
    return (
      <div className="grid leading-tight">
        <span>{f.nombre}</span>
        <span className="text-muted-foreground font-mono text-xs">{agrupar === 'producto' ? f.codigo : f.clave}</span>
      </div>
    )
  return f.nombre ?? 'Sin usuario'
}

function Montos({ f, costos }: { f: Omit<FilaVentas, 'clave' | 'nombre'>; costos: boolean }) {
  const negativa = Number(f.utilidad) < 0
  return (
    <>
      <TableCell className="text-right tabular-nums">{f.documentos}</TableCell>
      <TableCell className="text-right tabular-nums">{formatMoneda(f.base)}</TableCell>
      <TableCell className="text-right tabular-nums">{formatMoneda(f.igv)}</TableCell>
      <TableCell className="text-right tabular-nums">{formatMoneda(f.total)}</TableCell>
      {costos && (
        <>
          <TableCell className="text-right tabular-nums">
            {formatMoneda(f.costo ?? 0)}
            {f.sin_costo && ' *'}
          </TableCell>
          <TableCell className={`text-right tabular-nums ${negativa ? 'text-destructive' : ''}`}>{formatMoneda(f.utilidad ?? 0)}</TableCell>
        </>
      )}
    </>
  )
}
