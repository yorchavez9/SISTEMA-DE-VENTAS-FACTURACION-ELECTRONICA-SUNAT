import type { ComponentType, ReactNode } from 'react'
import type { LucideIcon } from 'lucide-react'
import { Link } from 'react-router'
import { Area, AreaChart, Bar, BarChart, CartesianGrid, XAxis, YAxis } from 'recharts'
import {
  ActivityIcon,
  AlertTriangleIcon,
  ArrowDownRightIcon,
  BellRingIcon,
  BoxesIcon,
  CalendarDaysIcon,
  CalendarIcon,
  CalendarRangeIcon,
  CreditCardIcon,
  FileTextIcon,
  HandCoinsIcon,
  LandmarkIcon,
  PackageIcon,
  PiggyBankIcon,
  ShieldCheckIcon,
  ShoppingBagIcon,
  ShoppingCartIcon,
  StoreIcon,
  SunIcon,
  TagsIcon,
  TrendingUpIcon,
  UsersIcon,
  WalletIcon,
  ArrowUpRightIcon,
  CheckCircle2Icon,
  ChevronRightIcon,
  CircleSlashIcon,
  Clock3Icon,
  MinusIcon,
  PackageXIcon,
  ReceiptIcon,
  XCircleIcon,
  InboxIcon,
} from 'lucide-react'
import type { Dashboard } from '@/features/reportes/api'
import { METODOS } from '@/features/caja/api'
import { ESTADOS_SUNAT, TIPOS_COMPROBANTE, type EstadoSunat } from '@/features/ventas/api'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { ChartContainer, ChartLegend, ChartLegendContent, ChartTooltip, ChartTooltipContent, type ChartConfig } from '@/components/ui/chart'
import { cn } from '@/lib/utils'
import { formatCantidad, formatFechaHora, formatMoneda, plural } from '@/lib/format'
import { etiquetaFecha, variacion } from './periodos'
import { Dona } from './Dona'

const compacto = new Intl.NumberFormat('es-PE', { notation: 'compact', maximumFractionDigits: 1 })
/** S/ 1,234.50 hasta cinco cifras; luego S/ 12.3 mil. */
const compactoMoneda = (v: number) => (Math.abs(v) < 100_000 ? formatMoneda(v) : `S/ ${compacto.format(v)}`)
const porcentaje = (v: number) => `${v > 0 ? '+' : ''}${v.toLocaleString('es-PE', { maximumFractionDigits: 1 })} %`

/* ---------- Piezas comunes ---------- */

/** Icono de los bloques: color primario, sin fondo. */
export function Chip({ icono: Icono, className }: { icono: LucideIcon; className?: string }) {
  return <Icono className={cn('text-primary size-5 shrink-0', className)} aria-hidden />
}

/** Card con encabezado, acceso al detalle y contenido. */
export function Bloque({
  titulo,
  descripcion,
  enlace,
  icono,
  className,
  children,
}: {
  titulo: string
  descripcion?: ReactNode
  enlace?: string
  icono?: LucideIcon
  className?: string
  children: ReactNode
}) {
  return (
    <Card className={cn('animate-in fade-in-0 slide-in-from-bottom-1 duration-500', className)}>
      <CardHeader className="flex flex-row items-start justify-between gap-2 space-y-0">
        <div className="flex min-w-0 items-center gap-3">
          {icono && <Chip icono={icono} />}
          <div className="grid min-w-0 gap-1">
            <CardTitle>{titulo}</CardTitle>
            {descripcion && <CardDescription>{descripcion}</CardDescription>}
          </div>
        </div>
        {enlace && (
          <Link
            to={enlace}
            aria-label={`Ver detalle de ${titulo.toLowerCase()}`}
            className="focus-ring text-muted-foreground hover:bg-accent hover:text-foreground -mt-1 -mr-1 rounded-md p-1 transition-colors"
          >
            <ChevronRightIcon className="size-4" />
          </Link>
        )}
      </CardHeader>
      <CardContent className="flex-1">{children}</CardContent>
    </Card>
  )
}

