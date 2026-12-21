import { Link } from 'react-router'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { reenviarVerificacion } from '@/features/auth/api'
import { useSesion } from '@/features/auth/sesion-context'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'
import { formatFecha } from '@/lib/format'

/** Suscripción vencida, prueba en curso y correo sin confirmar. */
export function AvisosCuenta() {
  const { sesion } = useSesion()
  const reenviar = useMutation({
    mutationFn: reenviarVerificacion,
    onSuccess: (m) => toast.success(m),
    onError: (e) => toast.error(mensajeError(e)),
  })
  const cuenta = sesion?.cuenta
  if (!cuenta) return null
  const { es_propietario, correo_verificado, email } = sesion.user

  return (
    <>
      {cuenta.estado === 'vencida' && (
        <Alert variant="destructive">
          <AlertTitle>Suscripción vencida</AlertTitle>
          <AlertDescription>Puede consultar y descargar su información, pero no registrar cambios hasta renovar.</AlertDescription>
        </Alert>
      )}
      {cuenta.estado === 'trial' && es_propietario && (
        <Alert>
          <AlertDescription>
            <span>
              Prueba gratis hasta el {formatFecha(cuenta.vence)}.{' '}
              <Link to="/cuenta" className="underline">
                Ver mi plan
              </Link>
            </span>
          </AlertDescription>
        </Alert>
      )}
      {es_propietario && !correo_verificado && (
        <Alert>
          <AlertDescription className="flex flex-wrap items-center gap-2">
            Confirme su correo {email} con el enlace que le enviamos.
            <Button variant="outline" size="sm" onClick={() => reenviar.mutate()} disabled={reenviar.isPending}>
              Reenviar
            </Button>
          </AlertDescription>
        </Alert>
      )}
    </>
  )
}
