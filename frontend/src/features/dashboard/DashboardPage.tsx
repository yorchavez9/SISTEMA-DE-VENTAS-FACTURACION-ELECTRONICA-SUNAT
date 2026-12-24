import { useEffect, useState, useSyncExternalStore } from 'react'
import { Link } from 'react-router'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { FileTextIcon, MonitorSmartphoneIcon, PlusIcon, RefreshCwIcon, ShoppingCartIcon, WifiOffIcon } from 'lucide-react'
import { useSesion } from '@/features/auth/sesion-context'
import { reportesApi, reportesKeys, type Dashboard, type FiltrosDashboard } from '@/features/reportes/api'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { cn } from '@/lib/utils'
import { mensajeError } from '@/lib/errors'
import { hoyLima } from '@/lib/format'
import { Atencion, Categorias, Clientes, Finanzas, Metodos, PorTipo, Principal, Recientes, Ritmo, StockBajo, Sucursales, Sunat, TopProductos } from './bloques'
import { hace, PERIODOS, rangoDe, type Periodo } from './periodos'

/** Cada minuto mientras la pestaña está visible; al volver a ella, React Query actualiza de inmediato. */
const REFRESCO = 60_000
const TODAS = 'todas'

export function DashboardPage() {
  const { sesion, empresa, puede } = useSesion()
  const [periodo, setPeriodo] = useState<Periodo>('mes')
  const [rango, setRango] = useState<[string, string]>(() => rangoDe('mes'))
  const [extra, setExtra] = useState<Pick<FiltrosDashboard, 'sucursal_id' | 'tipo' | 'moneda'>>({})
  const [desde, hasta] = periodo === 'rango' ? rango : rangoDe(periodo)
  const filtros: FiltrosDashboard = { desde, hasta, ...extra }
  const rangoValido = desde <= hasta

  const q = useQuery({
    queryKey: reportesKeys.dashboard(filtros),
    queryFn: () => reportesApi.dashboard(filtros),
    enabled: puede('dashboard.ver') && rangoValido,
    placeholderData: keepPreviousData,
    refetchInterval: REFRESCO,
    staleTime: REFRESCO / 2,
  })
  const d = q.data

  if (!puede('dashboard.ver')) {
    return (
      <div className="grid gap-1 pt-2">
        <h1 className="text-2xl font-semibold tracking-tight">Hola, {sesion?.user.name.split(' ')[0]}</h1>
        <p className="text-muted-foreground text-sm">Use el menú para empezar.</p>
      </div>
    )
  }

  return (
    <div className="grid gap-5">
      <header className="flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
        <div className="grid gap-1">
          <h1 className="text-2xl font-semibold tracking-tight">Hola, {sesion?.user.name.split(' ')[0]}</h1>
          <p className="text-muted-foreground text-sm">{empresa?.nombre_comercial ?? empresa?.razon_social}</p>
        </div>
        <Accesos />
      </header>

      <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Filtros del dashboard">
        <Tabs value={periodo} onValueChange={(v) => setPeriodo(v as Periodo)} className="max-w-full overflow-x-auto [scrollbar-width:none]">
          <TabsList className="h-9">
            {(Object.keys(PERIODOS) as Periodo[]).map((p) => (
              <TabsTrigger key={p} value={p} className="px-2.5">
                {PERIODOS[p]}
              </TabsTrigger>
            ))}
          </TabsList>
        </Tabs>
        {periodo === 'rango' && (
          <div className="flex items-center gap-1.5">
            <Input type="date" aria-label="Desde" className="w-37" value={rango[0]} max={hoyLima()} onChange={(e) => e.target.value && setRango([e.target.value, rango[1]])} />
            <span className="text-muted-foreground text-sm">a</span>
            <Input type="date" aria-label="Hasta" className="w-37" value={rango[1]} max={hoyLima()} onChange={(e) => e.target.value && setRango([rango[0], e.target.value])} />
          </div>
        )}
        {d && d.sucursales.length > 1 && (
          <Filtro
            etiqueta="Sucursal"
            valor={extra.sucursal_id ? String(extra.sucursal_id) : TODAS}
            opciones={[[TODAS, 'Todas las sucursales'], ...d.sucursales.map((s) => [String(s.id), s.nombre] as [string, string])]}
            alCambiar={(v) => setExtra({ ...extra, sucursal_id: v === TODAS ? undefined : Number(v) })}
          />
        )}
        <Filtro
          etiqueta="Tipo de comprobante"
          valor={extra.tipo ?? TODAS}
          opciones={[
            [TODAS, 'Todos los tipos'],
            ['01', 'Facturas'],
            ['03', 'Boletas'],
            ['NV', 'Notas de venta'],
          ]}
          alCambiar={(v) => setExtra({ ...extra, tipo: v === TODAS ? undefined : (v as FiltrosDashboard['tipo']) })}
        />
        <Filtro
          etiqueta="Moneda"
          valor={extra.moneda ?? TODAS}
          opciones={[
            [TODAS, 'Soles y dólares'],
            ['PEN', 'Solo en soles'],
            ['USD', 'Solo en dólares'],
          ]}
          alCambiar={(v) => setExtra({ ...extra, moneda: v === TODAS ? undefined : (v as FiltrosDashboard['moneda']) })}
        />
        <Sincronizacion q={q} />
      </div>

      {!rangoValido ? (
        <Alert variant="destructive">
          <AlertDescription>La fecha inicial no puede ser posterior a la final.</AlertDescription>
        </Alert>
      ) : q.error && !d ? (
        <Alert variant="destructive">
          <AlertDescription className="flex flex-wrap items-center gap-3">
            {mensajeError(q.error)}
            <Button size="sm" variant="outline" onClick={() => q.refetch()}>
              Reintentar
            </Button>
          </AlertDescription>
        </Alert>
      ) : !d ? (
        <Esqueleto />
      ) : (
        <Tablero d={d} actualizando={q.isPlaceholderData} />
      )}
    </div>
  )
}

