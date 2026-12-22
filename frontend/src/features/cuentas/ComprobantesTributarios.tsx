import { useState, type ReactNode } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { FileTextIcon, RotateCcwIcon, Undo2Icon } from 'lucide-react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { toast } from 'sonner'
import { ESTADOS_RETENCION, type Retencion, type Reversion } from '@/features/compras/api'
import { mostrarDocumento } from '@/features/documentos/visor'
import { CampoTexto } from '@/components/shared/Campos'
import { FormDialog } from '@/components/shared/FormDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatMoneda } from '@/lib/format'
import type { ListParams, Paginated } from '@/types/api'

const TODOS = 'todos'
const VARIANTE: Record<Retencion['sunat_estado'], 'secondary' | 'destructive' | 'outline'> = {
  por_enviar: 'outline',
  enviado: 'outline',
  aceptado: 'secondary',
  rechazado: 'destructive',
  error: 'destructive',
  anulado: 'outline',
}

const REVERSION: Record<Reversion['estado'], string> = {
  por_enviar: 'por enviar',
  sin_respuesta: 'sin respuesta de la API',
  enviado: 'en proceso',
  aceptado: 'aceptada',
  rechazado: 'rechazada',
  error: 'con error',
}

const reversionEnCurso = (c: Retencion) => !!c.reversion && ['por_enviar', 'sin_respuesta', 'enviado'].includes(c.reversion.estado)

/** Estado SUNAT de un comprobante de retención o percepción, con el detalle del error si lo hay. */
export function EstadoTributario({ c }: { c: Retencion }) {
  return (
    <div className="grid max-w-72 gap-1 leading-tight whitespace-normal">
      <Badge variant={VARIANTE[c.sunat_estado]}>{ESTADOS_RETENCION[c.sunat_estado]}</Badge>
      {(c.envio_error ?? c.sunat_mensaje) && <span className="text-muted-foreground text-xs">{c.envio_error ?? c.sunat_mensaje}</span>}
      {c.reversion && (
        <span className={c.reversion.estado === 'rechazado' || c.reversion.estado === 'error' ? 'text-destructive text-xs' : 'text-muted-foreground text-xs'}>
          Reversión {REVERSION[c.reversion.estado]}
          {c.reversion.identificador && ` (${c.reversion.identificador})`}
          {(c.reversion.envio_error ?? (c.reversion.estado === 'rechazado' ? c.reversion.sunat_mensaje : null)) &&
            `: ${c.reversion.envio_error ?? c.reversion.sunat_mensaje}`}
        </span>
      )}
    </div>
  )
}

/** Reintentar (si la API rechazó los datos) y PDF (si ya está en la API). */
export function AccionesTributario({ c, reintentar, tipo }: { c: Retencion; reintentar?: () => Promise<void>; tipo: 'retencion' | 'percepcion' }) {
  return (
    <div className="flex justify-end gap-1">
      {reintentar && c.sunat_estado === 'error' && c.api_id === null && (
        <Button variant="ghost" size="icon-sm" title="Reintentar" aria-label={`Reintentar ${c.numero}`} onClick={reintentar}>
          <RotateCcwIcon />
        </Button>
      )}
      {c.api_id !== null && (
        <Button
          variant="ghost"
          size="icon-sm"
          title="PDF"
          aria-label={`PDF de ${c.numero}`}
          onClick={() =>
            mostrarDocumento({
              tipo,
              id: c.id,
              numero: c.numero,
              estado: { titulo: ESTADOS_RETENCION[c.sunat_estado], variante: c.sunat_estado === 'aceptado' ? 'default' : VARIANTE[c.sunat_estado] },
            })
          }
        >
          <FileTextIcon />
        </Button>
      )}
    </div>
  )
}

interface Props<T extends Retencion> {
  titulo: string
  descripcion: string
  queryKey: readonly unknown[]
  fetcher: (params: ListParams) => Promise<Paginated<T>>
  buscador: string
  /** Columna del documento y del tercero (proveedor o cliente). */
  documento: DataTableColumn<T>
  /** Rótulo del importe: lo pagado o lo cobrado. */
  importe: string
  /** Rótulo del monto: retenido o percibido. */
  monto: string
  reintentar?: (id: number) => Promise<void>
  /** Pide a SUNAT la reversión (RR) de uno aceptado. */
  revertir?: (id: number, motivo: string) => Promise<void>
  /** Acciones propias de la página, antes de las comunes. */
  acciones?: (c: T) => ReactNode
  /** Qué comprobante lista: define su visor y sus archivos. */
  tipo: 'retencion' | 'percepcion'
  children?: ReactNode
}

