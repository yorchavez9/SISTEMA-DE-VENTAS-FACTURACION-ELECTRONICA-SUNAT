import { useRef } from 'react'
import { mostrarDocumento } from '@/features/documentos/visor'
import { useNavigate } from 'react-router'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useQuery } from '@tanstack/react-query'
import { z } from 'zod'
import { ventasApi, ventasKeys, type Comprobante, type OpcionesNotaDebito } from './api'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { FormDialog } from '@/components/shared/FormDialog'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { formatMoneda, hoyLima } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

const AFECTACIONES: Record<string, string> = { '10': 'Gravado con IGV', '20': 'Exonerado', '30': 'Inafecto' }

/** Atraso de una cuenta por cobrar: propone la nota por mora (motivo 01). El importe lo decide el usuario. */
export interface Mora {
  dias: number
  vencido: number
}

type Origen = Pick<Comprobante, 'id' | 'numero'> & { moneda?: Comprobante['moneda'] }

export function NotaDebitoDialog({ c, mora, onCerrar }: { c: Origen; mora?: Mora; onCerrar: () => void }) {
  const q = useQuery({ queryKey: [...ventasKeys.detalle(c.id), 'nota-debito'], queryFn: () => ventasApi.opcionesNotaDebito(c.id), staleTime: 0, gcTime: 0 })
  if (q.data?.serie) return <Formulario c={c} o={q.data} mora={mora} onCerrar={onCerrar} />
  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Nota de débito</DialogTitle>
          <DialogDescription>Sobre {c.numero}</DialogDescription>
        </DialogHeader>
        {q.isPending ? (
          <Skeleton className="h-24" />
        ) : (
          <Alert variant="destructive">
            <AlertDescription>
              {q.error
                ? mensajeError(q.error)
                : `Falta una serie de nota de débito que empiece con ${c.numero[0]}D, activa y sincronizada. Créela en Configuración > Sucursales y series.`}
            </AlertDescription>
          </Alert>
        )}
      </DialogContent>
    </Dialog>
  )
}

const schema = z.object({
  cod_motivo: z.string(),
  des_motivo: z.string().trim().min(3, 'Explique el motivo.').max(100),
  descripcion: z.string().trim().min(3, 'Describa el cargo.').max(250),
  monto: z
    .string()
    .trim()
    .regex(/^\d{1,9}(\.\d{1,2})?$/, 'Use hasta 2 decimales.')
    .refine((v) => Number(v) > 0, 'Debe ser mayor que cero.'),
  tip_afe_igv: z.string(),
  fecha_vencimiento: z.string().regex(/^\d{4}-\d{2}-\d{2}$/, 'Indique la fecha.'),
})
type Valores = z.infer<typeof schema>

function Formulario({ c, o, mora, onCerrar }: { c: Origen; o: OpcionesNotaDebito; mora?: Mora; onCerrar: () => void }) {
  const navigate = useNavigate()
  const clave = useRef({ datos: '', valor: '' })
  const motivos = Object.entries(o.motivos)
  const motivo = mora && o.motivos['01'] ? '01' : motivos[0][0]
  const form = useForm<Valores>({
    resolver: zodResolver(schema),
    defaultValues: {
      cod_motivo: motivo,
      des_motivo: o.motivos[motivo],
      descripcion: mora ? `Interés por ${mora.dias} días de atraso sobre ${formatMoneda(mora.vencido, c.moneda)} vencidos de ${c.numero}`.slice(0, 250) : '',
      monto: '',
      tip_afe_igv: o.afectaciones[0] ?? '10',
      fecha_vencimiento: hoyLima(),
    },
  })

  return (
    <FormDialog
      form={form}
      queryKey={ventasKeys.todo}
      titulo={`Nota de débito sobre ${c.numero}`}
      descripcion={`Se emitirá en la serie ${o.serie} y se enviará a SUNAT. El cargo queda por cobrar al cliente, aparte de ${c.numero}.`}
      onCerrar={onCerrar}
      guardar={async (d) => {
        const entrada = { ...d, tip_afe_igv: o.afectaciones.length > 1 ? d.tip_afe_igv : null }
        // Reintentar lo mismo conserva la clave: no se emiten dos notas.
        const datos = JSON.stringify(entrada)
        if (clave.current.datos !== datos) clave.current = { datos, valor: nuevaIdempotencyKey() }
        const nota = await ventasApi.emitirNotaDebito(c.id, entrada, clave.current.valor)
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
      <CampoTexto control={form.control} name="des_motivo" label="Detalle del motivo (se envía a SUNAT)" maxLength={100} />
      <CampoTexto
        control={form.control}
        name="descripcion"
        label="Concepto"
        maxLength={250}
        placeholder="Interés por pago fuera de plazo"
        className="sm:col-span-2"
      />
      <CampoTexto
        control={form.control}
        name="monto"
        label={c.moneda === 'USD' ? 'Importe con impuestos (US$)' : 'Importe con impuestos (S/)'}
        inputMode="decimal"
        autoComplete="off"
      />
      {o.afectaciones.length > 1 && (
        <CampoSelect
          control={form.control}
          name="tip_afe_igv"
          label="Afectación"
          opciones={o.afectaciones.map((a) => ({ value: a, label: AFECTACIONES[a] }))}
        />
      )}
      <CampoTexto
        control={form.control}
        name="fecha_vencimiento"
        label="Vence"
        type="date"
        min={hoyLima()}
        descripcion="Para Cuentas por cobrar; no se envía a SUNAT."
      />
    </FormDialog>
  )
}