/** Variación frente al periodo anterior. `inverso`: subir es malo (gastos). */
export function Delta({ actual, anterior, inverso = false, className }: { actual: string | number; anterior: string | number; inverso?: boolean; className?: string }) {
  const v = variacion(actual, anterior)
  if (v === null) return <span className={cn('text-muted-foreground text-xs whitespace-nowrap', className)}>Sin base previa</span>
  const plano = Math.abs(v) < 0.05
  const bueno = inverso ? v < 0 : v > 0
  const Icono = plano ? MinusIcon : v > 0 ? ArrowUpRightIcon : ArrowDownRightIcon

  return (
    <span
      className={cn(
        'inline-flex items-center gap-0.5 rounded-md px-1.5 py-0.5 text-xs font-medium tabular-nums',
        plano ? 'bg-muted text-muted-foreground' : bueno ? 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-400' : 'bg-destructive/10 text-destructive',
        className,
      )}
    >
      <Icono className="size-3.5" aria-hidden />
      {plano ? '0 %' : porcentaje(v)}
    </span>
  )
}

/** Estado vacío de un bloque: icono primario y texto, como el de las tablas. */
function Vacio({ children, icono: Icono = InboxIcon }: { children: ReactNode; icono?: LucideIcon }) {
  return (
    <div className="text-muted-foreground flex h-full min-h-24 flex-col items-center justify-center gap-2 text-center text-sm">
      <Icono className="text-primary size-6" aria-hidden />
      <p>{children}</p>
    </div>
  )
}

/** Lista con barra de proporción: un solo color, la longitud lleva el dato. */
function Ranking({
  filas,
  vacio,
}: {
  filas: { clave: string | number; nombre: string; detalle?: string; total: string }[]
  vacio: string
}) {
  if (!filas.length) return <Vacio>{vacio}</Vacio>
  const max = Math.max(...filas.map((f) => Math.abs(Number(f.total))), 1)

  return (
    <ol className="grid grid-cols-[minmax(0,1fr)] gap-3">
      {filas.map((f, i) => (
        <li key={f.clave} className="group grid grid-cols-[minmax(0,1fr)] gap-1.5">
          <div className="flex items-baseline gap-2 text-sm">
            <span className={cn('w-5 shrink-0 text-xs tabular-nums', i < 3 ? 'text-primary font-semibold' : 'text-muted-foreground')}>
              {i + 1}
            </span>
            <span className="min-w-0 flex-1 truncate" title={f.nombre}>
              {f.nombre}
            </span>
            <span className="font-medium tabular-nums">{formatMoneda(f.total)}</span>
          </div>
          <div className="ml-7 flex items-center gap-2">
            <div className="bg-muted h-1.5 flex-1 overflow-hidden rounded-full">
              <div
                className="bg-primary/80 group-hover:bg-primary h-full rounded-full transition-[width,background-color] duration-700"
                style={{ width: `${(Math.max(Number(f.total), 0) / max) * 100}%` }}
              />
            </div>
            {f.detalle && <span className="text-muted-foreground w-24 shrink-0 truncate text-right text-xs">{f.detalle}</span>}
          </div>
        </li>
      ))}
    </ol>
  )
}

/* ---------- Bloques ---------- */

const configSerie = {
  ventas: { label: 'Ventas', color: 'var(--primary)' },
  compras: { label: 'Compras', color: 'var(--muted-foreground)' },
} satisfies ChartConfig

