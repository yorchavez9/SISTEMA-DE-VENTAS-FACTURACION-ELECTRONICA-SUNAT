import { useEffect, type ReactNode } from 'react'
import { Link, useBlocker } from 'react-router'
import { Loader2Icon, type LucideIcon } from 'lucide-react'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { cn } from '@/lib/utils'

/**
 * Bloque de ajustes: a la izquierda qué es y para qué sirve; a la derecha, sus campos.
 * Sin cards ni líneas: las secciones se separan con espacio y jerarquía tipográfica.
 * Las columnas dependen del ancho del bloque (container queries), no de la pantalla: en tablet la barra lateral
 * le quita espacio y un md: de pantalla dejaba los campos sin ancho. Dentro, use @md:/@xl: en lugar de md:.
 */
export function Seccion({
  titulo,
  descripcion,
  acciones,
  className,
  children,
}: {
  titulo: string
  descripcion?: ReactNode
  acciones?: ReactNode
  className?: string
  children: ReactNode
}) {
  return (
    <section className={cn('grid gap-x-10 gap-y-4 py-6 @2xl:grid-cols-[minmax(0,13rem)_minmax(0,1fr)]', className)}>
      <header className="grid content-start gap-1">
        <h2 className="text-[0.95rem] font-semibold tracking-tight">{titulo}</h2>
        {descripcion && <p className="text-muted-foreground text-sm text-pretty">{descripcion}</p>}
        {acciones && <div className="flex flex-wrap gap-2 pt-2">{acciones}</div>}
      </header>
      <div className="@container grid min-w-0 content-start gap-5">{children}</div>
    </section>
  )
}

/** Campos en dos columnas cuando el bloque tiene ancho; los largos ocupan las dos (`@md:col-span-2`). */
export function Campos({ children }: { children: ReactNode }) {
  return <div className="grid gap-5 @md:grid-cols-2">{children}</div>
}

/** Estado legible de un ajuste: punto + texto, nunca solo color. */
export function Estado({ activo, si, no }: { activo: boolean; si: string; no: string }) {
  return (
    <span className={cn('inline-flex items-center gap-1.5 text-xs font-medium', activo ? 'text-emerald-600 dark:text-emerald-400' : 'text-muted-foreground')}>
      <span className={cn('size-1.5 rounded-full', activo ? 'bg-emerald-500' : 'bg-muted-foreground/50')} aria-hidden />
      {activo ? si : no}
    </span>
  )
}

/**
 * Barra flotante con los cambios pendientes: aparece solo cuando hay algo sin guardar.
 * `onDescartar` vuelve a los valores guardados.
 */
export function BarraCambios({ visible, guardando, onDescartar }: { visible: boolean; guardando: boolean; onDescartar: () => void }) {
  if (!visible && !guardando) return null
  return (
    <div className="animate-in fade-in-0 slide-in-from-bottom-2 sticky bottom-4 z-10 mt-2 duration-200">
      <div className="bg-popover text-popover-foreground shadow-float flex flex-wrap items-center justify-between gap-3 rounded-xl px-4 py-3">
        <p className="flex items-center gap-2 text-sm">
          <span className="bg-primary size-2 rounded-full" aria-hidden />
          Tiene cambios sin guardar
        </p>
        <div className="flex gap-2">
          <Button type="button" variant="ghost" size="sm" onClick={onDescartar} disabled={guardando}>
            Descartar
          </Button>
          <Button type="submit" size="sm" disabled={guardando}>
            {guardando && <Loader2Icon className="animate-spin" />}
            Guardar cambios
          </Button>
        </div>
      </div>
    </div>
  )
}

/** Avisa antes de salir de la sección (o cerrar la pestaña) con cambios sin guardar. */
export function ProtegerCambios({ pendientes }: { pendientes: boolean }) {
  const blocker = useBlocker(({ currentLocation, nextLocation }) => pendientes && currentLocation.pathname !== nextLocation.pathname)

  useEffect(() => {
    if (!pendientes) return
    const avisar = (e: BeforeUnloadEvent) => e.preventDefault()
    window.addEventListener('beforeunload', avisar)
    return () => window.removeEventListener('beforeunload', avisar)
  }, [pendientes])

  return (
    <AlertDialog open={blocker.state === 'blocked'} onOpenChange={(v) => !v && blocker.reset?.()}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>¿Salir sin guardar?</AlertDialogTitle>
          <AlertDialogDescription>Los cambios de esta sección se perderán.</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogCancel>Seguir editando</AlertDialogCancel>
          <AlertDialogAction variant="destructive" onClick={() => blocker.proceed?.()}>
            Salir sin guardar
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  )
}

/** Cuando una sección depende de otra que aún no está lista. */
export function Requisito({ icono: Icono, titulo, descripcion, enlace }: { icono: LucideIcon; titulo: string; descripcion: string; enlace?: { texto: string; ruta: string } }) {
  return (
    <div className="panel grid justify-items-center gap-3 rounded-xl px-6 py-12 text-center">
      <span className="bg-primary/10 text-primary grid size-11 place-items-center rounded-xl">
        <Icono className="size-5" />
      </span>
      <div className="grid gap-1">
        <p className="font-medium">{titulo}</p>
        <p className="text-muted-foreground max-w-md text-sm text-pretty">{descripcion}</p>
      </div>
      {enlace && (
        <Button asChild size="sm">
          <Link to={enlace.ruta}>{enlace.texto}</Link>
        </Button>
      )}
    </div>
  )
}

/** Estados de carga y error de una sección; muestra el contenido cuando hay datos. */
export function Carga<T>({ q, children }: { q: { data: T | undefined; error: unknown; isPending: boolean }; children: (datos: T) => ReactNode }) {
  if (q.error)
    return (
      <Alert variant="destructive">
        <AlertDescription>{mensajeError(q.error)}</AlertDescription>
      </Alert>
    )
  if (q.isPending || q.data === undefined)
    return (
      <div className="grid gap-8 py-6" aria-busy>
        {[0, 1].map((i) => (
          <div key={i} className="grid gap-4 md:grid-cols-[13rem_1fr]">
            <Skeleton className="h-5 w-32" />
            <Skeleton className="h-24" />
          </div>
        ))}
      </div>
    )
  return <>{children(q.data)}</>
}
