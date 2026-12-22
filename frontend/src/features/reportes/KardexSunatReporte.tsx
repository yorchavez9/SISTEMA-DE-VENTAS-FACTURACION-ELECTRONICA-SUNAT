import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { BotonExcel, TablaReporte, type Columna } from './TablaReporte'
import type { Fila } from './api'
import { guardarArchivo } from '@/features/ventas/api'
import { http } from '@/lib/http'
import { mensajeError } from '@/lib/errors'
import { hoyLima } from '@/lib/format'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'

interface Respuesta {
  filas: Fila[]
  truncado: boolean
  almacenes: { id: number; nombre: string; sucursal: { nombre: string } }[]
}

const COLUMNAS: Columna[] = [
  { clave: 'codigo', titulo: 'Código' },
  { clave: 'descripcion', titulo: 'Descripción' },
  { clave: 'fecha', titulo: 'Fecha' },
  { clave: 'documento', titulo: 'Documento', celda: (f) => (f.tipo_documento ? `${f.tipo_documento} ${[f.serie, f.numero].filter(Boolean).join('-')}` : '') },
  { clave: 'operacion', titulo: 'Operación', celda: (f) => (f.tipo_operacion ? `${f.tipo_operacion} ${f.operacion}` : String(f.operacion ?? '')) },
  { clave: 'entrada_cantidad', titulo: 'Entrada', tipo: 'cantidad' },
  { clave: 'entrada_costo_total', titulo: 'Costo entrada', tipo: 'costo' },
  { clave: 'salida_cantidad', titulo: 'Salida', tipo: 'cantidad' },
  { clave: 'salida_costo_total', titulo: 'Costo salida', tipo: 'costo' },
  { clave: 'saldo_cantidad', titulo: 'Saldo', tipo: 'cantidad' },
  { clave: 'saldo_costo_unitario', titulo: 'Costo unitario', tipo: 'costo' },
  { clave: 'saldo_costo_total', titulo: 'Valor del saldo', tipo: 'costo' },
]

/** Formato 13.1 SUNAT (inventario permanente valorizado) de un almacén y mes, armado desde el kardex de este sistema. */
export function KardexSunatReporte() {
  const [periodo, setPeriodo] = useState(hoyLima().slice(0, 7))
  const [almacen, setAlmacen] = useState('')
  const [descargando, setDescargando] = useState(false)
  // Sin almacén, el reporte solo devuelve la lista de almacenes; se usa el primero.
  const opciones = useQuery({
    queryKey: ['reportes', 'kardex-sunat', 'almacenes'],
    queryFn: async () => (await http.get<{ data: Respuesta }>('/reportes/kardex-sunat', { params: { periodo: hoyLima().slice(0, 7) } })).data.data.almacenes,
  })
  const almacenId = almacen || String(opciones.data?.[0]?.id ?? '')
  const filtros = { periodo, almacen_id: almacenId }
  const q = useQuery({
    queryKey: ['reportes', 'kardex-sunat', filtros],
    queryFn: async () => (await http.get<{ data: Respuesta }>('/reportes/kardex-sunat', { params: filtros })).data.data,
    enabled: almacenId !== '' && /^\d{4}-\d{2}$/.test(periodo),
    placeholderData: keepPreviousData,
  })

  const descargar = async () => {
    setDescargando(true)
    try {
      const r = await http.get<Blob>('/reportes/kardex-sunat/excel', { params: filtros, responseType: 'blob', timeout: 120_000 })
      guardarArchivo(r.data, `formato-13-1-${periodo}.xlsx`)
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setDescargando(false)
    }
  }

  return (
    <>
      <p className="text-muted-foreground text-sm">
        Registro de inventario permanente valorizado (Formato 13.1), por almacén y mes, desde el kardex de este sistema. Promedio ponderado.
      </p>
      <div className="flex flex-wrap items-center gap-2">
        <Input type="month" className="w-44" aria-label="Período" value={periodo} max={hoyLima().slice(0, 7)} onChange={(e) => setPeriodo(e.target.value)} />
        <Select value={almacenId} onValueChange={setAlmacen}>
          <SelectTrigger className="w-60" aria-label="Almacén">
            <SelectValue placeholder="Almacén" />
          </SelectTrigger>
          <SelectContent>
            {opciones.data?.map((a) => (
              <SelectItem key={a.id} value={String(a.id)}>
                {a.nombre} · {a.sucursal.nombre}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        <BotonExcel className="ml-auto" descargando={descargando} disabled={!q.data || q.data.filas.length === 0} onClick={descargar} />
      </div>
      {q.isError || opciones.isError ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(q.error ?? opciones.error)}</AlertDescription>
        </Alert>
      ) : opciones.data?.length === 0 ? (
        <Alert>
          <AlertDescription>No hay almacenes.</AlertDescription>
        </Alert>
      ) : !q.data ? (
        <Skeleton className="h-64" />
      ) : (
        <TablaReporte
          columnas={COLUMNAS}
          filas={q.data.filas}
          totales={{}}
          truncado={q.data.truncado}
          vacio="Sin saldo ni movimientos en ese mes."
          atenuada={q.isFetching}
        />
      )}
      <p className="text-muted-foreground text-xs">
        Tipo de operación (Tabla 12): 01 venta, 02 compra, 05 devolución recibida, 11 transferencia, 16 saldo inicial; el resto como 99 otros. Revíselo con su
        contador.
      </p>
    </>
  )
}
