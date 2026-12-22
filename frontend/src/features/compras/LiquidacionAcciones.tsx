import { useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { Loader2Icon } from 'lucide-react'
import { toast } from 'sonner'
import { CAUSALES_REVERSION, liquidacionesApi, liquidacionesKeys, type LiquidacionDetalle } from './liquidacionesApi'
import { cajaKeys, METODOS } from '@/features/caja/api'
import { inventarioKeys } from '@/features/inventario/api'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldDescription, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Textarea } from '@/components/ui/textarea'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatMoneda, hoyLima } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

/** Paga al vendedor el neto (valor menos renta retenida) con un egreso de la caja abierta. */
export function PagarLiquidacionDialog({ l, onCerrar }: { l: LiquidacionDetalle; onCerrar: () => void }) {
  const qc = useQueryClient()
  const clave = useRef(nuevaIdempotencyKey())
  const [metodo, setMetodo] = useState<string>('efectivo')
  const [referencia, setReferencia] = useState('')
  const m = useMutation({
    mutationFn: () => liquidacionesApi.pagar(l.id, { metodo, referencia: referencia.trim() || null }, clave.current),
    onSuccess: () => {
      toast.success(`Pago de ${l.numero} registrado.`)
      for (const queryKey of [liquidacionesKeys.todo, cajaKeys.todo]) void qc.invalidateQueries({ queryKey })
      onCerrar()
    },
    onError: (e) => {
      if (isAxiosError(e) && e.response && e.response.status < 500 && e.response.status !== 409) clave.current = nuevaIdempotencyKey()
      toast.error(mensajeError(e))
    },
  })
  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="sm:max-w-sm">
        <DialogHeader>
          <DialogTitle>Pagar {formatMoneda(l.neto ?? 0)}</DialogTitle>
          <DialogDescription>
            Neto de {l.numero} a {l.vendedor_nombre}: el valor menos la renta retenida. El IGV y la renta retenidos se pagan a SUNAT con el Formulario 617.
          </DialogDescription>
        </DialogHeader>
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault()
            m.mutate()
          }}
        >
          <Field>
            <FieldLabel htmlFor="metodo-liquidacion">Medio de pago</FieldLabel>
            <Select value={metodo} onValueChange={setMetodo}>
              <SelectTrigger id="metodo-liquidacion" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {Object.entries(METODOS).map(([v, t]) => (
                  <SelectItem key={v} value={v}>
                    {t}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <FieldDescription>Sale de su caja abierta.</FieldDescription>
          </Field>
          {metodo !== 'efectivo' && (
            <Field>
              <FieldLabel htmlFor="referencia-liquidacion">Referencia (opcional)</FieldLabel>
              <Input
                placeholder="Ej.: N.° de operación o cheque"
                id="referencia-liquidacion"
                maxLength={60}
                autoComplete="off"
                value={referencia}
                onChange={(e) => setReferencia(e.target.value)}
              />
            </Field>
          )}
          <DialogFooter>
            <Button type="submit" disabled={m.isPending}>
              {m.isPending && <Loader2Icon className="animate-spin" />}
              Registrar pago
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

/** Reversión (RR) ante SUNAT: sin pagos y dentro del plazo que valida la API. La mercadería sale del almacén. */
export function RevertirLiquidacionDialog({ l, onCerrar }: { l: LiquidacionDetalle; onCerrar: () => void }) {
  const qc = useQueryClient()
  const [causal, setCausal] = useState<string>('producto')
  const [motivo, setMotivo] = useState('')
  const m = useMutation({
    mutationFn: () => liquidacionesApi.revertir(l.id, { causal, motivo: motivo.trim() }),
    onSuccess: () => {
      toast.success(`Reversión de ${l.numero} enviada a SUNAT.`)
      for (const queryKey of [liquidacionesKeys.todo, inventarioKeys.todo]) void qc.invalidateQueries({ queryKey })
      onCerrar()
    },
    onError: (e) => toast.error(mensajeError(e)),
  })
  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Revertir {l.numero}</DialogTitle>
          <DialogDescription>
            Se informa a SUNAT en un resumen de reversiones (RR). Solo sin pagos y hasta el 5.º día. Lo que ingresó al almacén sale ahora; si SUNAT no la
            registra, vuelve.
          </DialogDescription>
        </DialogHeader>
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault()
            m.mutate()
          }}
        >
          <Field>
            <FieldLabel htmlFor="causal-reversion">Causal</FieldLabel>
            <Select value={causal} onValueChange={setCausal}>
              <SelectTrigger id="causal-reversion" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {Object.entries(CAUSALES_REVERSION).map(([v, t]) => (
                  <SelectItem key={v} value={v}>
                    {t}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </Field>
          <Field>
            <FieldLabel htmlFor="motivo-reversion">Motivo</FieldLabel>
            <Textarea
              placeholder="Explique por qué se revierte la liquidación"
              id="motivo-reversion"
              maxLength={250}
              value={motivo}
              onChange={(e) => setMotivo(e.target.value)}
            />
          </Field>
          <DialogFooter>
            <Button type="submit" variant="destructive" disabled={m.isPending || motivo.trim().length < 5}>
              {m.isPending && <Loader2Icon className="animate-spin" />}
              Revertir
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

/** IGV y renta retenidos del mes, para el Formulario 617: totales de la API y las liquidaciones del sistema. */
export function RetencionesDialog({ onCerrar }: { onCerrar: () => void }) {
  const [periodo, setPeriodo] = useState(hoyLima().slice(0, 7))
  const q = useQuery({
    queryKey: liquidacionesKeys.retenciones(periodo),
    queryFn: () => liquidacionesApi.retenciones(periodo),
    enabled: /^\d{4}-\d{2}$/.test(periodo),
  })
  const t = q.data?.totales
  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>Retenciones de liquidaciones (Formulario 617)</DialogTitle>
          <DialogDescription>Totales del periodo según la API de facturación.</DialogDescription>
        </DialogHeader>
        <Field className="max-w-44">
          <FieldLabel htmlFor="periodo-617">Periodo</FieldLabel>
          <Input id="periodo-617" type="month" value={periodo} max={hoyLima().slice(0, 7)} onChange={(e) => setPeriodo(e.target.value)} />
        </Field>
        {q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !q.data ? (
          <Skeleton className="h-40" />
        ) : (
          <div className="grid gap-4 text-sm">
            {t && (
              <dl className="grid gap-x-6 gap-y-2 tabular-nums sm:grid-cols-3">
                <Total titulo="Liquidaciones" valor={String(t.cantidad)} />
                <Total titulo="Base del IGV" valor={formatMoneda(t.base_imponible_igv)} />
                <Total titulo="IGV retenido" valor={formatMoneda(t.igv_retenido)} />
                <Total titulo="Base de la renta" valor={formatMoneda(t.base_renta)} />
                <Total titulo="Renta retenida" valor={formatMoneda(t.renta_retenida)} />
                <Total titulo="Neto a los vendedores" valor={formatMoneda(t.neto_pagado_vendedor)} />
              </dl>
            )}
            {q.data.nota && <p className="text-muted-foreground text-xs">{q.data.nota}</p>}
            {q.data.liquidaciones.length > 0 && (
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Liquidación</TableHead>
                    <TableHead>Vendedor</TableHead>
                    <TableHead className="text-right">IGV</TableHead>
                    <TableHead className="text-right">Renta</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {q.data.liquidaciones.map((l) => (
                    <TableRow key={l.id}>
                      <TableCell>
                        {l.numero}
                        <span className="text-muted-foreground block text-xs">{formatFecha(l.fecha_emision)}</span>
                      </TableCell>
                      <TableCell className="whitespace-normal">{`${l.vendedor_num_doc} · ${l.vendedor_nombre}`}</TableCell>
                      <TableCell className="text-right tabular-nums">{formatMoneda(l.igv)}</TableCell>
                      <TableCell className="text-right tabular-nums">{l.renta === null ? '—' : formatMoneda(l.renta)}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            )}
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}

function Total({ titulo, valor }: { titulo: string; valor: string }) {
  return (
    <div className="grid gap-0.5">
      <dt className="text-muted-foreground text-xs">{titulo}</dt>
      <dd className="font-medium">{valor}</dd>
    </div>
  )
}
