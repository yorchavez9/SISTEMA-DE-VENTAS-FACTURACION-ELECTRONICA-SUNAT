import { Link } from 'react-router'
import { useQueryClient } from '@tanstack/react-query'
import { DownloadIcon, RefreshCwIcon } from 'lucide-react'
import { toast } from 'sonner'
import { bajasApi, guardarArchivo, resumenEnCurso, TIPOS_COMPROBANTE, ventasKeys, type BajaFila } from './api'
import { EstadoEnvio } from './EstadoEnvio'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'
import { formatFechaHora, formatMoneda } from '@/lib/format'

export function BajasPage() {
  const queryClient = useQueryClient()

  const consultar = async (b: BajaFila) => {
    try {
      await bajasApi.consultar(b.id)
      toast.success('Consulta solicitada.')
    } catch (e) {
      toast.error(mensajeError(e))
    }
    await queryClient.invalidateQueries({ queryKey: ventasKeys.todo })
  }
  const descargar = async (b: BajaFila) => {
    try {
      guardarArchivo(await bajasApi.archivo(b.id, 'cdr'), `R-${b.identificador ?? `baja-${b.id}`}.zip`)
    } catch (e) {
      toast.error(mensajeError(e))
    }
  }

  const columnas: DataTableColumn<BajaFila>[] = [
    {
      header: 'Comprobante',
      cell: ({ row: { original: b } }) => (
        <div className="grid leading-tight">
          <Link to={`/ventas/comprobantes?ver=${b.comprobante.id}`} className="font-medium underline-offset-4 hover:underline">
            {TIPOS_COMPROBANTE[b.comprobante.tipo_comprobante]} {b.comprobante.numero}
          </Link>
          <span className="text-muted-foreground text-xs">
            {b.comprobante.cliente_nombre} · {formatMoneda(b.comprobante.total)}
          </span>
        </div>
      ),
    },
    {
      header: 'Motivo',
      cell: ({ row: { original: b } }) => (
        <div className="grid max-w-80 leading-tight whitespace-normal">
          <span>{b.motivo}</span>
          {(b.envio_error ?? b.sunat_mensaje) && <span className="text-muted-foreground text-xs">{b.envio_error ?? b.sunat_mensaje}</span>}
        </div>
      ),
    },
    {
      id: 'pedida',
      header: 'Pedida',
      sortKey: 'id',
      cell: ({ row: { original: b } }) => (
        <div className="grid leading-tight">
          <span>{formatFechaHora(b.created_at)}</span>
          <span className="text-muted-foreground text-xs">{b.usuario?.name}</span>
        </div>
      ),
    },
    { header: 'SUNAT', cell: ({ row }) => <EstadoEnvio estado={row.original.estado} /> },
    {
      id: 'acciones',
      header: '',
      cell: ({ row: { original: b } }) =>
        resumenEnCurso(b) ? (
          <Button variant="ghost" size="icon-sm" aria-label={`Actualizar baja de ${b.comprobante.numero}`} onClick={() => consultar(b)}>
            <RefreshCwIcon />
          </Button>
        ) : (
          b.estado === 'aceptado' &&
          b.api_id !== null && (
            <Button variant="ghost" size="icon-sm" aria-label={`Descargar CDR de la baja de ${b.comprobante.numero}`} onClick={() => descargar(b)}>
              <DownloadIcon />
            </Button>
          )
        ),
    },
  ]

  return (
    <>
      <PageHeader titulo="Bajas" descripcion="Comprobantes aceptados que se pidió anular a SUNAT. Se solicitan desde el detalle de cada comprobante." />
      <DataTable
        queryKey={ventasKeys.bajas}
        fetcher={bajasApi.listar}
        columns={columnas}
        defaultSort="-id"
        buscador="Buscar por motivo o identificador…"
        refrescarSi={resumenEnCurso}
        vacio="No se ha dado de baja ningún comprobante."
      />
    </>
  )
}
