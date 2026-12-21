import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Loader2Icon } from 'lucide-react'
import { toast } from 'sonner'
import { z } from 'zod'
import { cajaApi, cajaKeys, type CajaActual } from './api'
import { ventasKeys } from '@/features/ventas/api'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'

const schema = z.object({
  caja_id: z.string().min(1, 'Seleccione.'),
  monto_apertura: z.string().regex(/^\d{1,9}(\.\d{1,2})?$/, 'Use hasta 2 decimales.'),
})
type Valores = z.infer<typeof schema>

export function AbrirTurno({ cajas }: { cajas: CajaActual['cajas'] }) {
  const { puede } = useSesion()
  const queryClient = useQueryClient()
  const libres = cajas.filter((c) => c.ocupada_por === null)
  const ocupadas = cajas.filter((c) => c.ocupada_por !== null)
  const form = useForm<Valores>({
    resolver: zodResolver(schema),
    defaultValues: { caja_id: libres.length === 1 ? String(libres[0].id) : '', monto_apertura: '0' },
  })
  const abrir = useMutation({
    mutationFn: (v: Valores) => cajaApi.abrir({ caja_id: Number(v.caja_id), monto_apertura: v.monto_apertura }),
    onSuccess: () => toast.success('Turno abierto.'),
    onError: (e) => {
      if (!aplicarErroresValidacion(e, form.setError)) toast.error(mensajeError(e))
    },
    onSettled: () => {
      queryClient.invalidateQueries({ queryKey: cajaKeys.todo })
      queryClient.invalidateQueries({ queryKey: ventasKeys.opciones })
    },
  })

  if (!puede('caja.abrir'))
    return (
      <Alert>
        <AlertDescription>No tiene un turno abierto y su rol no puede abrir caja. Pida el permiso al administrador.</AlertDescription>
      </Alert>
    )

  return (
    <Card className="max-w-md">
      <CardHeader>
        <CardTitle>Abrir turno</CardTitle>
        <CardDescription>Cuente el efectivo con el que empieza. Sus ventas al contado se registrarán en esta caja.</CardDescription>
      </CardHeader>
      <CardContent>
        {libres.length === 0 ? (
          <p className="text-muted-foreground text-sm">
            {ocupadas.length > 0
              ? `No hay cajas libres. ${ocupadas.map((c) => `${c.nombre}: ${c.ocupada_por}`).join('. ')}.`
              : 'No hay cajas activas. Créelas en Configuración > Sucursales y series.'}
          </p>
        ) : (
          <form onSubmit={form.handleSubmit((v) => abrir.mutate(v))} noValidate className="grid gap-4">
            <CampoSelect
              control={form.control}
              name="caja_id"
              label="Caja"
              opciones={libres.map((c) => ({ value: String(c.id), label: `${c.nombre} · ${c.sucursal.nombre}` }))}
            />
            <CampoTexto control={form.control} name="monto_apertura" label="Efectivo inicial (S/)" inputMode="decimal" autoComplete="off" />
            <Button type="submit" disabled={abrir.isPending}>
              {abrir.isPending && <Loader2Icon className="animate-spin" />}
              Abrir turno
            </Button>
          </form>
        )}
      </CardContent>
    </Card>
  )
}
