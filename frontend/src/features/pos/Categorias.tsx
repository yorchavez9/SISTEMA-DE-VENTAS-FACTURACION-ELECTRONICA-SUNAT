import { useEffect, useRef, useState } from 'react'
import { ChevronLeftIcon, ChevronRightIcon } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { cn } from '@/lib/utils'

interface Categoria {
  id: number | null
  nombre: string
}

/**
 * Fila de categorías del POS con desplazamiento horizontal: flechas a los lados cuando hay categorías ocultas,
 * rueda del mouse convertida en desplazamiento horizontal y la categoría elegida siempre a la vista.
 */
export function Categorias({ categorias, actual, onElegir }: { categorias: Categoria[]; actual: number | null; onElegir: (id: number | null) => void }) {
  const fila = useRef<HTMLDivElement>(null)
  const [lados, setLados] = useState({ izquierda: false, derecha: false })

  useEffect(() => {
    const el = fila.current
    if (!el) return
    const medir = () => setLados({ izquierda: el.scrollLeft > 1, derecha: el.scrollLeft + el.clientWidth < el.scrollWidth - 1 })
    // La rueda vertical mueve la fila solo si hay algo oculto; si no, la página se desplaza como siempre.
    const rueda = (e: WheelEvent) => {
      if (el.scrollWidth <= el.clientWidth || Math.abs(e.deltaX) > Math.abs(e.deltaY)) return
      e.preventDefault()
      el.scrollLeft += e.deltaY
    }
    medir()
    const observador = new ResizeObserver(medir)
    observador.observe(el)
    el.addEventListener('scroll', medir, { passive: true })
    el.addEventListener('wheel', rueda, { passive: false })
    return () => {
      observador.disconnect()
      el.removeEventListener('scroll', medir)
      el.removeEventListener('wheel', rueda)
    }
  }, [categorias.length])

  useEffect(() => {
    fila.current?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' })
  }, [actual])

  const mover = (sentido: 1 | -1) => {
    const el = fila.current
    if (el) el.scrollBy({ left: sentido * el.clientWidth * 0.7, behavior: 'smooth' })
  }

  return (
    <div className="flex min-w-0 flex-1 items-center gap-1">
      {lados.izquierda && (
        <Button
          type="button"
          variant="ghost"
          size="icon-sm"
          className="size-8 shrink-0 rounded-full"
          aria-label="Ver categorías anteriores"
          onClick={() => mover(-1)}
        >
          <ChevronLeftIcon />
        </Button>
      )}
      <div ref={fila} className="no-scrollbar -mx-1 flex min-w-0 flex-1 gap-1.5 overflow-x-auto px-1 py-0.5" role="tablist" aria-label="Categorías">
        {categorias.map((c) => (
          <button
            key={c.id ?? 'todo'}
            type="button"
            role="tab"
            aria-selected={actual === c.id}
            onClick={() => onElegir(c.id)}
            className={cn(
              'focus-ring h-8 shrink-0 rounded-full px-3.5 text-sm whitespace-nowrap transition-colors',
              actual === c.id ? 'bg-primary-solid font-medium text-white' : 'bg-muted text-muted-foreground hover:bg-accent hover:text-foreground',
            )}
          >
            {c.nombre}
          </button>
        ))}
      </div>
      {lados.derecha && (
        <Button type="button" variant="ghost" size="icon-sm" className="size-8 shrink-0 rounded-full" aria-label="Ver más categorías" onClick={() => mover(1)}>
          <ChevronRightIcon />
        </Button>
      )}
    </div>
  )
}
