import { Link } from 'react-router'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { reenviarVerificacion } from '@/features/auth/api'
import { useSesion } from '@/features/auth/sesion-context'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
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
  const prueba = cuenta.estado === 'trial' && es_propietario
  const sinConfirmar = es_propietario && !correo_verificado

  return (
    <>
      {cuenta.estado === 'vencida' && (
        <Alert variant="destructive">
          <AlertTitle>Suscripción vencida</AlertTitle>
          <AlertDescription>Puede consultar y descargar su información, pero no registrar cambios hasta renovar.</AlertDescription>
        </Alert>
      )}
      {(prueba || sinConfirmar) && (
        // Una sola franja delgada: los avisos informativos no deben empujar el trabajo hacia abajo.
        <div className="bg-muted/40 text-muted-foreground flex flex-wrap items-center gap-x-4 gap-y-1 rounded-lg border px-3 py-1.5 text-sm">
          {prueba && (
            <span>
              Prueba gratis hasta el {formatFecha(cuenta.vence)}.{' '}
              <Link to="/cuenta" className="text-primary font-medium underline-offset-4 hover:underline">
                Ver mi plan
              </Link>
            </span>
          )}
          {sinConfirmar && (
            <span className="flex flex-wrap items-center gap-x-2">
              Confirme su correo <span className="text-foreground hidden sm:inline">{email}</span>
              <button
                type="button"
                className="text-primary font-medium underline-offset-4 hover:underline disabled:opacity-50"
                onClick={() => reenviar.mutate()}
                disabled={reenviar.isPending}
              >
                Reenviar enlace
              </button>
            </span>
          )}
        </div>
      )}
    </>
  )
}
