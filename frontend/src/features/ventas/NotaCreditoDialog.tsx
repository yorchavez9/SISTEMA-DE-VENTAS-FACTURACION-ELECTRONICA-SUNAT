import { useRef } from 'react'
import { mostrarDocumento } from '@/features/documentos/visor'
import { useNavigate } from 'react-router'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useQuery } from '@tanstack/react-query'
import { z } from 'zod'
import { ventasApi, ventasKeys, type Comprobante, type OpcionesNota } from './api'
import { METODOS } from '@/features/caja/api'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { FormDialog } from '@/components/shared/FormDialog'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatMoneda } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

const DESCUENTO = '04'
const POR_ITEM = '07'

export function NotaCreditoDialog({ c, onCerrar }: { c: Comprobante; onCerrar: () => void }) {
  const q = useQuery({ queryKey: [...ventasKeys.detalle(c.id), 'nota'], queryFn: () => ventasApi.opcionesNota(c.id), staleTime: 0, gcTime: 0 })
  if (q.data?.serie) return <Formulario c={c} o={q.data} onCerrar={onCerrar} />
  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Nota de crédito</DialogTitle>
          <DialogDescription>Sobre {c.numero}</DialogDescription>
        </DialogHeader>
        {q.isPending ? (
          <Skeleton className="h-24" />
        ) : (
          <Alert variant="destructive">
            <AlertDescription>
              {q.error
                ? mensajeError(q.error)
                : `Falta una serie de nota de crédito que empiece con ${c.numero[0]}C, activa y sincronizada. Créela en Configuración > Sucursales y series.`}
            </AlertDescription>
          </Alert>
        )}
      </DialogContent>
    </Dialog>
  )
}

const schema = z
  .object({
    cod_motivo: z.string(),
    des_motivo: z.string().trim().min(3, 'Explique el motivo.').max(100),
    monto: z.string().trim(),
    items: z.array(z.object({ id: z.number(), disponible: z.string(), cantidad: z.string().trim() })),
  })
  .superRefine((v, ctx) => {
    if (v.cod_motivo === DESCUENTO && !(/^\d{1,9}(\.\d{1,2})?$/.test(v.monto) && Number(v.monto) > 0))
      ctx.addIssue({ code: 'custom', path: ['monto'], message: 'Indique un monto con hasta 2 decimales.' })
    if (v.cod_motivo !== POR_ITEM) return
    v.items.forEach((x, i) => {
      if (x.cantidad !== '' && !/^\d{1,9}(\.\d{1,6})?$/.test(x.cantidad))
        ctx.addIssue({ code: 'custom', path: ['items', i, 'cantidad'], message: 'Número inválido.' })
      else if (Number(x.cantidad) > Number(x.disponible))
        ctx.addIssue({ code: 'custom', path: ['items', i, 'cantidad'], message: `Máximo ${formatCantidad(x.disponible)}.` })
    })
    if (!v.items.some((x) => Number(x.cantidad) > 0)) ctx.addIssue({ code: 'custom', path: ['items', 0, 'cantidad'], message: 'Indique qué se devuelve.' })
  })
type Valores = z.infer<typeof schema>

