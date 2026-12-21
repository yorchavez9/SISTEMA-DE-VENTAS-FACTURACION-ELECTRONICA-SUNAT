import type { ReactNode } from 'react'
import { Link } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { useSesion } from '@/features/auth/sesion-context'
import { reportesApi, reportesKeys, type Dashboard } from '@/features/reportes/api'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatFecha, formatMoneda } from '@/lib/format'

export function DashboardPage() {
  const { sesion, empresa, puede } = useSesion()
  const q = useQuery({ queryKey: reportesKeys.dashboard, queryFn: reportesApi.dashboard, enabled: puede('dashboard.ver'), staleTime: 60_000 })
  const d = q.data

  return (
    <>
      <PageHeader
        titulo={`Hola, ${sesion?.user.name.split(' ')[0]}`}
        descripcion={[empresa?.razon_social, d?.alcance === 'propias' && 'Sus ventas'].filter(Boolean).join(' · ')}
      />
      {!puede('dashboard.ver') ? (
        <p className="text-muted-foreground text-sm">Use el menú para empezar.</p>
      ) : q.error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(q.error)}</AlertDescription>
        </Alert>
      ) : !d ? (
        <Skeleton className="h-64" />
      ) : (
        <Panel d={d} />
      )}
    </>
  )
}

function Panel({ d }: { d: Dashboard }) {
  const anterior = Number(d.mes_anterior.total)
  const variacion = anterior > 0 ? ((Number(d.mes.total) - anterior) / anterior) * 100 : null

  return (
    <div className="grid gap-4">
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <Indicador titulo="Ventas de hoy" valor={formatMoneda(d.hoy.total)} detalle={`${d.hoy.documentos} ventas`} />
        <Indicador
          titulo="Ventas del mes"
          valor={formatMoneda(d.mes.total)}
          detalle={variacion === null ? `${d.mes.documentos} ventas` : `${variacion >= 0 ? '+' : ''}${variacion.toFixed(1)} % frente al mismo periodo del mes pasado`}
        />
        {d.por_cobrar && (
          <Indicador
            titulo="Por cobrar"
            valor={formatMoneda(d.por_cobrar.total)}
            detalle={Number(d.por_cobrar.vencido) > 0 ? `${formatMoneda(d.por_cobrar.vencido)} vencido` : `${d.por_cobrar.documentos} documentos`}
            enlace="/cuentas/cobrar"
            alerta={Number(d.por_cobrar.vencido) > 0}
          />
        )}
        {d.por_pagar && (
          <Indicador
            titulo="Por pagar"
            valor={formatMoneda(d.por_pagar.total)}
            detalle={Number(d.por_pagar.vencido) > 0 ? `${formatMoneda(d.por_pagar.vencido)} vencido` : `${d.por_pagar.documentos} documentos`}
            enlace="/cuentas/pagar"
            alerta={Number(d.por_pagar.vencido) > 0}
          />
        )}
      </div>

      {(d.sunat?.por_atender ?? 0) > 0 && (
        <Alert variant="destructive">
          <AlertDescription>
            {d.sunat?.por_atender} comprobantes con error o rechazados por SUNAT.{' '}
            <Link to="/facturacion/monitor" className="font-medium underline">
              Revisar
            </Link>
          </AlertDescription>
        </Alert>
      )}

      <Card>
        <CardHeader>
          <CardTitle>Ventas de los últimos 30 días</CardTitle>
        </CardHeader>
        <CardContent>
          <Barras serie={d.serie} />
        </CardContent>
      </Card>

      <div className="grid gap-4 lg:grid-cols-3">
        <Lista titulo="Más vendidos del mes" vacio="Sin ventas este mes.">
          {d.top_productos.map((p) => (
            <Fila key={p.clave} nombre={p.nombre} detalle={`${formatCantidad(p.cantidad)} ${p.unidad}`} monto={p.total} />
          ))}
        </Lista>
        <Lista titulo="Mejores clientes del mes" vacio="Sin ventas este mes.">
          {d.top_clientes.map((c) => (
            <Fila key={c.clave} nombre={c.nombre} detalle={`${c.documentos} ventas`} monto={c.total} />
          ))}
        </Lista>
        {d.stock_bajo && (
          <Lista titulo={`Stock bajo (${d.stock_bajo.cantidad})`} vacio="Ningún producto bajo su stock mínimo." enlace="/inventario/stock">
            {d.stock_bajo.productos.map((p) => (
              <li key={p.id} className="flex items-baseline justify-between gap-2 py-2 text-sm">
                <span className="truncate">{p.nombre}</span>
                <span className="text-destructive shrink-0 tabular-nums">
                  {formatCantidad(p.stock)} / {formatCantidad(p.stock_minimo)} {p.unidad}
                </span>
              </li>
            ))}
          </Lista>
        )}
      </div>
    </div>
  )
}

