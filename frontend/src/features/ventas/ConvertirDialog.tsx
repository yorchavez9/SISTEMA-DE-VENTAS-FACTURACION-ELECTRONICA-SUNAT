import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Loader2Icon } from 'lucide-react'
import { toast } from 'sonner'
import { FACTURA, TIPOS_COMPROBANTE, ventasApi, ventasKeys, type Comprobante } from './api'
import { BuscadorCliente, type ClienteVenta } from './Selectores'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldLabel } from '@/components/ui/field'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { formatMoneda } from '@/lib/format'

export function ConvertirDialog({ c, onCerrar }: { c: Comprobante; onCerrar: () => void }) {
  const queryClient = useQueryClient()
  const opciones = useQuery({ queryKey: ventasKeys.opciones, queryFn: ventasApi.opciones, staleTime: 0 })
  const series = opciones.data?.puede_emitir ? opciones.data.series.filter((s) => s.sucursal_id === c.sucursal_id) : []
  const [cliente, setCliente] = useState<ClienteVenta | null>(
    c.tercero_id ? { id: c.tercero_id, tipo_doc: c.cliente_tipo_doc, num_doc: c.cliente_num_doc, razon_social: c.cliente_nombre } : null,
  )
  const [elegida, setElegida] = useState<string | null>(null)
  const [envio, setEnvio] = useState<string | null>(null)
  const serie = series.find((s) => String(s.id) === elegida) ?? series.find((s) => (s.tipo_comprobante === FACTURA) === (c.cliente_tipo_doc === '6')) ?? series[0]
  const factura = serie?.tipo_comprobante === FACTURA
  const envioModo = envio ?? opciones.data?.boleta_envio ?? 'individual'
  const sinRuc = factura && cliente?.tipo_doc !== '6'

  const m = useMutation({
    mutationFn: () => ventasApi.convertir(c.id, { serie_id: serie.id, tercero_id: cliente?.id ?? null, envio_modo: factura ? null : envioModo }),
    onSuccess: (r) => {
      toast.success(`${c.numero} ahora es ${TIPOS_COMPROBANTE[r.tipo_comprobante].toLowerCase()} ${r.numero}.`)
      onCerrar()
    },
    onError: (e) => toast.error(mensajeError(e)),
    onSettled: () => queryClient.invalidateQueries({ queryKey: ventasKeys.todo }),
  })

  return (
    <Dialog open onOpenChange={(v) => !v && !m.isPending && onCerrar()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Convertir {c.numero} en comprobante</DialogTitle>
          <DialogDescription>
            Por {formatMoneda(c.total)}, con fecha de hoy. El stock y el cobro ya registrados no cambian. Se enviará a SUNAT y no se puede deshacer.
          </DialogDescription>
        </DialogHeader>
        {opciones.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(opciones.error)}</AlertDescription>
          </Alert>
        ) : !opciones.data ? (
          <Skeleton className="h-32" />
        ) : !serie ? (
          <Alert>
            <AlertDescription>Necesita la API de facturación conectada y una serie de boleta o factura sincronizada en esta sucursal.</AlertDescription>
          </Alert>
        ) : (
          <div className="grid gap-4">
            <Field>
              <FieldLabel htmlFor="serie">Comprobante</FieldLabel>
              <Select value={String(serie.id)} onValueChange={setElegida}>
                <SelectTrigger id="serie" className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {series.map((s) => (
                    <SelectItem key={s.id} value={String(s.id)}>
                      {TIPOS_COMPROBANTE[s.tipo_comprobante]} {s.serie}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </Field>
            <Field>
              <FieldLabel htmlFor="cliente-convertir">Cliente</FieldLabel>
              <div className="flex">
                <BuscadorCliente id="cliente-convertir" cliente={cliente} vacio={factura ? 'Seleccione un cliente con RUC' : 'Consumidor final'} onElegir={setCliente} />
              </div>
              {sinRuc && <p className="text-destructive text-sm">La factura necesita un cliente con RUC.</p>}
            </Field>
            {!factura && (
              <Field>
                <FieldLabel htmlFor="envio">Envío a SUNAT</FieldLabel>
                <Select value={envioModo} onValueChange={setEnvio}>
                  <SelectTrigger id="envio" className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="individual">Individual</SelectItem>
                    <SelectItem value="resumen">Resumen diario</SelectItem>
                  </SelectContent>
                </Select>
              </Field>
            )}
          </div>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={onCerrar} disabled={m.isPending}>
            Cancelar
          </Button>
          <Button disabled={!serie || sinRuc || m.isPending} onClick={() => m.mutate()}>
            {m.isPending && <Loader2Icon className="animate-spin" />}
            Emitir {serie && (factura ? 'factura' : 'boleta')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
