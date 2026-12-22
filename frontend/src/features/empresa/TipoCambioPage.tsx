import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Loader2Icon } from 'lucide-react'
import { empresaApi, empresaKeys } from './api'
import { useSesion } from '@/features/auth/sesion-context'
import { Carga, Estado, Seccion } from '@/features/configuracion/ajustes'
import { CampoTexto } from '@/components/shared/Campos'
import { PageHeader } from '@/components/shared/PageHeader'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatFecha, hoyLima } from '@/lib/format'

const schema = z.object({
  fecha: z.string().min(1, 'Indique la fecha.'),
  venta: z.string().trim().regex(/^\d{1,2}(\.\d{1,4})?$/, 'Hasta 4 decimales. Ej.: 3.7520'),
})

/** Tipo de cambio venta del día: sin él no se emite en dólares. La API de facturación no lo ofrece. */
export function TipoCambioPage() {
  const queryClient = useQueryClient()
  const editable = useSesion().puede('empresa.editar')
  const q = useQuery({ queryKey: empresaKeys.tiposCambio, queryFn: empresaApi.tiposCambio })
  const form = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema), defaultValues: { fecha: hoyLima(), venta: '' } })
  const deHoy = q.data?.find((t) => t.fecha === hoyLima())
  const fecha = useWatch({ control: form.control, name: 'fecha' })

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
    <>
      <PageHeader titulo="Tipo de cambio" descripcion="Soles por dólar del día. Es necesario para emitir comprobantes en dólares." />
      <Carga q={q}>
        {(lista) => (
          <>
            <Seccion
              titulo="Hoy"
              descripcion="Cada comprobante en dólares guarda el tipo de cambio de su fecha, así que corregirlo no altera lo ya emitido."
            >
              <div className="panel flex flex-wrap items-center justify-between gap-3 rounded-xl px-4 py-3.5">
                <div className="grid gap-0.5">
                  <span className="text-muted-foreground text-xs">Tipo de cambio venta de hoy</span>
                  <span className="text-2xl font-semibold tracking-tight tabular-nums">{deHoy ? `S/ ${deHoy.venta}` : '—'}</span>
                </div>
                <Estado activo={!!deHoy} si="Registrado" no="Sin registrar: no se puede vender en dólares" />
              </div>
              {editable && (
                <form onSubmit={form.handleSubmit((v) => guardar.mutate(v))} noValidate className="grid items-start gap-4 sm:grid-cols-[1fr_1fr_auto]">
                  <CampoTexto control={form.control} name="fecha" label="Fecha" type="date" max={hoyLima()} />
                  <CampoTexto control={form.control} name="venta" label="Soles por US$ 1" inputMode="decimal" placeholder="3.7520" />
                  <Button type="submit" className="sm:mt-[1.375rem]" disabled={guardar.isPending}>
                    {guardar.isPending && <Loader2Icon className="animate-spin" />}
                    {deHoy && fecha === hoyLima() ? 'Corregir' : 'Registrar'}
                  </Button>
                </form>
              )}
            </Seccion>

            <Seccion titulo="Historial" descripcion="Los últimos registrados y quién los ingresó.">
              {lista.length === 0 ? (
                <p className="text-muted-foreground text-sm">Aún no se registró ningún tipo de cambio.</p>
              ) : (
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Fecha</TableHead>
                      <TableHead className="text-right">Venta</TableHead>
                      <TableHead>Registró</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {lista.map((t) => (
                      <TableRow key={t.id}>
                        <TableCell>{formatFecha(t.fecha)}</TableCell>
                        <TableCell className="text-right tabular-nums">{t.venta}</TableCell>
                        <TableCell className="text-muted-foreground">{t.usuario?.name ?? '—'}</TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              )}
            </Seccion>
          </>
        )}
      </Carga>
    </>
  )
}