/** Pieza principal: total del periodo, su comparación y la evolución de ventas (y compras). */
export function Principal({ d }: { d: Dashboard }) {
  const { actual, anterior } = d.ventas
  const margen = actual.utilidad !== undefined && Number(actual.base) > 0 ? (Number(actual.utilidad) / Number(actual.base)) * 100 : null
  const puntos = d.serie.puntos.map((p) => ({ clave: p.clave, ventas: Number(p.ventas), ...(p.compras !== undefined && { compras: Number(p.compras) }) }))
  const conCompras = d.compras !== null

  return (
    <Card className="animate-in fade-in-0 slide-in-from-bottom-1 gap-4 duration-500 md:col-span-2 xl:col-span-8 xl:row-span-2">
      <CardHeader className="grid gap-5 sm:grid-cols-[1fr_auto]">
        <div className="grid gap-2">
          <CardDescription className="flex items-center gap-2">
            <Chip icono={TrendingUpIcon} className="size-4" />
            Ventas del periodo
            {d.alcance === 'propias' && <Badge variant="outline">Solo sus ventas</Badge>}
          </CardDescription>
          <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
            <span className="text-4xl font-semibold tracking-tight tabular-nums sm:text-5xl">{formatMoneda(actual.total)}</span>
            <Delta actual={actual.total} anterior={anterior.total} />
          </div>
          <p className="text-muted-foreground text-xs">Frente a {formatMoneda(anterior.total)} del periodo anterior · montos en soles</p>
        </div>
        <dl className="grid grid-cols-3 gap-x-6 gap-y-3 self-end sm:grid-cols-1 sm:text-right">
          <Dato icono={ReceiptIcon} titulo="Comprobantes" valor={actual.documentos.toLocaleString('es-PE')} />
          <Dato icono={ShoppingBagIcon} titulo="Ticket promedio" valor={formatMoneda(actual.ticket)} />
          {margen !== null ? (
            <Dato icono={PiggyBankIcon} titulo="Utilidad" valor={formatMoneda(actual.utilidad!)} detalle={`${margen.toLocaleString('es-PE', { maximumFractionDigits: 1 })} % margen${actual.sin_costo ? ' *' : ''}`} />
          ) : (
            conCompras && <Dato icono={ShoppingCartIcon} titulo="Compras" valor={formatMoneda(d.compras!.actual.total)} />
          )}
        </dl>
      </CardHeader>
      <CardContent className="grid gap-2">
        <ChartContainer config={configSerie} className="aspect-auto h-64 w-full sm:h-72">
          <AreaChart data={puntos} margin={{ left: 4, right: 8, top: 8 }}>
            <CartesianGrid vertical={false} strokeOpacity={0.5} />
            <XAxis dataKey="clave" tickLine={false} axisLine={false} tickMargin={8} minTickGap={24} tickFormatter={etiquetaFecha} />
            <YAxis tickLine={false} axisLine={false} width={44} tickFormatter={(v: number) => compacto.format(v)} />
            <ChartTooltip
              cursor={{ strokeOpacity: 0.4 }}
              content={<ChartTooltipContent indicator="line" labelFormatter={(v) => etiquetaFecha(String(v))} formatter={valorTooltip} />}
            />
            {conCompras && (
              <Area dataKey="compras" type="monotone" stroke="var(--color-compras)" strokeWidth={1.5} strokeOpacity={0.7} fill="transparent" dot={false} />
            )}
            <Area dataKey="ventas" type="monotone" stroke="var(--color-ventas)" strokeWidth={2} fill="var(--color-ventas)" fillOpacity={0.1} dot={false} activeDot={{ r: 4, strokeWidth: 2 }} />
            {conCompras && <ChartLegend content={<ChartLegendContent />} />}
          </AreaChart>
        </ChartContainer>
        {actual.sin_costo && <p className="text-muted-foreground text-xs">* Hay productos vendidos sin costo registrado: la utilidad está sobrestimada.</p>}
      </CardContent>
    </Card>
  )
}

function valorTooltip(valor: unknown, nombre: unknown) {
  return (
    <div className="flex w-full items-center justify-between gap-4">
      <span className="text-muted-foreground">{configSerie[nombre as keyof typeof configSerie]?.label ?? String(nombre)}</span>
      <span className="font-medium tabular-nums">{formatMoneda(Number(valor))}</span>
    </div>
  )
}

function Dato({ icono: Icono, titulo, valor, detalle }: { icono: LucideIcon; titulo: string; valor: string; detalle?: string }) {
  return (
    <div className="grid gap-0.5">
      <dt className="text-muted-foreground flex items-center gap-1.5 text-xs sm:justify-end">
        <Icono className="text-primary size-3.5" aria-hidden />
        {titulo}
      </dt>
      <dd className="font-semibold tabular-nums">{valor}</dd>
      {detalle && <dd className="text-muted-foreground text-xs">{detalle}</dd>}
    </div>
  )
}

const ACUMULADOS = { hoy: 'Hoy', semana: 'Esta semana', mes: 'Este mes', anio: 'Este año' } as const
const ICONOS_ACUMULADO: Record<keyof typeof ACUMULADOS, LucideIcon> = { hoy: SunIcon, semana: CalendarDaysIcon, mes: CalendarRangeIcon, anio: CalendarIcon }

