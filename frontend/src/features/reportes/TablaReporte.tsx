import type { ReactNode } from 'react'
import { DownloadIcon, Loader2Icon } from 'lucide-react'
import type { Fila } from './api'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { formatCantidad, formatCosto, formatMoneda } from '@/lib/format'

export interface Columna {
  clave: string
  titulo: string
  tipo?: 'texto' | 'moneda' | 'cantidad' | 'entero' | 'costo'
  /** Contenido propio de la celda (solo filas, no totales). */
  celda?: (f: Fila) => ReactNode
}

export function BotonExcel({ className, disabled, descargando, onClick }: { className?: string; disabled?: boolean; descargando: boolean; onClick: () => void }) {
  return (
    <Button variant="outline" className={className} disabled={disabled || descargando} onClick={onClick}>
      {descargando ? <Loader2Icon className="animate-spin" /> : <DownloadIcon />}
      Excel
    </Button>
  )
}

function valor(c: Columna, v: Fila[string]): ReactNode {
  if (v === null || v === undefined || v === '') return c.tipo === 'costo' ? '—' : ''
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
export function TablaReporte({ columnas, filas, totales, truncado, vacio, atenuada }: { columnas: Columna[]; filas: Fila[]; totales: Fila; truncado: boolean; vacio: string; atenuada?: boolean }) {
  const derecha = (c: Columna) => (c.tipo && c.tipo !== 'texto' ? 'text-right tabular-nums' : '')
  const primeraNumerica = columnas.findIndex((c) => c.tipo && c.tipo !== 'texto')

  return (
    <>
      {truncado && (
        <Alert>
          <AlertDescription>Se muestran las primeras 1000 filas. Descargue el Excel para verlas todas; los totales sí incluyen todo.</AlertDescription>
        </Alert>
      )}
      <div className={`rounded-lg border ${atenuada ? 'opacity-60' : ''}`}>
        <Table>
          <TableHeader>
            <TableRow>
              {columnas.map((c) => (
                <TableHead key={c.clave} className={derecha(c)}>
                  {c.titulo}
                </TableHead>
              ))}
            </TableRow>
          </TableHeader>
          <TableBody>
            {filas.length === 0 ? (
              <TableRow>
                <TableCell colSpan={columnas.length} className="text-muted-foreground py-10 text-center">
                  {vacio}
                </TableCell>
              </TableRow>
            ) : (
              filas.map((f, i) => (
                <TableRow key={`${String(f.clave)}-${i}`}>
                  {columnas.map((c) => (
                    <TableCell key={c.clave} className={`whitespace-normal ${derecha(c)}`}>
                      {c.celda ? c.celda(f) : valor(c, f[c.clave])}
                    </TableCell>
                  ))}
                </TableRow>
              ))
            )}
          </TableBody>
          {filas.length > 0 && (
            <TableFooter>
              <TableRow className="font-medium">
                <TableCell colSpan={Math.max(primeraNumerica, 1)}>Total</TableCell>
                {columnas.slice(Math.max(primeraNumerica, 1)).map((c) => (
                  <TableCell key={c.clave} className={derecha(c)}>
                    {c.tipo === 'moneda' || c.tipo === 'entero' ? valor(c, totales[c.clave]) : ''}
                  </TableCell>
                ))}
              </TableRow>
            </TableFooter>
          )}
        </Table>
      </div>
    </>
  )
}
