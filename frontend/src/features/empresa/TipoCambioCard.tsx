import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Loader2Icon } from 'lucide-react'
import { empresaApi, empresaKeys } from './api'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoTexto } from '@/components/shared/Campos'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatFecha, hoyLima } from '@/lib/format'

const schema = z.object({
  fecha: z.string().min(1, 'Indique la fecha.'),
  venta: z.string().trim().regex(/^\d{1,2}(\.\d{1,4})?$/, 'Ej.: 3.7520'),
})

/** Tipo de cambio venta del día: sin él no se emite en dólares. La API de facturación no lo ofrece. */
export function TipoCambioCard() {
  const queryClient = useQueryClient()
  const editable = useSesion().puede('empresa.editar')
  const { data, error } = useQuery({ queryKey: empresaKeys.tiposCambio, queryFn: empresaApi.tiposCambio })
  const form = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema), defaultValues: { fecha: hoyLima(), venta: '' } })
  const deHoy = data?.find((t) => t.fecha === hoyLima())

  const guardar = useMutation({
    mutationFn: empresaApi.guardarTipoCambio,
    onSuccess: async () => {
      form.reset({ fecha: hoyLima(), venta: '' })
      toast.success('Tipo de cambio guardado.')
      await queryClient.invalidateQueries({ queryKey: empresaKeys.tiposCambio })
      await queryClient.invalidateQueries({ queryKey: ['ventas', 'opciones'] })
    },
    onError: (e) => {
      if (!aplicarErroresValidacion(e, form.setError)) toast.error(mensajeError(e))
    },
  })

  return (
    <Card className="max-w-3xl">
      <CardHeader>
        <CardTitle className="flex items-center gap-2">
          Tipo de cambio
          {data && <Badge variant={deHoy ? 'default' : 'outline'}>{deHoy ? `Hoy ${deHoy.venta}` : 'Sin registrar hoy'}</Badge>}
        </CardTitle>
        <CardDescription>
          Tipo de cambio venta (soles por dólar) del día. Es necesario para emitir en dólares; cada comprobante guarda el de su fecha.
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-4">
        {error && (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(error)}</AlertDescription>
          </Alert>
        )}
        {editable && (
          <form onSubmit={form.handleSubmit((v) => guardar.mutate(v))} noValidate className="grid items-start gap-4 sm:grid-cols-[1fr_1fr_auto]">
            <CampoTexto control={form.control} name="fecha" label="Fecha" type="date" max={hoyLima()} />
            <CampoTexto control={form.control} name="venta" label="Venta (S/ por US$)" inputMode="decimal" placeholder="3.7520" />
            <Button type="submit" className="sm:mt-6" disabled={guardar.isPending}>
              {guardar.isPending && <Loader2Icon className="animate-spin" />}
              Guardar
            </Button>
          </form>
        )}
        {data && data.length > 0 && (
          <table className="w-full text-sm">
            <thead className="text-muted-foreground">
              <tr className="border-b text-left">
                <th className="py-1 font-medium">Fecha</th>
                <th className="py-1 text-right font-medium">Venta</th>
                <th className="py-1 pl-4 font-medium">Registró</th>
              </tr>
            </thead>
            <tbody>
              {data.map((t) => (
                <tr key={t.id} className="border-b last:border-0">
                  <td className="py-1">{formatFecha(t.fecha)}</td>
                  <td className="py-1 text-right tabular-nums">{t.venta}</td>
                  <td className="py-1 pl-4 text-muted-foreground">{t.usuario?.name ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </CardContent>
    </Card>
  )
}