/** Ritmo de ventas a la fecha, cada tramo contra el equivalente anterior. No depende del periodo elegido. */
export function Ritmo({ d }: { d: Dashboard }) {
  return (
    <Bloque titulo="Ritmo de ventas" descripcion="A la fecha, frente al tramo anterior" icono={TrendingUpIcon} className="xl:col-span-4">
      <ul className="grid gap-1">
        {(Object.keys(ACUMULADOS) as (keyof typeof ACUMULADOS)[]).map((k) => {
          const a = d.acumulados[k]
          return (
            <li key={k} className="hover:bg-muted/60 -mx-2 flex items-center gap-3 rounded-md px-2 py-2 transition-colors">
              <Chip icono={ICONOS_ACUMULADO[k]} />
              <div className="grid min-w-0 flex-1">
                <span className="text-muted-foreground text-xs">{ACUMULADOS[k]}</span>
                <span className="font-semibold tabular-nums">{formatMoneda(a.total)}</span>
              </div>
              <span className="text-muted-foreground text-xs tabular-nums">{a.documentos} doc.</span>
              <Delta actual={a.total} anterior={a.anterior} />
            </li>
          )
        })}
      </ul>
    </Bloque>
  )
}

/** Lo que requiere que alguien actúe. */
export function Atencion({ d }: { d: Dashboard }) {
  const avisos: { icono: ComponentType<{ className?: string }>; texto: string; detalle: string; enlace: string; grave?: boolean }[] = []
  if (d.sunat && d.sunat.por_atender > 0)
    avisos.push({ icono: XCircleIcon, texto: `${d.sunat.por_atender} comprobante(s) rechazados o con error`, detalle: 'Revisar y corregir ante SUNAT', enlace: '/facturacion/monitor', grave: true })
  if (d.por_cobrar && Number(d.por_cobrar.vencido) > 0)
    avisos.push({ icono: Clock3Icon, texto: `${formatMoneda(d.por_cobrar.vencido)} por cobrar vencido`, detalle: 'Gestionar cobranza', enlace: '/cuentas/cobrar', grave: true })
  if (d.por_pagar && Number(d.por_pagar.vencido) > 0)
    avisos.push({ icono: Clock3Icon, texto: `${formatMoneda(d.por_pagar.vencido)} por pagar vencido`, detalle: 'Programar pagos', enlace: '/cuentas/pagar' })
  if (d.stock_bajo && d.stock_bajo.cantidad > 0)
    avisos.push({ icono: PackageXIcon, texto: `${d.stock_bajo.cantidad} producto(s) en stock mínimo`, detalle: 'Reponer inventario', enlace: '/inventario/stock' })
  if (d.sunat && d.sunat.en_proceso > 0)
    avisos.push({ icono: Clock3Icon, texto: `${d.sunat.en_proceso} comprobante(s) en proceso`, detalle: 'Esperando respuesta de SUNAT', enlace: '/facturacion/monitor' })

  return (
    <Bloque titulo="Requiere atención" icono={BellRingIcon} className="xl:col-span-4">
      {avisos.length === 0 ? (
        <div className="text-muted-foreground flex min-h-24 items-center justify-center gap-2 text-sm">
          <CheckCircle2Icon className="size-4 text-emerald-600 dark:text-emerald-400" /> Todo en orden
        </div>
      ) : (
        <ul className="grid gap-1">
          {avisos.map((a) => (
            <li key={a.texto}>
              <Link to={a.enlace} className="focus-ring hover:bg-muted/60 -mx-2 flex items-center gap-3 rounded-md px-2 py-2 transition-colors">
                <a.icono className="text-primary size-5 shrink-0" aria-hidden />
                <span className="grid min-w-0 flex-1">
                  <span className="truncate text-sm font-medium">{a.texto}</span>
                  <span className="text-muted-foreground text-xs">{a.detalle}</span>
                </span>
                <ChevronRightIcon className="text-muted-foreground size-4" />
              </Link>
            </li>
          ))}
        </ul>
      )}
    </Bloque>
  )
}