/** Composición: la pieza principal domina; alrededor, lo que pide acción y luego el detalle. */
function Tablero({ d, actualizando }: { d: Dashboard; actualizando: boolean }) {
  return (
    <div className={cn('grid gap-4 transition-opacity md:grid-cols-2 xl:grid-cols-12', actualizando && 'opacity-60')} aria-busy={actualizando}>
      <Principal d={d} />
      <Ritmo d={d} />
      <Atencion d={d} />
      {d.sunat && <Sunat s={d.sunat} />}
      <PorTipo d={d} />
      <Metodos d={d} />
      <TopProductos d={d} />
      <Categorias d={d} />
      <Clientes d={d} />
      {d.por_sucursal && d.sucursales.length > 1 && <Sucursales filas={d.por_sucursal} />}
      <Finanzas d={d} />
      {d.stock_bajo && <StockBajo s={d.stock_bajo} />}
      {d.recientes && <Recientes filas={d.recientes} />}
    </div>
  )
}

function Filtro({ etiqueta, valor, opciones, alCambiar }: { etiqueta: string; valor: string; opciones: [string, string][]; alCambiar: (v: string) => void }) {
  return (
    <Select value={valor} onValueChange={alCambiar}>
      <SelectTrigger aria-label={etiqueta} className={cn('w-auto min-w-36', valor !== TODAS && 'text-primary')}>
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

function Accesos() {
  const { puede } = useSesion()
  const accesos = [
    { titulo: 'Nueva venta', ruta: '/ventas/nueva', icono: PlusIcon, permiso: 'ventas.crear', principal: true },
    { titulo: 'POS', ruta: '/pos', icono: MonitorSmartphoneIcon, permiso: 'pos.usar' },
    { titulo: 'Cotización', ruta: '/ventas/cotizaciones/nueva', icono: FileTextIcon, permiso: 'cotizaciones.crear' },
    { titulo: 'Compra', ruta: '/compras/nueva', icono: ShoppingCartIcon, permiso: 'compras.crear' },
  ].filter((a) => puede(a.permiso))

  return (
    <nav className="flex flex-wrap gap-2" aria-label="Accesos rápidos">
      {accesos.map((a) => (
        <Button key={a.ruta} asChild size="sm" variant={a.principal ? 'default' : 'outline'}>
          <Link to={a.ruta}>
            <a.icono className={a.principal ? undefined : 'text-primary'} />
            {a.titulo}
          </Link>
        </Button>
      ))}
    </nav>
  )
}

const suscribirRed = (cb: () => void) => {
  window.addEventListener('online', cb)
  window.addEventListener('offline', cb)
  return () => {
    window.removeEventListener('online', cb)
    window.removeEventListener('offline', cb)
  }
}

/** Estado de la conexión y de la última actualización, sin llamar la atención. */
function Sincronizacion({ q }: { q: { dataUpdatedAt: number; isFetching: boolean; isError: boolean; refetch: () => unknown } }) {
  const enLinea = useSyncExternalStore(suscribirRed, () => navigator.onLine)
  const [ahora, setAhora] = useState(() => Date.now())
  useEffect(() => {
    const t = setInterval(() => setAhora(Date.now()), 10_000)
    return () => clearInterval(t)
  }, [])

  const estado = !enLinea
    ? { punto: 'bg-muted-foreground', texto: 'Sin conexión' }
    : q.isError
      ? { punto: 'bg-destructive', texto: 'No se pudo actualizar' }
      : { punto: 'bg-emerald-500', texto: q.dataUpdatedAt ? `Actualizado ${hace(Math.max(ahora, q.dataUpdatedAt) - q.dataUpdatedAt)}` : 'Cargando…' }

  return (
    <div className="text-muted-foreground ml-auto flex items-center gap-1 text-xs" aria-live="polite">
      {enLinea ? (
        <span className="relative flex size-2">
          {!q.isError && <span className={cn('absolute inline-flex size-full animate-ping rounded-full opacity-50', estado.punto)} />}
          <span className={cn('relative inline-flex size-2 rounded-full', estado.punto)} />
        </span>
      ) : (
        <WifiOffIcon className="size-3.5" />
      )}
      <span className="ml-1">{estado.texto}</span>
      <Button variant="ghost" size="icon-sm" aria-label="Actualizar ahora" disabled={q.isFetching || !enLinea} onClick={() => q.refetch()}>
        <RefreshCwIcon className={cn(q.isFetching && 'animate-spin')} />
      </Button>
    </div>
  )
}

function Esqueleto() {
  return (
    <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-12" aria-busy>
      <Skeleton className="h-96 md:col-span-2 xl:col-span-8 xl:row-span-2 xl:h-auto" />
      <Skeleton className="h-56 xl:col-span-4" />
      <Skeleton className="h-56 xl:col-span-4" />
      {Array.from({ length: 6 }, (_, i) => (
        <Skeleton key={i} className="h-64 xl:col-span-4" />
      ))}
    </div>
  )
}