function Indicador({ titulo, valor, detalle, enlace, alerta }: { titulo: string; valor: string; detalle: string; enlace?: string; alerta?: boolean }) {
  return (
    <Card>
      <CardHeader>
        <CardDescription>{enlace ? <Link to={enlace} className="hover:underline">{titulo}</Link> : titulo}</CardDescription>
        <CardTitle className="text-2xl tabular-nums">{valor}</CardTitle>
        <p className={`text-xs ${alerta ? 'text-destructive' : 'text-muted-foreground'}`}>{detalle}</p>
      </CardHeader>
    </Card>
  )
}

/** Gráfico de barras simple, sin librería. */
function Barras({ serie }: { serie: Dashboard['serie'] }) {
  const max = Math.max(...serie.map((s) => Number(s.total)), 0)
  if (max === 0) return <p className="text-muted-foreground py-10 text-center text-sm">Sin ventas en estos días.</p>
  return (
    <div>
      <div className="flex h-40 items-end gap-1" role="img" aria-label="Ventas por día de los últimos 30 días">
        {serie.map((s) => (
          <div key={s.fecha} className="group relative flex h-full flex-1 items-end">
            <div className="bg-primary/80 group-hover:bg-primary w-full rounded-t-sm" style={{ height: `${Math.max((Number(s.total) / max) * 100, Number(s.total) > 0 ? 2 : 0)}%` }} />
            <span className="bg-popover text-popover-foreground pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 hidden -translate-x-1/2 rounded border px-2 py-1 text-xs whitespace-nowrap shadow group-hover:block">
              {formatFecha(s.fecha)}: {formatMoneda(s.total)}
            </span>
          </div>
        ))}
      </div>
      <div className="text-muted-foreground mt-1 flex justify-between text-xs">
        <span>{formatFecha(serie[0].fecha)}</span>
        <span>Máximo {formatMoneda(max)}</span>
        <span>{formatFecha(serie[serie.length - 1].fecha)}</span>
      </div>
    </div>
  )
}

function Lista({ titulo, vacio, enlace, children }: { titulo: string; vacio: string; enlace?: string; children: ReactNode[] }) {
  return (
    <Card>
      <CardHeader>
        <CardTitle className="text-base">{enlace ? <Link to={enlace} className="hover:underline">{titulo}</Link> : titulo}</CardTitle>
      </CardHeader>
      <CardContent>{children.length === 0 ? <p className="text-muted-foreground text-sm">{vacio}</p> : <ul className="divide-y">{children}</ul>}</CardContent>
    </Card>
  )
}

function Fila({ nombre, detalle, monto }: { nombre: string; detalle: string; monto: string }) {
  return (
    <li className="flex items-baseline justify-between gap-2 py-2 text-sm">
      <span className="grid min-w-0 leading-tight">
        <span className="truncate">{nombre}</span>
        <span className="text-muted-foreground text-xs">{detalle}</span>
      </span>
      <span className="shrink-0 tabular-nums">{formatMoneda(monto)}</span>
    </li>
  )
}
