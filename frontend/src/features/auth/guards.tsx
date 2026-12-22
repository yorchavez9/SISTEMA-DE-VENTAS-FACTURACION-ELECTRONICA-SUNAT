import { Suspense, type ReactNode } from 'react'
import { Navigate, Outlet, useLocation } from 'react-router'
import { useSesion } from './sesion-context'
import { PantallaCarga } from '@/components/shared/PantallaCarga'
import { SinAcceso } from '@/components/shared/SinAcceso'

/** Exige sesión iniciada. */
export function RequireAuth() {
  const { sesion, cargando } = useSesion()
  const location = useLocation()

  if (cargando) return <PantallaCarga />
  if (!sesion) return <Navigate to="/login" replace state={{ desde: location.pathname }} />
  return (
    <Suspense fallback={<PantallaCarga />}>
      <Outlet />
    </Suspense>
  )
}

/** Exige al menos uno de los permisos en la empresa activa. */
export function RequirePermiso({ permiso, children }: { permiso: string | string[]; children: ReactNode }) {
  const { puede } = useSesion()
  return puede(permiso) ? <>{children}</> : <SinAcceso />
}

/** Renderiza el contenido solo si el usuario tiene el permiso. */
export function Can({ permiso, children }: { permiso: string | string[]; children: ReactNode }) {
  const { puede } = useSesion()
  return puede(permiso) ? <>{children}</> : null
}
