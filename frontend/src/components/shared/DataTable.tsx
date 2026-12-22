import { useState, type ReactNode } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import {
  flexRender,
  getCoreRowModel,
  getFilteredRowModel,
  getPaginationRowModel,
  getSortedRowModel,
  useReactTable,
  type Cell,
  type ColumnDef,
  type Header,
  type SortingState,
  type Table as TablaTanstack,
} from '@tanstack/react-table'
import { ArrowDownIcon, ArrowUpDownIcon, ArrowUpIcon, ChevronLeftIcon, ChevronRightIcon, InboxIcon, SearchIcon } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { useDebounce } from '@/hooks/use-debounce'
import { useIsMobile } from '@/hooks/use-mobile'
import { mensajeError } from '@/lib/errors'
import { cn } from '@/lib/utils'
import type { ListParams, Paginated } from '@/types/api'

export type DataTableColumn<T> = ColumnDef<T, unknown> & {
  /**
   * La columna es ordenable. Con datos del servidor es el campo de ?sort=; con datos locales basta cualquier valor
   * (se ordena por el valor de la columna: necesita accessorKey o accessorFn).
   */
  sortKey?: string
  /** Alineación del encabezado, las celdas y el pie. Los importes van a la derecha. */
  alinear?: 'derecha' | 'centro'
  /** Etiqueta en la vista de tarjetas cuando el encabezado no es un texto. */
  etiqueta?: string
  /** En pantallas chicas: «titulo» encabeza la tarjeta (por defecto la primera columna); «ocultar» no se muestra. */
  movil?: 'titulo' | 'ocultar'
}

const POR_PAGINA = [15, 30, 50, 100]
const claseAlinear = (a?: DataTableColumn<unknown>['alinear']) => (a === 'derecha' ? 'text-right' : a === 'centro' ? 'text-center' : undefined)
const def = <T,>(c: { columnDef: ColumnDef<T, unknown> }) => c.columnDef as DataTableColumn<T>

interface Comunes<T> {
  columns: DataTableColumn<T>[]
  /** Texto del buscador; false lo oculta. */
  buscador?: string | false
  toolbar?: ReactNode
  vacio?: string
  /** Clase de la fila (p. ej. resaltar una anulada). */
  claseFila?: (fila: T) => string | undefined
}

interface Servidor<T> extends Comunes<T> {
  queryKey: readonly unknown[]
  fetcher: (params: ListParams) => Promise<Paginated<T>>
  filtros?: Record<string, string | number | undefined>
  defaultSort?: string
  /** Si alguna fila visible lo cumple, la tabla se refresca sola cada pocos segundos. */
  refrescarSi?: (fila: T) => boolean
}

interface Local<T> extends Comunes<T> {
  /** Filas ya cargadas. undefined = cargando. */
  datos: T[] | undefined
  cargando?: boolean
  error?: unknown
  /** Filas por página; false = todas (detalles cortos, como los ítems de un comprobante). */
  porPagina?: number | false
  /** Orden inicial: id de columna, con «-» delante para descendente. */
  ordenInicial?: string
}

/**
 * Tabla del sistema. Con `fetcher` pagina, busca y ordena en el servidor (convención ListQuery del backend); con
 * `datos` lo hace en el navegador. En pantallas grandes es una tabla (con desplazamiento horizontal si no entra);
 * en el celular cada fila es una tarjeta con «etiqueta: valor».
 */
export function DataTable<T>(props: Servidor<T> | Local<T>) {
  return 'fetcher' in props ? <TablaServidor {...props} /> : <TablaLocal {...props} />
}