const ESTADOS = [
  { clave: 'aceptados', titulo: 'Aceptados', icono: CheckCircle2Icon, color: 'oklch(0.696 0.17 162.48)' },
  { clave: 'en_proceso', titulo: 'En proceso', icono: Clock3Icon, color: 'oklch(0.769 0.188 70.08)' },
  { clave: 'observados', titulo: 'Rechazados o con error', icono: AlertTriangleIcon, color: 'var(--destructive)' },
  { clave: 'anulados', titulo: 'Anulados', icono: CircleSlashIcon, color: 'var(--muted-foreground)' },
] as const

const enteros = (v: number) => v.toLocaleString('es-PE')

/** Estado ante SUNAT de los electrónicos del periodo: los colores son estados, siempre con icono y texto. */
export function Sunat({ s }: { s: NonNullable<Dashboard['sunat']> }) {
  const total = s.aceptados + s.en_proceso + s.observados + s.anulados
  const validos = total - s.anulados
  const tasa = validos > 0 ? `${((s.aceptados / validos) * 100).toLocaleString('es-PE', { maximumFractionDigits: 1 })} %` : '-'

  return (
    <Bloque titulo="Comprobantes electrónicos" descripcion={`Estado ante SUNAT · ${enteros(total)} emitidos`} enlace="/facturacion/monitor" icono={ShieldCheckIcon} className="xl:col-span-4">
      {total === 0 ? (
        <Vacio>No se emitieron comprobantes electrónicos.</Vacio>
      ) : (
        <Dona
          formato={enteros}
          centro={{ titulo: 'Aceptados', valor: tasa }}
          segmentos={ESTADOS.map((e) => ({ clave: e.clave, nombre: e.titulo, valor: s[e.clave], color: e.color, icono: e.icono }))}
        />
      )}
    </Bloque>
  )
}

/** Color fijo por entidad: no cambia aunque un filtro quite otras. */
const COLOR_TIPO: Record<string, string> = { '01': 'var(--chart-1)', '03': 'var(--chart-2)', NV: 'var(--chart-3)', '08': 'var(--chart-4)' }
const COLOR_METODO: Record<string, string> = {
  efectivo: 'var(--chart-1)',
  tarjeta: 'var(--chart-2)',
  yape: 'var(--chart-3)',
  plin: 'var(--chart-4)',
  transferencia: 'var(--chart-5)',
}

const configBarras = { total: { label: 'Total', color: 'var(--primary)' } } satisfies ChartConfig

/** Barras horizontales de un solo color con tooltip. */
function Barras({ filas, vacio }: { filas: { nombre: string; total: number; detalle?: string }[]; vacio: string }) {
  if (!filas.length) return <Vacio>{vacio}</Vacio>

  return (
    <ChartContainer config={configBarras} className="aspect-auto w-full" style={{ height: filas.length * 40 + 8 }}>
      <BarChart data={filas} layout="vertical" margin={{ left: 0, right: 8 }} barCategoryGap={10}>
        <XAxis type="number" hide />
        <YAxis type="category" dataKey="nombre" tickLine={false} axisLine={false} width={104} tickFormatter={(v: string) => (v.length > 15 ? `${v.slice(0, 14)}…` : v)} />
        <ChartTooltip
          cursor={{ fill: 'var(--muted)', opacity: 0.6 }}
          content={
            <ChartTooltipContent
              hideIndicator
              formatter={(v, _n, item) => (
                <div className="grid gap-0.5">
                  <span className="font-medium tabular-nums">{formatMoneda(Number(v))}</span>
                  {item.payload?.detalle && <span className="text-muted-foreground">{item.payload.detalle}</span>}
                </div>
              )}
            />
          }
        />
        <Bar dataKey="total" fill="var(--color-total)" radius={4} maxBarSize={22} />
      </BarChart>
    </ChartContainer>
  )
}

