import { useState, type ComponentType } from 'react'
import { Cell, Pie, PieChart } from 'recharts'
import { ChartContainer } from '@/components/ui/chart'
import { cn } from '@/lib/utils'

export interface Segmento {
  clave: string
  nombre: string
  valor: number
  /** Color fijo de la entidad (no de su posición), para que un filtro no la repinte. */
  color: string
  icono?: ComponentType<{ className?: string }>
}

/**
 * Dona interactiva: al pasar sobre un segmento o su fila de la leyenda se resalta y el centro muestra su valor.
 * La leyenda lleva nombre, valor y porcentaje: la identidad nunca depende solo del color.
 */
export function Dona({ segmentos, formato, centro }: { segmentos: Segmento[]; formato: (v: number) => string; centro: { titulo: string; valor: string } }) {
  const [activo, setActivo] = useState<number | null>(null)
  const visibles = segmentos.filter((s) => s.valor > 0)
  const total = visibles.reduce((t, s) => t + s.valor, 0)
  const sel = activo !== null ? visibles[activo] : undefined
  const pct = (v: number) => (total > 0 ? `${((v / total) * 100).toLocaleString('es-PE', { maximumFractionDigits: 1 })} %` : '0 %')

  // La leyenda va al lado de la dona solo si la tarjeta tiene ancho (container query): en tablet van dos tarjetas
  // por fila y, con un breakpoint de pantalla, la leyenda quedaba cortada.
  return (
    <div className="@container">
      <div className="grid items-center gap-4 @sm:grid-cols-[10rem_minmax(0,1fr)]">
        <div className="relative mx-auto size-40">
          <ChartContainer config={{}} className="aspect-square size-40">
            <PieChart>
              <Pie
                data={visibles}
                dataKey="valor"
                nameKey="nombre"
                innerRadius={52}
                outerRadius={76}
                paddingAngle={visibles.length > 1 ? 2 : 0}
                cornerRadius={4}
                stroke="none"
                startAngle={90}
                endAngle={-270}
                animationDuration={700}
                onMouseEnter={(_, i) => setActivo(i)}
                onMouseLeave={() => setActivo(null)}
              >
                {visibles.map((s, i) => (
                  <Cell
                    key={s.clave}
                    fill={s.color}
                    className="cursor-pointer outline-none transition-opacity duration-200"
                    opacity={activo === null || activo === i ? 1 : 0.3}
                  />
                ))}
              </Pie>
            </PieChart>
          </ChartContainer>
          <div className="pointer-events-none absolute inset-0 grid place-content-center text-center" aria-live="polite">
            <span className="text-muted-foreground max-w-24 truncate text-xs">{sel ? sel.nombre : centro.titulo}</span>
            <span className="text-lg leading-tight font-semibold tabular-nums">{sel ? formato(sel.valor) : centro.valor}</span>
            {sel && <span className="text-muted-foreground text-xs tabular-nums">{pct(sel.valor)}</span>}
          </div>
        </div>
        <ul className="grid gap-0.5">
          {visibles.map((s, i) => (
            <li
              key={s.clave}
              onMouseEnter={() => setActivo(i)}
              onMouseLeave={() => setActivo(null)}
              className={cn('-mx-2 flex items-center gap-2 rounded-md px-2 py-1.5 text-sm transition-colors', activo === i && 'bg-muted/70')}
            >
              <span className="size-2.5 shrink-0 rounded-sm" style={{ background: s.color }} aria-hidden />
              {s.icono && <s.icono className="text-muted-foreground size-3.5 shrink-0" />}
              <span className="min-w-0 flex-1 truncate">{s.nombre}</span>
              <span className="font-medium tabular-nums">{formato(s.valor)}</span>
              <span className="text-muted-foreground w-12 text-right text-xs tabular-nums">{pct(s.valor)}</span>
            </li>
          ))}
        </ul>
      </div>
    </div>
  )
}