/** Listado de comprobantes de retención o percepción: estado, fechas, búsqueda, PDF y reintento. */
export function ComprobantesTributariosPage<T extends Retencion & { usuario: string | null }>(p: Props<T>) {
  const queryClient = useQueryClient()
  const [estado, setEstado] = useState(TODOS)
  const [desde, setDesde] = useState('')
  const [hasta, setHasta] = useState('')
  const [revirtiendo, setRevirtiendo] = useState<T | null>(null)

  const reintentar = p.reintentar
    ? async (c: T) => {
        try {
          await p.reintentar!(c.id)
          toast.success('Enviado de nuevo.')
        } catch (e) {
          toast.error(mensajeError(e))
        }
        await queryClient.invalidateQueries({ queryKey: p.queryKey })
      }
    : undefined

  const columnas: DataTableColumn<T>[] = [
    {
      id: 'numero',
      header: 'Comprobante',
      sortKey: 'id',
      cell: ({ row: { original: c } }) => (
        <div className="grid leading-tight">
          <span className="font-mono font-medium">{c.numero}</span>
          <span className="text-muted-foreground text-xs">
            {formatFecha(c.fecha_emision)}
            {c.usuario && ` · ${c.usuario}`}
          </span>
        </div>
      ),
    },
    p.documento,
    { header: p.importe, cell: ({ row }) => <span className="tabular-nums">{formatMoneda(row.original.importe)}</span> },
    {
      id: 'monto',
      header: p.monto,
      sortKey: 'monto',
      cell: ({ row: { original: c } }) => (
        <span className="tabular-nums">
          {formatMoneda(c.monto)} <span className="text-muted-foreground text-xs">({Number(c.porcentaje)}%)</span>
        </span>
      ),
    },
    { header: 'SUNAT', cell: ({ row }) => <EstadoTributario c={row.original} /> },
    {
      id: 'acciones',
      header: '',
      cell: ({ row: { original: c } }) => (
        <div className="flex items-center justify-end gap-1">
          {p.acciones?.(c)}
          {p.revertir && c.sunat_estado === 'aceptado' && !reversionEnCurso(c) && (
            <Button variant="ghost" size="icon-sm" title="Revertir" aria-label={`Revertir ${c.numero}`} onClick={() => setRevirtiendo(c)}>
              <Undo2Icon />
            </Button>
          )}
          <AccionesTributario c={c} reintentar={reintentar && (() => reintentar(c))} tipo={p.tipo} />
        </div>
      ),
    },
  ]

  return (
    <>
      <PageHeader titulo={p.titulo} descripcion={p.descripcion} />
      <DataTable
        queryKey={p.queryKey}
        fetcher={p.fetcher}
        columns={columnas}
        defaultSort="-id"
        buscador={p.buscador}
        filtros={{ estado: estado === TODOS ? undefined : estado, desde: desde || undefined, hasta: hasta || undefined }}
        refrescarSi={(c) => c.sunat_estado === 'por_enviar' || c.sunat_estado === 'enviado' || reversionEnCurso(c)}
        vacio="No hay comprobantes con estos filtros."
        toolbar={
          <>
            <Select value={estado} onValueChange={setEstado}>
              <SelectTrigger className="w-52" aria-label="Estado SUNAT">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={TODOS}>Todos los estados</SelectItem>
                {Object.entries(ESTADOS_RETENCION).map(([v, l]) => (
                  <SelectItem key={v} value={v}>
                    {l}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <Input type="date" className="w-40" aria-label="Desde" value={desde} max={hasta || undefined} onChange={(e) => setDesde(e.target.value)} />
            <Input type="date" className="w-40" aria-label="Hasta" value={hasta} min={desde || undefined} onChange={(e) => setHasta(e.target.value)} />
          </>
        }
      />
      {revirtiendo && p.revertir && (
        <RevertirDialog
          numero={revirtiendo.numero}
          queryKey={p.queryKey}
          onCerrar={() => setRevirtiendo(null)}
          guardar={(motivo) => p.revertir!(revirtiendo.id, motivo)}
        />
      )}
      {p.children}
    </>
  )
}

const revertirSchema = z.object({ motivo: z.string().trim().min(3, 'Explique el motivo.').max(100) })

/** La reversión (RR) anula ante SUNAT un comprobante aceptado. Nada cambia aquí hasta que SUNAT la acepta. */
function RevertirDialog(p: { numero: string; queryKey: readonly unknown[]; onCerrar: () => void; guardar: (motivo: string) => Promise<void> }) {
  const form = useForm<z.infer<typeof revertirSchema>>({ resolver: zodResolver(revertirSchema), defaultValues: { motivo: '' } })
  return (
    <FormDialog
      form={form}
      queryKey={p.queryKey}
      titulo={`Revertir ${p.numero}`}
      descripcion="Se enviará a SUNAT una reversión (RR). Si la acepta, el comprobante queda anulado y lo retenido o percibido deja de contar."
      onCerrar={p.onCerrar}
      guardar={(v) => p.guardar(v.motivo)}
    >
      <CampoTexto control={form.control} name="motivo" label="Motivo (se envía a SUNAT)" maxLength={100} className="sm:col-span-2" />
    </FormDialog>
  )
}