export function PorTipo({ d }: { d: Dashboard }) {
  const positivos = d.por_tipo.filter((t) => Number(t.total) > 0)
  const notas = d.por_tipo.filter((t) => Number(t.total) < 0)
  const neto = d.por_tipo.reduce((s, t) => s + Number(t.total), 0)

  return (
    <Bloque titulo="Por tipo de comprobante" descripcion="Ventas del periodo" enlace="/ventas/comprobantes" icono={FileTextIcon} className="xl:col-span-4">
      {positivos.length === 0 ? (
        <Vacio>Sin ventas en el periodo.</Vacio>
      ) : (
        <div className="grid gap-3">
          <Dona
            formato={compactoMoneda}
            centro={{ titulo: 'Neto', valor: compactoMoneda(neto) }}
            segmentos={positivos.map((t) => ({ clave: t.tipo, nombre: TIPOS_COMPROBANTE[t.tipo] ?? t.tipo, valor: Number(t.total), color: COLOR_TIPO[t.tipo] ?? 'var(--chart-5)' }))}
          />
          {notas.map((t) => (
            <p key={t.tipo} className="text-muted-foreground flex justify-between text-xs">
              <span>
                {TIPOS_COMPROBANTE[t.tipo]} ({t.documentos})
              </span>
              <span className="tabular-nums">{formatMoneda(t.total)}</span>
            </p>
          ))}
        </div>
      )}
    </Bloque>
  )
}

export function Metodos({ d }: { d: Dashboard }) {
  const total = d.metodos.reduce((s, m) => s + Number(m.total), 0)
  return (
    <Bloque titulo="Métodos de pago" descripcion="Neto cobrado en caja" enlace="/caja" icono={WalletIcon} className="xl:col-span-4">
      {d.metodos.length === 0 ? (
        <Vacio>Sin cobros en caja en el periodo.</Vacio>
      ) : (
        <Dona
          formato={compactoMoneda}
          centro={{ titulo: 'Cobrado', valor: compactoMoneda(total) }}
          segmentos={d.metodos.map((m) => ({
            clave: m.metodo,
            nombre: METODOS[m.metodo as keyof typeof METODOS] ?? m.metodo,
            valor: Number(m.total),
            color: COLOR_METODO[m.metodo] ?? 'var(--chart-5)',
          }))}
        />
      )}
    </Bloque>
  )
}

export function Sucursales({ filas }: { filas: NonNullable<Dashboard['por_sucursal']> }) {
  return (
    <Bloque titulo="Rendimiento por sucursal" icono={StoreIcon} className="xl:col-span-4">
      <Barras vacio="Sin ventas en el periodo." filas={filas.map((s) => ({ nombre: s.nombre, total: Number(s.total), detalle: plural(s.documentos, 'comprobante') }))} />
    </Bloque>
  )
}

export function TopProductos({ d }: { d: Dashboard }) {
  return (
    <Bloque
      titulo="Productos más vendidos"
      enlace={d.alcance === 'empresa' ? '/reportes/comerciales' : undefined}
      icono={PackageIcon}
     
      className="md:col-span-2 xl:col-span-5"
    >
      <Ranking
       
        vacio="Sin ventas en el periodo."
        filas={d.top_productos.map((p) => ({ clave: p.clave ?? p.nombre, nombre: p.nombre, total: p.total, detalle: `${formatCantidad(p.cantidad)} ${p.unidad}` }))}
      />
    </Bloque>
  )
}

export function Categorias({ d }: { d: Dashboard }) {
  return (
    <Bloque titulo="Categorías con más demanda" icono={TagsIcon} className="xl:col-span-3">
      <Ranking vacio="Sin ventas en el periodo." filas={d.categorias.map((c) => ({ clave: c.nombre, nombre: c.nombre, total: c.total }))} />
    </Bloque>
  )
}

export function Clientes({ d }: { d: Dashboard }) {
  return (
    <Bloque titulo="Clientes frecuentes" icono={UsersIcon} className="xl:col-span-4">
      <Ranking vacio="Sin ventas en el periodo." filas={d.top_clientes.map((c) => ({ clave: c.clave, nombre: c.nombre, total: c.total, detalle: plural(c.documentos, 'compra') }))} />
    </Bloque>
  )
}