function Formulario({ c, o, onCerrar }: { c: Comprobante; o: OpcionesNota; onCerrar: () => void }) {
  const navigate = useNavigate()
  const clave = useRef({ datos: '', valor: '' })
  const motivos = Object.entries(o.motivos).sort(([a], [b]) => a.localeCompare(b))
  const inicial = motivos[0][0]
  const form = useForm<Valores>({
    resolver: zodResolver(schema),
    defaultValues: {
      cod_motivo: inicial,
      des_motivo: o.motivos[inicial],
      monto: '',
      items: o.items.map((i) => ({ id: i.id, disponible: i.disponible, cantidad: '' })),
    },
  })
  const v = useWatch({ control: form.control }) as Valores
  // Aproximado: el servidor calcula el importe final.
  const importe =
    v.cod_motivo === DESCUENTO
      ? Number(v.monto) || 0
      : v.cod_motivo === POR_ITEM
        ? o.items.reduce((s, i, n) => {
            const cantidad = Number(v.items[n]?.cantidad) || 0
            return s + Math.round(cantidad * Number(i.precio_unitario) * 100) / 100 + cantidad * Number(i.icbper)
          }, 0)
        : Number(o.saldo)

  return (
    <FormDialog
      form={form}
      queryKey={ventasKeys.todo}
      titulo={`Nota de crédito sobre ${c.numero}`}
      descripcion={`Se emitirá en la serie ${o.serie} y se enviará a SUNAT. Quedan ${formatMoneda(o.saldo, c.moneda)} por acreditar.`}
      onCerrar={onCerrar}
      className="sm:max-w-2xl"
      guardar={async (d) => {
        const entrada = {
          cod_motivo: d.cod_motivo,
          des_motivo: d.des_motivo,
          monto: d.cod_motivo === DESCUENTO ? d.monto : null,
          items: d.cod_motivo === POR_ITEM ? d.items.filter((x) => Number(x.cantidad) > 0).map(({ id, cantidad }) => ({ id, cantidad })) : null,
        }
        // Reintentar lo mismo conserva la clave: no se emiten dos notas.
        const datos = JSON.stringify(entrada)
        if (clave.current.datos !== datos) clave.current = { datos, valor: nuevaIdempotencyKey() }
        const nota = await ventasApi.emitirNota(c.id, entrada, clave.current.valor)
        mostrarDocumento({ tipo: 'venta', id: nota.id })
        navigate('/ventas/comprobantes')
      }}
    >
      <CampoSelect
        control={form.control}
        name="cod_motivo"
        label="Motivo"
        opciones={motivos.map(([value, label]) => ({ value, label }))}
        alCambiar={(m) => form.setValue('des_motivo', o.motivos[m])}
      />
      <CampoTexto control={form.control} name="des_motivo" label="Detalle (se envía a SUNAT)" maxLength={100} />
      {v.cod_motivo === DESCUENTO && (
        <CampoTexto
          control={form.control}
          name="monto"
          label="Descuento con IGV (S/)"
          inputMode="decimal"
          autoComplete="off"
          descripcion="No devuelve stock."
        />
      )}
      {v.cod_motivo === POR_ITEM && (
        <div className="grid gap-3 sm:col-span-2">
          {o.items.map(
            (i, n) =>
              Number(i.disponible) > 0 && (
                <div key={i.id} className="grid grid-cols-[1fr_8rem] items-start gap-3 panel rounded-lg p-3">
                  <div className="grid text-sm leading-tight">
                    <span className="font-medium">{i.descripcion}</span>
                    <span className="text-muted-foreground text-xs">
                      {formatMoneda(i.precio_unitario, c.moneda)} · hasta {formatCantidad(i.disponible)} {i.unidad}
                    </span>
                  </div>
                  <CampoTexto control={form.control} name={`items.${n}.cantidad`} label="Devuelve" inputMode="decimal" autoComplete="off" placeholder="0" />
                </div>
              ),
          )}
        </div>
      )}
      <p className="text-sm sm:col-span-2" role="status">
        Importe de la nota: <strong className="tabular-nums">{formatMoneda(importe, c.moneda)}</strong>
        {v.cod_motivo !== DESCUENTO && '. El stock vuelve cuando SUNAT la acepte.'}
      </p>
    </FormDialog>
  )
}

const devolucionSchema = z.object({ metodo: z.string(), referencia: z.string().trim().max(50) })

export function DevolucionDialog({ c, onCerrar }: { c: Comprobante; onCerrar: () => void }) {
  const form = useForm<z.infer<typeof devolucionSchema>>({ resolver: zodResolver(devolucionSchema), defaultValues: { metodo: 'efectivo', referencia: '' } })
  return (
    <FormDialog
      form={form}
      queryKey={['ventas']}
      titulo={`Devolver ${formatMoneda(c.por_devolver ?? 0, c.moneda)}`}
      descripcion={`Por la nota de crédito ${c.numero}. Saldrá de su turno de caja.`}
      onCerrar={onCerrar}
      guardar={(v) => ventasApi.devolver(c.id, { metodo: v.metodo, referencia: v.referencia || null })}
    >
      <CampoSelect control={form.control} name="metodo" label="Medio" opciones={Object.entries(METODOS).map(([value, label]) => ({ value, label }))} />
      <CampoTexto control={form.control} name="referencia" label="N.º de operación (opcional)" maxLength={50} />
    </FormDialog>
  )
}
