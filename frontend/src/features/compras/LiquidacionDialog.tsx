import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { FileDownIcon, Loader2Icon } from 'lucide-react'
import { CAUSALES_REVERSION, enCursoLiquidacion, ESTADOS_LIQUIDACION, liquidacionesApi, liquidacionesKeys } from './liquidacionesApi'
import { PagarLiquidacionDialog, RevertirLiquidacionDialog } from './LiquidacionAcciones'
import { METODOS, type Metodo } from '@/features/caja/api'
import { abrirEnPestana, guardarArchivo } from '@/features/ventas/api'
import { inventarioKeys } from '@/features/inventario/api'
import { useSesion } from '@/features/auth/sesion-context'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatFecha, formatMoneda } from '@/lib/format'

/** Detalle de una liquidación: mientras espera a SUNAT se vuelve a consultar. */
export function LiquidacionDialog({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const { puede } = useSesion()
  const qc = useQueryClient()
  const [bajando, setBajando] = useState<string | null>(null)
  const [descartar, setDescartar] = useState(false)
  const [abierto, setAbierto] = useState<'pagar' | 'revertir' | null>(null)
  const q = useQuery({
    queryKey: liquidacionesKeys.detalle(id),
    queryFn: () => liquidacionesApi.ver(id),
    staleTime: 0,
    refetchInterval: ({ state }) => (state.data && enCursoLiquidacion(state.data) && state.dataUpdateCount < 40 ? 4000 : false),
  })
  const l = q.data
  const reintentar = useMutation({
    mutationFn: () => liquidacionesApi.reintentar(id),
    onSuccess: () => {
      toast.success('Liquidación enviada de nuevo.')
      void qc.invalidateQueries({ queryKey: liquidacionesKeys.todo })
    },
    onError: (e) => toast.error(mensajeError(e)),
  })

  const bajar = async (archivo: 'pdf' | 'xml' | 'cdr') => {
    if (!l) return
    setBajando(archivo)
    try {
      if (archivo === 'pdf') await abrirEnPestana(() => liquidacionesApi.archivo(l.id, 'pdf'))
      else guardarArchivo(await liquidacionesApi.archivo(l.id, archivo), archivo === 'cdr' ? `R-${l.numero}.zip` : `${l.numero}.xml`)
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setBajando(null)
    }
  }

  const estado = l ? ESTADOS_LIQUIDACION[l.sunat_estado] : null
  const sinEnviar = !!l && l.api_id === null && (l.sunat_estado === 'error' || l.sunat_estado === 'por_enviar')
  const descartable = !!l && ((sinEnviar && l.enviado_at === null) || l.sunat_estado === 'rechazado')
  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            {l ? `Liquidación ${l.numero}` : 'Liquidación de compra'}
            {estado && (
              <Badge variant={estado.variante} className="gap-1.5">
                {l && enCursoLiquidacion(l) && <Loader2Icon className="size-3 animate-spin" />}
                {estado.titulo}
              </Badge>
            )}
          </DialogTitle>
          <DialogDescription>{l ? `${l.vendedor_num_doc} · ${l.vendedor_nombre}` : 'Cargando…'}</DialogDescription>
        </DialogHeader>
        {q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !l ? (
          <Skeleton className="h-48" />
        ) : (
          <div className="grid min-w-0 gap-4 text-sm">
            {(l.envio_error || l.sunat_estado === 'rechazado') && (
              <Alert variant="destructive">
                <AlertDescription>{l.envio_error ?? l.sunat_mensaje ?? 'SUNAT rechazó la liquidación.'}</AlertDescription>
              </Alert>
            )}
            {l.sunat_estado === 'aceptado' && l.sunat_mensaje && <p className="text-muted-foreground">{l.sunat_mensaje}</p>}

            <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
              <Dato titulo="Vendedor">{`${l.vendedor_direccion} (${l.vendedor_ubigeo})`}</Dato>
              <Dato titulo="Lugar de la operación">{`${l.lugar_direccion} (${l.lugar_ubigeo})`}</Dato>
              <Dato titulo="Ingresó al almacén">{l.almacen.nombre}</Dato>
              {l.usuario && <Dato titulo="Emitida por">{`${l.usuario.name} · ${formatFecha(l.fecha_emision)}`}</Dato>}
              {l.observacion && <Dato titulo="Observación">{l.observacion}</Dato>}
              {l.pagos.map((p) => (
                <Dato
                  key={p.id}
                  titulo="Pagado al vendedor"
                >{`${formatMoneda(p.monto)} · ${METODOS[p.metodo as Metodo] ?? p.metodo}${p.referencia ? ` · ${p.referencia}` : ''} · ${formatFecha(p.created_at)}`}</Dato>
              ))}
              {l.reversion_causal && (
                <Dato titulo="Reversión">{`${CAUSALES_REVERSION[l.reversion_causal]}: ${l.reversion_motivo ?? ''}${l.reversion_ticket ? ` (${l.reversion_ticket})` : ''}`}</Dato>
              )}
            </dl>

            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Producto</TableHead>
                  <TableHead className="text-right">Cantidad</TableHead>
                  <TableHead className="text-right">Valor unit.</TableHead>
                  <TableHead className="text-right">Valor</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {l.items.map((i) => (
                  <TableRow key={i.id}>
                    <TableCell className="whitespace-normal">{i.descripcion}</TableCell>
                    <TableCell className="text-right tabular-nums">{`${formatCantidad(i.cantidad)} ${i.unidad}`}</TableCell>
                    <TableCell className="text-right tabular-nums">{formatMoneda(i.valor_unitario)}</TableCell>
                    <TableCell className="text-right tabular-nums">{formatMoneda(i.valor)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>

            <dl className="ml-auto grid w-full max-w-xs gap-1 tabular-nums">
              <Fila titulo="Valor de compra" valor={l.gravadas} />
              <Fila titulo="IGV retenido" valor={l.igv} />
              <Fila titulo="Total" valor={l.total} fuerte />
              <Fila titulo={`Renta retenida${l.porcentaje_renta ? ` (${Number(l.porcentaje_renta)} %)` : ''}`} valor={l.renta} />
              <Fila titulo="Neto a pagar al vendedor" valor={l.neto} fuerte />
              {l.neto === null && <p className="text-muted-foreground text-xs">La retención de renta y el neto los calcula la API al recibirla.</p>}
            </dl>

            <div className="flex flex-wrap justify-end gap-2">
              {l.sunat_estado === 'aceptado' && l.pagos.length === 0 && puede('compras.anular') && (
                <Button variant="outline" size="sm" onClick={() => setAbierto('revertir')}>
                  Revertir
                </Button>
              )}
              {l.sunat_estado === 'aceptado' && l.pagos.length === 0 && l.neto !== null && puede('cuentas.pagar') && (
                <Button size="sm" onClick={() => setAbierto('pagar')}>
                  Pagar al vendedor
                </Button>
              )}
              {puede('compras.anular') && descartable && (
                <Button variant="outline" size="sm" onClick={() => setDescartar(true)}>
                  Descartar
                </Button>
              )}
              {puede('compras.crear') && sinEnviar && (
                <Button variant="outline" size="sm" disabled={reintentar.isPending} onClick={() => reintentar.mutate()}>
                  Reintentar envío
                </Button>
              )}
              {l.api_id !== null && (
                <>
                  {l.sunat_estado === 'aceptado' && (
                    <>
                      <Button variant="ghost" size="sm" disabled={bajando !== null} onClick={() => bajar('xml')}>
                        XML
                      </Button>
                      <Button variant="ghost" size="sm" disabled={bajando !== null} onClick={() => bajar('cdr')}>
                        CDR
                      </Button>
                    </>
                  )}
                  <Button size="sm" disabled={bajando !== null} onClick={() => bajar('pdf')}>
                    {bajando === 'pdf' ? <Loader2Icon className="animate-spin" /> : <FileDownIcon />}
                    PDF
                  </Button>
                </>
              )}
            </div>
          </div>
        )}
        {l && abierto === 'pagar' && <PagarLiquidacionDialog l={l} onCerrar={() => setAbierto(null)} />}
        {l && abierto === 'revertir' && <RevertirLiquidacionDialog l={l} onCerrar={() => setAbierto(null)} />}
        <ConfirmDialog
          abierto={descartar}
          onAbiertoChange={setDescartar}
          titulo={`¿Descartar ${l?.numero ?? ''}?`}
          descripcion="SUNAT no la aceptó. Se retira del almacén lo que ingresó con ella."
          textoConfirmar="Descartar"
          destructivo
          onConfirmar={async () => {
            try {
              await liquidacionesApi.descartar(id)
              toast.success('Liquidación descartada.')
              for (const queryKey of [liquidacionesKeys.todo, inventarioKeys.todo]) void qc.invalidateQueries({ queryKey })
            } catch (e) {
              toast.error(mensajeError(e))
            }
          }}
        />
      </DialogContent>
    </Dialog>
  )
}

function Dato({ titulo, children }: { titulo: string; children: React.ReactNode }) {
  return (
    <div className="grid min-w-0 gap-0.5">
      <dt className="text-muted-foreground text-xs">{titulo}</dt>
      <dd className="break-words">{children}</dd>
    </div>
  )
}

function Fila({ titulo, valor, fuerte }: { titulo: string; valor: string | null; fuerte?: boolean }) {
  return (
    <div className={`flex justify-between gap-4 ${fuerte ? 'font-medium' : ''}`}>
      <dt className={fuerte ? '' : 'text-muted-foreground'}>{titulo}</dt>
      <dd>{valor === null ? '—' : formatMoneda(valor)}</dd>
    </div>
  )
}