/** Compras del periodo y saldos pendientes. */
export function Finanzas({ d }: { d: Dashboard }) {
  const filas = [
    d.compras && { icono: ShoppingCartIcon, titulo: 'Compras del periodo', valor: d.compras.actual.total, extra: <Delta actual={d.compras.actual.total} anterior={d.compras.anterior.total} inverso />, enlace: '/compras' },
    d.por_cobrar && {
      icono: HandCoinsIcon,
     
      titulo: 'Por cobrar',
      valor: d.por_cobrar.total,
      extra: <span className="text-muted-foreground text-xs">{d.por_cobrar.documentos} doc.</span>,
      enlace: '/cuentas/cobrar',
    },
    d.por_pagar && {
      icono: CreditCardIcon,
     
      titulo: 'Por pagar',
      valor: d.por_pagar.total,
      extra: <span className="text-muted-foreground text-xs">{d.por_pagar.documentos} doc.</span>,
      enlace: '/cuentas/pagar',
    },
  ].filter((f) => !!f)
  if (!filas.length) return null

  return (
    <Bloque titulo="Compras y saldos" icono={LandmarkIcon} className="xl:col-span-4">
      <ul className="grid gap-1">
        {filas.map((f) => (
          <li key={f.titulo}>
            <Link to={f.enlace} className="focus-ring hover:bg-muted/60 -mx-2 flex items-center gap-3 rounded-md px-2 py-2 transition-colors">
              <Chip icono={f.icono} />
              <span className="grid min-w-0 flex-1">
                <span className="text-muted-foreground text-xs">{f.titulo}</span>
                <span className="font-semibold tabular-nums">{formatMoneda(f.valor)}</span>
              </span>
              {f.extra}
            </Link>
          </li>
        ))}
      </ul>
    </Bloque>
  )
}

export function StockBajo({ s }: { s: NonNullable<Dashboard['stock_bajo']> }) {
  return (
    <Bloque titulo="Stock bajo" descripcion={s.cantidad > 0 ? `${s.cantidad} en o bajo el mínimo` : undefined} enlace="/inventario/stock" icono={BoxesIcon} className="xl:col-span-4">
      {s.productos.length === 0 ? (
        <Vacio icono={CheckCircle2Icon}>Ningún producto bajo su stock mínimo.</Vacio>
      ) : (
        <ul className="grid gap-3">
          {s.productos.map((p) => {
            const nivel = Number(p.stock_minimo) > 0 ? Math.min(Number(p.stock) / Number(p.stock_minimo), 1) : 0
            return (
              <li key={p.id} className="grid gap-1.5">
                <div className="flex items-baseline gap-2 text-sm">
                  <span className="min-w-0 flex-1 truncate" title={p.nombre}>
                    {p.nombre}
                  </span>
                  <span className="text-muted-foreground text-xs tabular-nums">
                    {formatCantidad(p.stock)} / {formatCantidad(p.stock_minimo)} {p.unidad}
                  </span>
                </div>
                <div className="bg-muted h-1.5 overflow-hidden rounded-full">
                  <div className={cn('h-full rounded-full', nivel === 0 ? 'bg-destructive' : 'bg-amber-500')} style={{ width: `${Math.max(nivel * 100, 3)}%` }} />
                </div>
              </li>
            )
          })}
        </ul>
      )}
    </Bloque>
  )
}

export function Recientes({ filas }: { filas: NonNullable<Dashboard['recientes']> }) {
  return (
    <Bloque titulo="Actividad reciente" enlace="/ventas/comprobantes" icono={ActivityIcon} className="md:col-span-2 xl:col-span-4">
      {filas.length === 0 ? (
        <Vacio>Aún no hay comprobantes.</Vacio>
      ) : (
        <ul className="grid gap-1">
          {filas.map((c) => {
            const estado = ESTADOS_SUNAT[c.sunat_estado as EstadoSunat]
            return (
              <li key={c.id} className="-mx-2 flex items-center gap-3 rounded-md px-2 py-1.5">
                <Chip icono={ReceiptIcon} />
                <span className="grid min-w-0 flex-1 leading-tight">
                  <span className="truncate text-sm font-medium">
                    {c.numero} <span className="text-muted-foreground font-normal">· {c.cliente_nombre}</span>
                  </span>
                  <span className="text-muted-foreground text-xs">{formatFechaHora(c.creado)}</span>
                </span>
                <span className="grid justify-items-end gap-0.5">
                  <span className={cn('text-sm font-medium tabular-nums', c.estado !== 'emitido' && 'text-muted-foreground line-through')}>{formatMoneda(c.total, c.moneda)}</span>
                  {estado && c.sunat_estado !== 'interno' && (
                    <Badge variant={estado.variante} className="h-4 px-1 text-[0.65rem]">
                      {estado.titulo}
                    </Badge>
                  )}
                </span>
              </li>
            )
          })}
        </ul>
      )}
    </Bloque>
  )
}
