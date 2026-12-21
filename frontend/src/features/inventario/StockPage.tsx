import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { HistoryIcon } from 'lucide-react'
import { inventarioApi, inventarioKeys, stockEn, type StockProducto } from './api'
import { KardexDialog } from './KardexDialog'
import { useSesion } from '@/features/auth/sesion-context'
import { BotonImportar } from '@/features/importacion/ImportarDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { formatCantidad, formatMoneda } from '@/lib/format'
import type { ListParams } from '@/types/api'

const TODOS = 'todos'
const ESTADOS = [
  { value: TODOS, label: 'Todo el catálogo' },
  { value: 'con', label: 'Con stock' },
  { value: 'bajo', label: 'En el mínimo o por debajo' },
  { value: 'sin', label: 'Sin stock' },
]

export function StockPage() {
  const { puede } = useSesion()
  const verCostos = puede('productos.ver_costos')
  const [almacen, setAlmacen] = useState(TODOS)
  const [estado, setEstado] = useState(TODOS)
  // Por almacén: al volver a un filtro en caché no se consulta de nuevo.
  const [valores, setValores] = useState<Record<string, number | undefined>>({})
  const valor = valores[almacen]
  const [kardex, setKardex] = useState<StockProducto>()
  const almacenes = useQuery({ queryKey: inventarioKeys.almacenes, queryFn: inventarioApi.almacenes })
  const almacenId = almacen === TODOS ? undefined : Number(almacen)

  const columns = useMemo<DataTableColumn<StockProducto>[]>(() => {
    const visibles = (p: StockProducto) => p.stocks.filter((s) => (almacenId ? s.almacen_id === almacenId : Number(s.cantidad) > 0))
    return [
      { id: 'sku', header: 'Código', sortKey: 'sku', cell: ({ row }) => <span className="font-mono text-xs">{row.original.sku}</span> },
      { id: 'nombre', header: 'Producto', sortKey: 'nombre', cell: ({ row }) => <span className="font-medium">{row.original.nombre}</span> },
      {
        id: 'stock',
        header: 'Stock',
        cell: ({ row: { original: p } }) => (
          <div className="grid leading-tight tabular-nums">
            <span>
              {formatCantidad(almacenId ? stockEn(p, almacenId) : p.total)} <span className="text-muted-foreground text-xs">{p.unidad}</span>
            </span>
            {!almacenId && p.stocks.length > 1 && (
              <span className="text-muted-foreground text-xs">
                {visibles(p)
                  .map((s) => `${almacenes.data?.find((a) => a.id === s.almacen_id)?.nombre ?? ''}: ${formatCantidad(s.cantidad)}`)
                  .join(' · ')}
              </span>
            )}
          </div>
        ),
      },
      {
        id: 'estado',
        header: 'Estado',
        cell: ({ row: { original: p } }) =>
          Number(p.total) === 0 ? (
            <Badge variant="destructive">Sin stock</Badge>
          ) : Number(p.stock_minimo) > 0 && Number(p.total) <= Number(p.stock_minimo) ? (
            <Badge variant="secondary">Bajo (mín. {formatCantidad(p.stock_minimo)})</Badge>
          ) : (
            <Badge variant="outline">Disponible</Badge>
          ),
      },
      ...(verCostos
        ? [
            {
              id: 'valor',
              header: 'Valor',
              cell: ({ row: { original: p } }) => {
                const filas = visibles(p).filter((s) => Number(s.cantidad) > 0)
                if (filas.some((s) => s.costo_promedio == null)) return <span className="text-muted-foreground text-xs">Sin costo</span>
                return <span className="tabular-nums">{formatMoneda(filas.reduce((t, s) => t + Number(s.cantidad) * Number(s.costo_promedio), 0))}</span>
              },
            } satisfies DataTableColumn<StockProducto>,
          ]
        : []),
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: p } }) => (
          <Button variant="ghost" size="sm" onClick={() => setKardex(p)}>
            <HistoryIcon />
            Kardex
          </Button>
        ),
      },
    ]
  }, [almacenId, almacenes.data, verCostos])

  const cargar = async (params: ListParams) => {
    const r = await inventarioApi.stocks(params)
    setValores((v) => ({ ...v, [almacen]: r.valor_total }))
    return r
  }

  return (
    <>
      <PageHeader titulo="Stock y kardex" descripcion="Existencias por almacén e historial de cada producto." />
      <DataTable
        queryKey={inventarioKeys.stocks}
        fetcher={cargar}
        columns={columns}
        defaultSort="nombre"
        buscador="Buscar por nombre o código…"
        filtros={{ almacen_id: almacenId, estado: estado === TODOS ? undefined : estado }}
        toolbar={
          <>
            <Select value={almacen} onValueChange={setAlmacen}>
              <SelectTrigger className="w-52" aria-label="Almacén">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={TODOS}>Todos los almacenes</SelectItem>
                {almacenes.data?.map((a) => (
                  <SelectItem key={a.id} value={String(a.id)}>
                    {a.nombre}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <Select value={estado} onValueChange={setEstado}>
              <SelectTrigger className="w-56" aria-label="Estado del stock">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {ESTADOS.map((e) => (
                  <SelectItem key={e.value} value={e.value}>
                    {e.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <div className="ml-auto flex items-center gap-3">
              {valor !== undefined && (
                <span className="text-muted-foreground text-sm">
                  Valor del inventario: <strong className="text-foreground tabular-nums">{formatMoneda(valor)}</strong>
                </span>
              )}
              <BotonImportar recurso="stock" titulo="Importar stock inicial" queryKey={inventarioKeys.todo} />
            </div>
          </>
        }
      />
      {kardex && almacenes.data && (
        <KardexDialog producto={kardex} almacenes={almacenes.data} almacenInicial={almacenId} onCerrar={() => setKardex(undefined)} />
      )}
    </>
  )
}
