import type { ReactNode } from 'react'
import { DownloadIcon, Loader2Icon } from 'lucide-react'
import type { Fila } from './api'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { formatCantidad, formatCosto, formatMoneda } from '@/lib/format'

export interface Columna {
  clave: string
  titulo: string
  tipo?: 'texto' | 'moneda' | 'cantidad' | 'entero' | 'costo'
  /** Contenido propio de la celda (solo filas, no totales). */
  celda?: (f: Fila) => ReactNode
}

export function BotonExcel({
  className,
  disabled,
  descargando,
  onClick,
}: {
  className?: string
  disabled?: boolean
  descargando: boolean
  onClick: () => void
}) {
  return (
    <Button variant="outline" className={className} disabled={disabled || descargando} onClick={onClick}>
      {descargando ? <Loader2Icon className="animate-spin" /> : <DownloadIcon />}
      Excel
    </Button>
  )
}

function valor(c: Columna, v: Fila[string]): ReactNode {
  if (v === null || v === undefined || v === '') return c.tipo === 'costo' ? '-' : ''
  switch (c.tipo) {
    case 'moneda':
      return formatMoneda(String(v))
    case 'cantidad':
      return formatCantidad(String(v))
    case 'costo':
      return formatCosto(String(v))
    default:
      return String(v)
  }
}

/** Tabla simple de un reporte agrupado: una fila por grupo y los totales al pie. */
export function TablaReporte({
  columnas,
  filas,
  totales,
  truncado,
  vacio,
  atenuada,
}: {
  columnas: Columna[]
  filas: Fila[]
  totales: Fila
  truncado: boolean
  vacio: string
  atenuada?: boolean
}) {
  const numerica = (c: Columna) => !!c.tipo && c.tipo !== 'texto'
  // «Total» ocupa la primera columna; los totales van bajo las columnas de moneda y enteros.
  const desdeTotales = Math.max(
    columnas.findIndex((c) => numerica(c)),
    1,
  )
  const columns: DataTableColumn<Fila>[] = columnas.map((c, i) => ({
    id: c.clave,
    header: c.titulo,
    alinear: numerica(c) ? 'derecha' : undefined,
    cell: ({ row }) => (
      <span className={numerica(c) ? 'tabular-nums' : 'whitespace-normal'}>{c.celda ? c.celda(row.original) : valor(c, row.original[c.clave])}</span>
    ),
    footer:
      i === 0
        ? 'Total'
        : i >= desdeTotales && (c.tipo === 'moneda' || c.tipo === 'entero')
          ? () => <span className="tabular-nums">{valor(c, totales[c.clave])}</span>
          : undefined,
  }))

  return (
    <>
      {truncado && (
        <Alert>
          <AlertDescription>Se muestran las primeras 1000 filas. Descargue el Excel para verlas todas; los totales sí incluyen todo.</AlertDescription>
        </Alert>
      )}
      <div className={`min-w-0 ${atenuada ? 'opacity-60' : ''}`}>
        <DataTable datos={filas} columns={columns} vacio={vacio} />
      </div>
    </>
  )
}
