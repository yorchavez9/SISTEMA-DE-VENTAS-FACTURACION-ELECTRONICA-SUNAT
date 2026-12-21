import { useState } from 'react'
import { Link } from 'react-router'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Loader2Icon, RefreshCwIcon } from 'lucide-react'
import { toast } from 'sonner'
import { ESTADOS_SUNAT, monitorApi, ventasKeys, type EstadoSunat } from './api'
import { TablaComprobantes } from './TablaComprobantes'
import { useSesion } from '@/features/auth/sesion-context'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { mensajeError } from '@/lib/errors'
import { formatFecha } from '@/lib/format'

const ABIERTOS: EstadoSunat[] = ['error', 'rechazado', 'por_enviar', 'pendiente', 'enviado']

export function MonitorPage() {
  const { puede } = useSesion()
  const queryClient = useQueryClient()
  const [estado, setEstado] = useState<EstadoSunat | null>(null)
  const monitor = useQuery({ queryKey: ventasKeys.monitor, queryFn: monitorApi.resumen, refetchInterval: 15_000, staleTime: 0 })
  const api = useQuery({ queryKey: [...ventasKeys.monitor, 'api'], queryFn: monitorApi.api, staleTime: 60_000 })
  const m = monitor.data
  const uso = api.data?.documentos_mes

  const reenviar = useMutation({
    mutationFn: monitorApi.reenviar,
    onSuccess: (n) => toast.success(n === 1 ? '1 comprobante en proceso.' : `${n} comprobantes en proceso.`),
    onError: (e) => toast.error(mensajeError(e)),
    onSettled: () => queryClient.invalidateQueries({ queryKey: ventasKeys.todo }),
  })

  return (
    <>
      <PageHeader
        titulo="Monitor SUNAT"
        descripcion={m?.mas_antiguo ? `Comprobantes que SUNAT aún no acepta. El más antiguo es del ${formatFecha(m.mas_antiguo)}.` : 'Comprobantes que SUNAT aún no acepta.'}
        acciones={
          <>
            {api.data?.sunat?.disponible !== undefined && (
              <Badge variant={api.data.sunat.disponible ? 'secondary' : 'destructive'}>SUNAT {api.data.sunat.disponible ? 'disponible' : 'no disponible'}</Badge>
            )}
            {uso && (
              <Badge variant="outline">
                {uso.unlimited || uso.limit === null ? `${uso.current} documentos este mes` : `${uso.current} de ${uso.limit} documentos este mes`}
              </Badge>
            )}
          </>
        }
      />
      {monitor.error && (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(monitor.error)}</AlertDescription>
        </Alert>
      )}
      {m?.cola_detenida && (
        <Alert variant="destructive">
          <AlertTitle>El envío automático está detenido</AlertTitle>
          <AlertDescription>Hay comprobantes en espera desde hace más de 5 minutos. Avise al administrador del sistema.</AlertDescription>
        </Alert>
      )}
      {m && (m.resumenes_con_problemas > 0 || m.boletas_fuera_de_plazo > 0) && (
        <Alert variant="destructive">
          <AlertTitle>Resúmenes diarios por revisar</AlertTitle>
          <AlertDescription>
            {[
              m.resumenes_con_problemas > 0 && `Resúmenes con error o rechazados: ${m.resumenes_con_problemas}.`,
              m.boletas_fuera_de_plazo > 0 && `Boletas fuera del plazo de 7 días: ${m.boletas_fuera_de_plazo}.`,
            ]
              .filter(Boolean)
              .join(' ')}{' '}
            {puede('facturacion.resumenes') && (
              <Link to="/facturacion/resumenes" className="font-medium underline">
                Ver resúmenes
              </Link>
            )}
          </AlertDescription>
        </Alert>
      )}
      <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
        {ABIERTOS.map((e) => (
          <button
            key={e}
            type="button"
            aria-pressed={estado === e}
            onClick={() => setEstado(estado === e ? null : e)}
            className="focus-visible:ring-ring rounded-xl text-left focus-visible:ring-2 focus-visible:outline-none"
          >
            <Card className={estado === e ? 'border-primary' : 'hover:bg-muted/50'}>
              <CardContent className="grid gap-1">
                <span className="text-muted-foreground text-sm">{ESTADOS_SUNAT[e].titulo}</span>
                <span className="text-2xl font-semibold tabular-nums">{m ? (m.conteos[e] ?? 0) : '…'}</span>
              </CardContent>
            </Card>
          </button>
        ))}
      </div>
      <TablaComprobantes
        filtros={{ sin_aceptar: 1, sunat_estado: estado ?? undefined }}
        vacio={estado ? 'No hay comprobantes en este estado.' : 'Todo está aceptado por SUNAT.'}
        toolbar={
          puede('facturacion.enviar') && (
            <Button className="ml-auto" variant="outline" disabled={!m?.por_reenviar || reenviar.isPending} onClick={() => reenviar.mutate()}>
              {reenviar.isPending ? <Loader2Icon className="animate-spin" /> : <RefreshCwIcon />}
              Enviar y actualizar pendientes{m?.por_reenviar ? ` (${m.por_reenviar})` : ''}
            </Button>
          )
        }
      />
    </>
  )
}
