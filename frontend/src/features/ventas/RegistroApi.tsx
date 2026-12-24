import { useMutation, useQueryClient } from '@tanstack/react-query'
import { RotateCwIcon } from 'lucide-react'
import { toast } from 'sonner'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'

/**
 * Cotizaciones y notas de venta se guardan primero en el sistema y luego se registran en la API.
 * Si la API falló, se muestra el motivo y se puede reintentar sin repetir el documento. Es un aviso, no un error:
 * el documento vale igual en el sistema (se imprime y se factura sin la API).
 */
export function RegistroApi({
  registrado,
  error,
  puedeReintentar,
  reintentar,
  invalidar,
}: {
  registrado: boolean
  error: string | null | undefined
  puedeReintentar: boolean
  reintentar: () => Promise<unknown>
  invalidar: readonly (readonly unknown[])[]
}) {
  const queryClient = useQueryClient()
  const m = useMutation({
    mutationFn: reintentar,
    onSuccess: () => invalidar.forEach((queryKey) => queryClient.invalidateQueries({ queryKey })),
    onError: (e) => toast.error(mensajeError(e)),
  })
  if (!error) return null
  return (
    <Alert>
      <AlertTitle>{registrado ? 'La API de facturación no tiene el último cambio' : 'Sin copia en la API de facturación'}</AlertTitle>
      <AlertDescription>
        <p>{error} El documento está guardado y vale en el sistema; puede imprimirlo y usarlo con normalidad.</p>
        {puedeReintentar && (
          <Button size="sm" variant="outline" className="mt-2" disabled={m.isPending} onClick={() => m.mutate()}>
            <RotateCwIcon className={m.isPending ? 'animate-spin' : undefined} />
            Reintentar
          </Button>
        )}
      </AlertDescription>
    </Alert>
  )
}
