import { useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { Loader2Icon } from 'lucide-react'
import { toast } from 'sonner'
import { comprasApi, comprasKeys, EXCLUSIONES_RETENCION } from './api'
import { cajaKeys, METODOS, type Metodo } from '@/features/caja/api'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatMoneda } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

const RETENER = 'retener'
const importe = /^\d{1,9}(\.\d{1,2})?$/

/**
 * Paga en una sola operación varias facturas de un proveedor. A las sujetas a retención se les retiene
 * en un solo comprobante (como el ejemplo «Crear retención múltiples documentos» de la API).
 */
export function PagarVariasDialog({ proveedor, inicial, onCerrar }: { proveedor: { id: number; nombre: string }; inicial: number; onCerrar: () => void }) {
  const queryClient = useQueryClient()
  const clave = useRef({ datos: '', valor: '' })
  const q = useQuery({
    queryKey: [...comprasKeys.porPagar, 'proveedor', proveedor.id],
    queryFn: () => comprasApi.porPagar({ tercero_id: proveedor.id, per_page: 100, sort: 'fecha_vencimiento' }),
    staleTime: 0,
  })
  // null = aún sin tocar: empieza marcada la factura desde la que se abrió, por su saldo.
  const [elegidas, setElegidas] = useState<Record<number, string> | null>(null)
  const [metodo, setMetodo] = useState<Metodo>('transferencia')
  const [referencia, setReferencia] = useState('')
  const [sinRetencion, setSinRetencion] = useState(RETENER)
  const filas = q.data?.data ?? []
  const valores: Record<number, string> = elegidas ?? Object.fromEntries(filas.filter((f) => f.id === inicial).map((f) => [f.id, f.saldo]))
  const items = Object.entries(valores).map(([id, imp]) => ({ id: Number(id), importe: imp.trim() }))
  const invalidas = items.filter(
    (i) => !importe.test(i.importe) || Number(i.importe) <= 0 || Number(i.importe) > Number(filas.find((f) => f.id === i.id)?.saldo ?? 0),
  )
  const total = items.reduce((s, i) => s + (Number(i.importe) || 0), 0)

  const m = useMutation({
    mutationFn: async () => {
      const entrada = { compras: items, metodo, referencia: referencia.trim() || null, sin_retencion: sinRetencion === RETENER ? null : sinRetencion }
      // Reintentar lo mismo conserva la clave: no se paga dos veces.
      const datos = JSON.stringify(entrada)
      if (clave.current.datos !== datos) clave.current = { datos, valor: nuevaIdempotencyKey() }
      await comprasApi.pagarVarias(entrada, clave.current.valor)
    },
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: comprasKeys.todo })
      queryClient.invalidateQueries({ queryKey: cajaKeys.todo })
      toast.success(`Se pagaron ${items.length} facturas.`)
      onCerrar()
    },
    onError: (e) => {
      if (isAxiosError(e) && e.response && e.response.status < 500 && e.response.status !== 409) clave.current = { datos: '', valor: '' }
      toast.error(mensajeError(e))
    },
  })

  const marcar = (id: number, saldo: string, si: boolean) => {
    setElegidas(si ? { ...valores, [id]: saldo } : Object.fromEntries(Object.entries(valores).filter(([k]) => Number(k) !== id)))
  }

  return (
    <Dialog open onOpenChange={(v) => !v && !m.isPending && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>Pagar varias facturas</DialogTitle>
          <DialogDescription>
            {proveedor.nombre}. Un movimiento de caja por factura; a las sujetas a retención se les retiene en un solo comprobante.
          </DialogDescription>
        </DialogHeader>
        {q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !q.data ? (
          <Skeleton className="h-40" />
        ) : (
          <div className="grid gap-4 text-sm">
            <div className="grid gap-2">
              {filas.map((f) => {
                const marcada = f.id in valores
                return (
                  <div key={f.id} className="grid grid-cols-[auto_1fr_8rem] items-center gap-3 panel rounded-lg p-2">
                    <Checkbox id={`f-${f.id}`} checked={marcada} onCheckedChange={(v) => marcar(f.id, f.saldo, v === true)} aria-label={`Pagar ${f.numero}`} />
                    <Label htmlFor={`f-${f.id}`} className="grid gap-0.5 font-normal">
                      <span className="font-medium">{f.numero}</span>
                      <span className="text-muted-foreground text-xs">
                        Vence {formatFecha(f.fecha_vencimiento)} · se debe {formatMoneda(f.saldo)}
                      </span>
                    </Label>
                    <Input
                      inputMode="decimal"
                      autoComplete="off"
                      placeholder="0.00"
                      aria-label={`Importe a cancelar de ${f.numero}`}
                      disabled={!marcada}
                      value={valores[f.id] ?? ''}
                      aria-invalid={invalidas.some((i) => i.id === f.id)}
                      onChange={(e) => setElegidas({ ...valores, [f.id]: e.target.value })}
                    />
                  </div>
                )
              })}
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="grid gap-1.5">
                <Label>Medio</Label>
                <Select value={metodo} onValueChange={(v) => setMetodo(v as Metodo)}>
                  <SelectTrigger className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {Object.entries(METODOS).map(([value, label]) => (
                      <SelectItem key={value} value={value}>
                        {label}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="grid gap-1.5">
                <Label htmlFor="referencia">N.º de operación (opcional)</Label>
                <Input
                  placeholder="Ej.: N.° de operación o cheque"
                  id="referencia"
                  maxLength={50}
                  value={referencia}
                  onChange={(e) => setReferencia(e.target.value)}
                />
              </div>
              <div className="grid gap-1.5 sm:col-span-2">
                <Label>Retención</Label>
                <Select value={sinRetencion} onValueChange={setSinRetencion}>
                  <SelectTrigger className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value={RETENER}>Retener en las facturas sujetas (régimen general)</SelectItem>
                    {Object.entries(EXCLUSIONES_RETENCION).map(([value, label]) => (
                      <SelectItem key={value} value={value}>
                        No retener: {label.toLowerCase()}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
            </div>
            <p className="tabular-nums">
              Se cancelan <strong>{formatMoneda(total)}</strong> de {items.length} {items.length === 1 ? 'factura' : 'facturas'}. Lo retenido se descuenta de lo
              que se entrega.
            </p>
          </div>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={onCerrar} disabled={m.isPending}>
            Cancelar
          </Button>
          <Button onClick={() => m.mutate()} disabled={m.isPending || items.length === 0 || invalidas.length > 0}>
            {m.isPending && <Loader2Icon className="animate-spin" />}
            Pagar
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
