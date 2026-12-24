import { Suspense } from 'react'
import { Navigate, NavLink, Outlet, useLocation, useNavigate } from 'react-router'
import { useSesion } from '@/features/auth/sesion-context'
import { Select, SelectContent, SelectGroup, SelectItem, SelectLabel, SelectTrigger, SelectValue } from '@/components/ui/select'
import { CargandoPagina } from '@/components/shared/CargandoPagina'
import { cn } from '@/lib/utils'
import { GRUPOS_AJUSTES, type SeccionAjustes } from './secciones'

/** Grupos con solo las secciones que el usuario puede abrir. */
function useGrupos() {
  const { puede } = useSesion()
  return GRUPOS_AJUSTES.map((g) => ({ ...g, secciones: g.secciones.filter((s) => puede(s.permiso)) })).filter((g) => g.secciones.length > 0)
}

/** La sección más específica que contiene la ruta actual (p. ej. /configuracion/roles/3 → Roles). */
function seccionActual(secciones: SeccionAjustes[], pathname: string) {
  return secciones.filter((s) => pathname === s.ruta || pathname.startsWith(`${s.ruta}/`)).sort((a, b) => b.ruta.length - a.ruta.length)[0]
}

/**
 * Configuración: navegación interna a la izquierda (o un selector en pantallas pequeñas) y una sola sección a la vez.
 * Las rutas y los permisos de cada sección no cambian; aquí solo se agrupan.
 */
export function ConfiguracionLayout() {
  const grupos = useGrupos()
  const { pathname } = useLocation()
  const navigate = useNavigate()
  const actual = seccionActual(
    grupos.flatMap((g) => g.secciones),
    pathname,
  )

  return (
    <div className="grid gap-6 lg:grid-cols-[14.5rem_minmax(0,1fr)] lg:gap-12">
      <aside className="lg:sticky lg:top-20 lg:self-start">
        <p className="text-muted-foreground mb-3 hidden px-2.5 text-xs font-medium tracking-wide uppercase lg:block">Configuración</p>

        {/* Pantallas pequeñas: un selector que dice siempre dónde está el usuario. */}
        <div className="lg:hidden">
          <Select value={actual?.ruta} onValueChange={(r) => navigate(r)}>
            <SelectTrigger className="w-full" aria-label="Sección de configuración">
              {actual ? (
                <span className="flex items-center gap-2">
                  <actual.icono className="text-muted-foreground" />
                  {actual.titulo}
                </span>
              ) : (
                <SelectValue placeholder="Elija una sección" />
              )}
            </SelectTrigger>
            <SelectContent>
              {grupos.map((g) => (
                <SelectGroup key={g.titulo}>
                  <SelectLabel>{g.titulo}</SelectLabel>
                  {g.secciones.map((s) => (
                    <SelectItem key={s.ruta} value={s.ruta}>
                      <s.icono />
                      {s.titulo}
                    </SelectItem>
                  ))}
                </SelectGroup>
              ))}
            </SelectContent>
          </Select>
        </div>

        <nav aria-label="Secciones de configuración" className="hidden gap-6 lg:grid">
          {grupos.map((g) => (
            <div key={g.titulo} className="grid gap-0.5">
              <p className="text-muted-foreground/80 px-2.5 pb-1 text-xs font-medium">{g.titulo}</p>
              {g.secciones.map((s) => (
                <NavLink
                  key={s.ruta}
                  to={s.ruta}
                  aria-current={actual?.ruta === s.ruta ? 'page' : undefined}
                  className={cn(
                    'focus-ring flex items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-sm transition-colors',
                    actual?.ruta === s.ruta ? 'bg-primary/10 text-primary font-medium' : 'text-muted-foreground hover:bg-accent hover:text-foreground',
                  )}
                >
                  <s.icono className="size-4 shrink-0" />
                  <span className="truncate">{s.titulo}</span>
                </NavLink>
              ))}
            </div>
          ))}
        </nav>
      </aside>

      <div
        key={actual?.ruta}
        className="animate-in fade-in-0 slide-in-from-bottom-1 @container grid min-w-0 grid-cols-1 content-start gap-2 duration-300 lg:max-w-4xl"
      >
        <Suspense fallback={<CargandoPagina />}>
          <Outlet />
        </Suspense>
      </div>
    </div>
  )
}

/** /configuracion abre la primera sección permitida. */
export function ConfiguracionInicio() {
  const grupos = useGrupos()
  const primera = grupos[0]?.secciones[0]
  return primera ? <Navigate to={primera.ruta} replace /> : null
}