function TablaServidor<T>({
  queryKey,
  fetcher,
  columns,
  filtros = {},
  buscador = 'Buscar…',
  defaultSort,
  toolbar,
  vacio,
  refrescarSi,
  claseFila,
}: Servidor<T>) {
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(15)
  const [search, setSearch] = useState('')
  const [sort, setSort] = useState<string | undefined>(defaultSort)
  const searchDebounced = useDebounce(search)

  // Al cambiar un filtro se vuelve a la primera página.
  const claveFiltros = JSON.stringify(filtros)
  const [filtrosPrevios, setFiltrosPrevios] = useState(claveFiltros)
  if (filtrosPrevios !== claveFiltros) {
    setFiltrosPrevios(claveFiltros)
    setPage(1)
  }

  const params: ListParams = { page, per_page: perPage, search: searchDebounced || undefined, sort, ...filtros }
  const { data, isPending, isFetching, error } = useQuery({
    queryKey: [...queryKey, params],
    queryFn: () => fetcher(params),
    placeholderData: keepPreviousData,
    refetchInterval: ({ state }) => (refrescarSi && state.data?.data.some(refrescarSi) ? 8000 : false),
  })

  const table = useReactTable({
    data: data?.data ?? [],
    columns,
    getCoreRowModel: getCoreRowModel(),
    manualPagination: true,
    pageCount: data?.meta.last_page ?? 1,
  })

  const meta = data?.meta
  return (
    <Vista
      table={table}
      columnas={columns.length}
      buscador={buscador}
      busqueda={search}
      alBuscar={(v) => {
        setSearch(v)
        setPage(1)
      }}
      toolbar={toolbar}
      error={error}
      cargando={isPending}
      actualizando={isFetching && !isPending}
      vacio={vacio}
      claseFila={claseFila}
      orden={(c) => {
        const k = def(c).sortKey
        return k ? (sort === k ? 'asc' : sort === `-${k}` ? 'desc' : false) : null
      }}
      alOrdenar={(c) => {
        const k = def(c).sortKey
        if (!k) return
        setSort((a) => (a === k ? `-${k}` : a === `-${k}` ? undefined : k))
        setPage(1)
      }}
      fijarOrden={(c, dir) => {
        const k = def(c).sortKey
        setSort(k && dir ? (dir === 'desc' ? `-${k}` : k) : undefined)
        setPage(1)
      }}
      paginacion={
        meta && meta.total > 0
          ? {
              desde: meta.from ?? 0,
              hasta: meta.to ?? 0,
              total: meta.total,
              pagina: meta.current_page,
              paginas: meta.last_page,
              porPagina: perPage,
              irA: setPage,
              alCambiarPorPagina: (n) => {
                setPerPage(n)
                setPage(1)
              },
            }
          : undefined
      }
    />
  )
}

function TablaLocal<T>({ datos, cargando, error, columns, buscador = false, toolbar, vacio, porPagina = 15, ordenInicial, claseFila }: Local<T>) {
  const [busqueda, setBusqueda] = useState('')
  const [sorting, setSorting] = useState<SortingState>(ordenInicial ? [{ id: ordenInicial.replace(/^-/, ''), desc: ordenInicial.startsWith('-') }] : [])
  const [pagination, setPagination] = useState({ pageIndex: 0, pageSize: porPagina || 1_000_000 })
  const table = useReactTable({
    data: datos ?? [],
    columns: columns.map((c) => ({ ...c, enableSorting: !!c.sortKey })),
    state: { globalFilter: busqueda, sorting, pagination },
    onSortingChange: setSorting,
    onPaginationChange: setPagination,
    onGlobalFilterChange: setBusqueda,
    getCoreRowModel: getCoreRowModel(),
    getFilteredRowModel: getFilteredRowModel(),
    getSortedRowModel: getSortedRowModel(),
    getPaginationRowModel: getPaginationRowModel(),
    autoResetPageIndex: true,
  })
  const filas = table.getFilteredRowModel().rows.length
  const { pageIndex, pageSize } = table.getState().pagination

  return (
    <Vista
      table={table}
      columnas={columns.length}
      buscador={buscador}
      busqueda={busqueda}
      alBuscar={(v) => table.setGlobalFilter(v)}
      toolbar={toolbar}
      error={error}
      cargando={cargando ?? datos === undefined}
      vacio={vacio}
      claseFila={claseFila}
      orden={(c) => (def(c).sortKey ? table.getColumn(c.id)?.getIsSorted() || false : null)}
      alOrdenar={(c) => table.getColumn(c.id)?.toggleSorting()}
      fijarOrden={(c, dir) => (dir ? table.getColumn(c.id)?.toggleSorting(dir === 'desc') : table.resetSorting(true))}
      paginacion={
        porPagina && filas > Math.min(pageSize, POR_PAGINA[0])
          ? {
              desde: pageIndex * pageSize + 1,
              hasta: Math.min((pageIndex + 1) * pageSize, filas),
              total: filas,
              pagina: pageIndex + 1,
              paginas: table.getPageCount(),
              porPagina: pageSize,
              irA: (p) => table.setPageIndex(p - 1),
              alCambiarPorPagina: (n) => table.setPageSize(n),
            }
          : undefined
      }
    />
  )
}

