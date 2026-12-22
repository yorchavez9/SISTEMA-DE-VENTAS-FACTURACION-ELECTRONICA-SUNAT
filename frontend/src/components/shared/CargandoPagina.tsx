import { Skeleton } from '@/components/ui/skeleton'

/** Mientras se descarga una página: la estructura de siempre, sin saltos. */
export function CargandoPagina() {
  return (
    <div className="grid gap-4" aria-busy aria-label="Cargando">
      <Skeleton className="h-8 w-52" />
      <Skeleton className="h-64 rounded-xl" />
    </div>
  )
}
