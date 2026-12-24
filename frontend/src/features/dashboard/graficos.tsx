import { Area, AreaChart, Bar, BarChart, CartesianGrid, XAxis, YAxis } from 'recharts'
import { ChartContainer, ChartLegend, ChartLegendContent, ChartTooltip, ChartTooltipContent, type ChartConfig } from '@/components/ui/chart'
import { formatMoneda } from '@/lib/format'
import { etiquetaFecha } from './periodos'

/* Gráficos del tablero. Viven aparte para que recharts se descargue en diferido (ver bloques.tsx). */

const compacto = new Intl.NumberFormat('es-PE', { notation: 'compact', maximumFractionDigits: 1 })

const configSerie = {
  ventas: { label: 'Ventas', color: 'var(--primary)' },
  compras: { label: 'Compras', color: 'var(--muted-foreground)' },
} satisfies ChartConfig

function valorTooltip(valor: unknown, nombre: unknown) {
  return (
    <div className="flex w-full items-center justify-between gap-4">
      <span className="text-muted-foreground">{configSerie[nombre as keyof typeof configSerie]?.label ?? String(nombre)}</span>
      <span className="font-medium tabular-nums">{formatMoneda(Number(valor))}</span>
    </div>
  )
}

/** Evolución de ventas (y compras) del periodo. */
export function SerieVentas({ puntos, conCompras }: { puntos: { clave: string; ventas: number; compras?: number }[]; conCompras: boolean }) {
  return (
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
        <Area
          dataKey="ventas"
          type="monotone"
          stroke="var(--color-ventas)"
          strokeWidth={2}
          fill="var(--color-ventas)"
          fillOpacity={0.1}
          dot={false}
          activeDot={{ r: 4, strokeWidth: 2 }}
        />
        {conCompras && <ChartLegend content={<ChartLegendContent />} />}
      </AreaChart>
    </ChartContainer>
  )
}

const configBarras = { total: { label: 'Total', color: 'var(--primary)' } } satisfies ChartConfig

/** Barras horizontales de un solo color con tooltip. */
export function BarrasGrafico({ filas }: { filas: { nombre: string; total: number; detalle?: string }[] }) {
  return (
    <ChartContainer config={configBarras} className="aspect-auto w-full" style={{ height: filas.length * 40 + 8 }}>
      <BarChart data={filas} layout="vertical" margin={{ left: 0, right: 8 }} barCategoryGap={10}>
        <XAxis type="number" hide />
        <YAxis
          type="category"
          dataKey="nombre"
          tickLine={false}
          axisLine={false}
          width={104}
          tickFormatter={(v: string) => (v.length > 15 ? `${v.slice(0, 14)}…` : v)}
        />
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