interface Paginacion {
  desde: number
  hasta: number
  total: number
  pagina: number
  paginas: number
  porPagina: number
  irA: (pagina: number) => void
  alCambiarPorPagina: (n: number) => void
}

interface VistaProps<T> {
  table: TablaTanstack<T>
  columnas: number
  buscador: string | false
  busqueda: string
  alBuscar: (v: string) => void
  toolbar?: ReactNode
  error?: unknown
  cargando: boolean
  actualizando?: boolean
  vacio?: string
  claseFila?: (fila: T) => string | undefined
  /** null = la columna no se ordena. */
  orden: (c: Header<T, unknown>['column']) => 'asc' | 'desc' | false | null
  alOrdenar: (c: Header<T, unknown>['column']) => void
  /** Orden elegido desde el selector del celular; false lo quita. */
  fijarOrden: (c: Header<T, unknown>['column'], dir: 'asc' | 'desc' | false) => void
  paginacion?: Paginacion
}

/** Presentación común: buscador y barra, tabla o tarjetas, pie de totales y paginación. */
function Vista<T>({
  table,
  columnas,
  buscador,
  busqueda,
  alBuscar,
  toolbar,
  error,
  cargando,
  actualizando,
  vacio = 'No hay registros.',
  claseFila,
  orden,
  alOrdenar,
  fijarOrden,
  paginacion,
}: VistaProps<T>) {
  const movil = useIsMobile()
  const ordenables = table.getAllLeafColumns().filter((c) => orden(c) !== null)
  const ordenActual = ordenables.map((c) => [c, orden(c)] as const).find(([, e]) => e)
  const conSelectorOrden = movil && ordenables.length > 0
  const filas = table.getRowModel().rows
  const conPie = table.getFooterGroups().some((g) => g.headers.some((h) => h.column.columnDef.footer))

  return (
    <div className="min-w-0 space-y-3">
      {(buscador !== false || toolbar || conSelectorOrden) && (
        <div className="flex flex-wrap items-center gap-2">
          {buscador !== false && (
            <div className="relative w-full sm:max-w-xs">
              <SearchIcon className="text-muted-foreground absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
              <Input value={busqueda} onChange={(e) => alBuscar(e.target.value)} placeholder={buscador} className="pl-8" />
            </div>
          )}
          {toolbar}
          {conSelectorOrden && (
            <Select
              value={ordenActual ? `${ordenActual[0].id}:${ordenActual[1]}` : 'ninguno'}
              onValueChange={(v) => {
                if (v === 'ninguno') return ordenActual && fijarOrden(ordenActual[0], false)
                const [id, dir] = v.split(':')
                const c = ordenables.find((x) => x.id === id)
                if (c) fijarOrden(c, dir as 'asc' | 'desc')
              }}
            >
              <SelectTrigger className="w-full" aria-label="Ordenar por">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="ninguno">Orden predeterminado</SelectItem>
                {ordenables.flatMap((c) => [
                  <SelectItem key={`${c.id}:asc`} value={`${c.id}:asc`}>
                    {etiqueta(c)} (ascendente)
                  </SelectItem>,
                  <SelectItem key={`${c.id}:desc`} value={`${c.id}:desc`}>
                    {etiqueta(c)} (descendente)
                  </SelectItem>,
                ])}
              </SelectContent>
            </Select>
          )}
        </div>
      )}

      {error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(error)}</AlertDescription>
        </Alert>
      ) : null}

      {cargando ? (
        movil ? (
          <div className="grid gap-2">
            {Array.from({ length: 4 }).map((_, i) => (
              <Skeleton key={i} className="h-24 rounded-xl" />
            ))}
          </div>
        ) : (
          <Table>
            <Encabezado table={table} orden={orden} alOrdenar={alOrdenar} />
            <TableBody>
              {Array.from({ length: 5 }).map((_, i) => (
                <TableRow key={i}>
                  {Array.from({ length: columnas }).map((_, j) => (
                    <TableCell key={j}>
                      <Skeleton className="h-4 w-full max-w-40" />
                    </TableCell>
                  ))}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )
      ) : filas.length === 0 ? (
        <div className="text-muted-foreground flex h-32 flex-col items-center justify-center gap-2 text-sm">
          <InboxIcon className="size-6" />
          {vacio}
        </div>
      ) : movil ? (
        <Tarjetas table={table} actualizando={actualizando} claseFila={claseFila} conPie={conPie} />
      ) : (
        <Table>
          <Encabezado table={table} orden={orden} alOrdenar={alOrdenar} />
          <TableBody className={actualizando ? 'opacity-60 transition-opacity' : undefined}>
            {filas.map((row) => (
              <TableRow key={row.id} className={claseFila?.(row.original)}>
                {row.getVisibleCells().map((cell) => (
                  <TableCell key={cell.id} className={claseAlinear(def(cell.column).alinear)}>
                    {flexRender(cell.column.columnDef.cell, cell.getContext())}
                  </TableCell>
                ))}
              </TableRow>
            ))}
          </TableBody>
          {conPie && (
            <TableFooter>
              {table.getFooterGroups().map((g) => (
                <TableRow key={g.id}>
                  {g.headers.map((h) => (
                    <TableCell key={h.id} className={cn('font-bold', claseAlinear(def(h.column).alinear))}>
                      {h.isPlaceholder ? null : flexRender(h.column.columnDef.footer, h.getContext())}
                    </TableCell>
                  ))}
                </TableRow>
              ))}
            </TableFooter>
          )}
        </Table>
      )}

      {paginacion && <Paginador {...paginacion} />}
    </div>
  )
}

function Encabezado<T>({ table, orden, alOrdenar }: Pick<VistaProps<T>, 'table' | 'orden' | 'alOrdenar'>) {
  return (
    <TableHeader>
      {table.getHeaderGroups().map((hg) => (
        <TableRow key={hg.id}>
          {hg.headers.map((header) => {
            const contenido = header.isPlaceholder ? null : flexRender(header.column.columnDef.header, header.getContext())
            const estado = orden(header.column)
            const alinear = def(header.column).alinear
            return (
              <TableHead key={header.id} className={claseAlinear(alinear)}>
                {estado !== null ? (
                  <Button variant="ghost" size="sm" className={alinear === 'derecha' ? '-mr-2.5' : '-ml-2.5'} onClick={() => alOrdenar(header.column)}>
                    {contenido}
                    {estado === 'asc' ? <ArrowUpIcon /> : estado === 'desc' ? <ArrowDownIcon /> : <ArrowUpDownIcon className="opacity-40" />}
                  </Button>
                ) : (
                  contenido
                )}
              </TableHead>
            )
          })}
        </TableRow>
      ))}
    </TableHeader>
  )
}

/** Etiqueta de una columna para la vista de tarjetas. */
function etiqueta<T>(c: Header<T, unknown>['column']): string {
  const d = def(c)
  return d.etiqueta ?? (typeof d.header === 'string' ? d.header : '')
}

/** Vista de celular: una tarjeta por fila. */
function Tarjetas<T>({
  table,
  actualizando,
  claseFila,
  conPie,
}: {
  table: TablaTanstack<T>
  actualizando?: boolean
  claseFila?: (fila: T) => string | undefined
  conPie: boolean
}) {
  return (
    <div className={cn('grid gap-2', actualizando && 'opacity-60 transition-opacity')}>
      {table.getRowModel().rows.map((row) => {
        const celdas = row.getVisibleCells().filter((c) => def(c.column).movil !== 'ocultar')
        const titulo = celdas.find((c) => def(c.column).movil === 'titulo') ?? celdas.find((c) => c.column.id !== 'acciones')
        const acciones = celdas.find((c) => c.column.id === 'acciones')
        const resto = celdas.filter((c) => c !== titulo && c !== acciones)
        const render = (c: Cell<T, unknown>) => flexRender(c.column.columnDef.cell, c.getContext())
        return (
          <div key={row.id} className={cn('bg-card rounded-xl border p-3.5', claseFila?.(row.original))}>
            <div className="flex items-start justify-between gap-2">
              <div className="min-w-0 flex-1">{titulo && render(titulo)}</div>
              {acciones && <div className="-mt-1 -mr-1 shrink-0">{render(acciones)}</div>}
            </div>
            {resto.length > 0 && (
              <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-2.5 text-sm">
                {resto.map((c) => (
                  <div key={c.id} className="min-w-0">
                    <dt className="text-muted-foreground text-xs">{etiqueta(c.column)}</dt>
                    <dd className="mt-0.5 min-w-0 break-words">{render(c)}</dd>
                  </div>
                ))}
              </dl>
            )}
          </div>
        )
      })}
      {conPie && (
        <div className="bg-muted/50 grid grid-cols-2 gap-x-4 gap-y-2 rounded-xl p-3.5 text-sm">
          {table
            .getFooterGroups()
            .flatMap((g) => g.headers)
            .filter((h) => h.column.columnDef.footer)
            .map((h) => (
              <div key={h.id} className={typeof h.column.columnDef.footer === 'string' ? 'col-span-2' : undefined}>
                {typeof h.column.columnDef.footer !== 'string' && <div className="text-muted-foreground text-xs">{etiqueta(h.column)}</div>}
                <div className="font-bold">{flexRender(h.column.columnDef.footer, h.getContext())}</div>
              </div>
            ))}
        </div>
      )}
    </div>
  )
}

function Paginador({ desde, hasta, total, pagina, paginas, porPagina, irA, alCambiarPorPagina }: Paginacion) {
  return (
    <div className="text-muted-foreground flex flex-wrap items-center justify-between gap-2 text-sm">
      <span>
        {desde}-{hasta} de {total}
      </span>
      <div className="flex items-center gap-2">
        <Select value={String(porPagina)} onValueChange={(v) => alCambiarPorPagina(Number(v))}>
          <SelectTrigger size="sm" className="w-20" aria-label="Filas por página">
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {POR_PAGINA.map((n) => (
              <SelectItem key={n} value={String(n)}>
                {n}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        <span className="hidden sm:inline">
          Página {pagina} de {paginas}
        </span>
        <span className="sm:hidden">
          {pagina}/{paginas}
        </span>
        <Button variant="outline" size="icon-sm" disabled={pagina <= 1} onClick={() => irA(pagina - 1)} aria-label="Página anterior">
          <ChevronLeftIcon />
        </Button>
        <Button variant="outline" size="icon-sm" disabled={pagina >= paginas} onClick={() => irA(pagina + 1)} aria-label="Página siguiente">
          <ChevronRightIcon />
        </Button>
      </div>
    </div>
  )
}
