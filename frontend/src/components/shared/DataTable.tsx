import { Fragment, useLayoutEffect, useRef, useState, type ReactNode } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import {
  flexRender,
  getCoreRowModel,
  getFilteredRowModel,
  getPaginationRowModel,
  getSortedRowModel,
  useReactTable,
  type ColumnDef,
  type Header,
  type SortingState,
  type Table as TablaTanstack,
} from '@tanstack/react-table'
import {
  ArrowDownIcon,
  ArrowUpDownIcon,
  ArrowUpIcon,
  ChevronLeftIcon,
  ChevronRightIcon,
  InboxIcon,
  MinusIcon,
  PlusIcon,
  SearchIcon,
  SearchXIcon,
  XIcon,
} from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { useDebounce } from '@/hooks/use-debounce'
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
  /** Etiqueta en el desplegable de la fila cuando el encabezado no es un texto. */
  etiqueta?: string
  /** Si la tabla no entra: «titulo» nunca se esconde (por defecto, la primera columna); «ocultar» se esconde antes que las demás. */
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
 * `datos` lo hace en el navegador. En cualquier pantalla se ajusta al ancho sin desplazamiento horizontal: las columnas
 * que no entran se esconden y cada fila las muestra con su botón «+».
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

type Columna<T> = Header<T, unknown>['column']

interface VistaProps<T> {
  table: TablaTanstack<T>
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
  orden: (c: Columna<T>) => 'asc' | 'desc' | false | null
  alOrdenar: (c: Columna<T>) => void
  paginacion?: Paginacion
}

/**
 * Columnas que se esconden cuando la tabla no entra, en ese orden: primero las marcadas `movil: 'ocultar'`, luego de
 * derecha a izquierda. Nunca se esconden la columna título (la marcada o la primera) ni las acciones.
 */
function ordenOcultables<T>(columnas: Columna<T>[]): Columna<T>[] {
  const titulo = columnas.find((c) => def(c).movil === 'titulo') ?? columnas.find((c) => c.id !== 'acciones')
  const candidatas = columnas.filter((c) => c !== titulo && c.id !== 'acciones').reverse()
  return [...candidatas.filter((c) => def(c).movil === 'ocultar'), ...candidatas.filter((c) => def(c).movil !== 'ocultar')]
}

/**
 * Ajusta la tabla al ancho disponible sin desplazamiento horizontal: tras cada render, si el contenido no entra, esconde
 * una columna más; si el contenedor cambia de ancho o llegan otros datos, vuelve a empezar con todas.
 */
function useColumnasQueEntran<T>(table: TablaTanstack<T>) {
  const contenedor = useRef<HTMLDivElement>(null)
  const [ancho, setAncho] = useState(0)
  const [ocultas, setOcultas] = useState(0)
  const [ajustar, setAjustar] = useState(false)

  const clave = `${ancho}|${table.getAllLeafColumns().length}`
  const datos = table.options.data
  const [previo, setPrevio] = useState({ clave, datos })
  if (previo.clave !== clave || previo.datos !== datos) {
    setPrevio({ clave, datos })
    setOcultas(0)
    setAjustar(false)
  }

  useLayoutEffect(() => {
    const el = contenedor.current
    if (!el) return
    const obs = new ResizeObserver(([e]) => setAncho(Math.round(e.contentRect.width)))
    obs.observe(el)
    return () => obs.disconnect()
  }, [])

  const ocultables = ordenOcultables(table.getAllLeafColumns())
  // Medir el DOM tras cada render es justo lo que hace falta: el contenido cambia el ancho. El ciclo termina porque
  // cada paso esconde una columna más (o activa el ajuste de texto) y hay un número finito de ellas.
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useLayoutEffect(() => {
    const caja = contenedor.current?.querySelector<HTMLElement>('[data-slot=table-container]')
    if (!caja || caja.scrollWidth <= caja.clientWidth + 1) return
    // eslint-disable-next-line react/set-state-in-effect
    if (ocultas < ocultables.length) setOcultas(ocultas + 1)
    else if (!ajustar) setAjustar(true)
  })

  return { contenedor, ocultas: new Set(ocultables.slice(0, ocultas).map((c) => c.id)), ajustar }
}

/** Presentación común: buscador y barra, tabla adaptada al ancho con filas desplegables, totales y paginación. */
function Vista<T>({
  table,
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
  paginacion,
}: VistaProps<T>) {
  const { contenedor, ocultas, ajustar } = useColumnasQueEntran(table)
  const [abiertas, setAbiertas] = useState<Set<string>>(new Set())
  const filas = table.getRowModel().rows
  const visibles = table.getAllLeafColumns().filter((c) => !ocultas.has(c.id))
  const escondidas = table.getAllLeafColumns().filter((c) => ocultas.has(c.id))
  const conBoton = escondidas.length > 0
  const totalCeldas = visibles.length + (conBoton ? 1 : 0)
  const pies = table.getFooterGroups().flatMap((g) => g.headers)
  const conPie = pies.some((h) => h.column.columnDef.footer)
  const piesEscondidos = pies.filter((h) => ocultas.has(h.column.id) && h.column.columnDef.footer)

  const alternar = (id: string) =>
    setAbiertas((a) => {
      const n = new Set(a)
      if (n.has(id)) n.delete(id)
      else n.add(id)
      return n
    })

  return (
    <div className="min-w-0 space-y-3">
      {(buscador !== false || toolbar) && (
        <div className="flex flex-wrap items-center gap-2">
          {buscador !== false && (
            <div className="relative w-full sm:max-w-xs">
              <SearchIcon className="text-muted-foreground absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
              <Input
                value={busqueda}
                onChange={(e) => alBuscar(e.target.value)}
                placeholder={buscador}
                aria-label={buscador || 'Buscar'}
                className={cn('pl-8', busqueda && 'pr-8')}
              />
              {busqueda && (
                <Button
                  variant="ghost"
                  size="icon-xs"
                  className="absolute top-1/2 right-1.5 -translate-y-1/2"
                  onClick={() => alBuscar('')}
                  aria-label="Limpiar búsqueda"
                >
                  <XIcon />
                </Button>
              )}
            </div>
          )}
          {toolbar}
        </div>
      )}

      {error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(error)}</AlertDescription>
        </Alert>
      ) : null}

      <div ref={contenedor} className={cn('min-w-0', ajustar && '[&_td]:whitespace-normal [&_th]:whitespace-normal')}>
        <Table>
          <TableHeader>
            {table.getHeaderGroups().map((hg) => (
              <TableRow key={hg.id}>
                {conBoton && <TableHead className="w-9 px-0" aria-label="Más datos" />}
                {hg.headers
                  .filter((h) => !ocultas.has(h.column.id))
                  .map((header) => {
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
          <TableBody className={actualizando ? 'opacity-60 transition-opacity' : undefined}>
            {cargando ? (
              Array.from({ length: 5 }).map((_, i) => (
                <TableRow key={i}>
                  {Array.from({ length: totalCeldas }).map((_, j) => (
                    <TableCell key={j}>
                      <Skeleton className="h-4 w-full max-w-40 min-w-6" />
                    </TableCell>
                  ))}
                </TableRow>
              ))
            ) : filas.length === 0 ? (
              <TableRow>
                <TableCell colSpan={totalCeldas} className="h-32 text-center whitespace-normal">
                  {/* Con una búsqueda escrita, el vacío es «sin resultados», no «todavía no hay registros». */}
                  {busqueda.trim() ? (
                    <div className="text-muted-foreground flex flex-col items-center gap-2">
                      <SearchXIcon className="text-primary size-6" />
                      <span>Ningún resultado para «{busqueda.trim()}».</span>
                      <Button variant="ghost" size="sm" onClick={() => alBuscar('')}>
                        Limpiar búsqueda
                      </Button>
                    </div>
                  ) : (
                    <div className="text-muted-foreground flex flex-col items-center gap-2">
                      <InboxIcon className="text-primary size-6" />
                      {vacio}
                    </div>
                  )}
                </TableCell>
              </TableRow>
            ) : (
              filas.map((row) => {
                const abierta = conBoton && abiertas.has(row.id)
                return (
                  <Fragment key={row.id}>
                    <TableRow className={cn(claseFila?.(row.original), abierta && 'border-b-0')} data-state={abierta ? 'selected' : undefined}>
                      {conBoton && (
                        <TableCell className="w-9 px-0 pl-2">
                          <BotonDesplegar abierta={abierta} onClick={() => alternar(row.id)} />
                        </TableCell>
                      )}
                      {row
                        .getVisibleCells()
                        .filter((c) => !ocultas.has(c.column.id))
                        .map((cell) => (
                          <TableCell key={cell.id} className={claseAlinear(def(cell.column).alinear)}>
                            {flexRender(cell.column.columnDef.cell, cell.getContext())}
                          </TableCell>
                        ))}
                    </TableRow>
                    {abierta && (
                      <TableRow className={cn('hover:bg-transparent', claseFila?.(row.original))}>
                        <TableCell colSpan={totalCeldas} className="bg-muted/30 px-4 pt-1 pb-3 whitespace-normal">
                          <Detalle
                            datos={row
                              .getVisibleCells()
                              .filter((c) => ocultas.has(c.column.id))
                              .map((c) => ({ id: c.id, etiqueta: etiqueta(c.column), valor: flexRender(c.column.columnDef.cell, c.getContext()) }))}
                          />
                        </TableCell>
                      </TableRow>
                    )}
                  </Fragment>
                )
              })
            )}
          </TableBody>
          {conPie && !cargando && filas.length > 0 && (
            <TableFooter>
              <TableRow>
                {conBoton && <TableCell className="w-9 px-0" />}
                {pies
                  .filter((h) => !ocultas.has(h.column.id))
                  .map((h) => (
                    <TableCell key={h.id} className={cn('font-bold', claseAlinear(def(h.column).alinear))}>
                      {h.isPlaceholder ? null : flexRender(h.column.columnDef.footer, h.getContext())}
                    </TableCell>
                  ))}
              </TableRow>
              {piesEscondidos.length > 0 && (
                <TableRow>
                  <TableCell colSpan={totalCeldas} className="px-4 pb-3 whitespace-normal">
                    <Detalle
                      negrita
                      datos={piesEscondidos.map((h) => ({
                        id: h.id,
                        etiqueta: etiqueta(h.column),
                        valor: flexRender(h.column.columnDef.footer, h.getContext()),
                      }))}
                    />
                  </TableCell>
                </TableRow>
              )}
            </TableFooter>
          )}
        </Table>
      </div>

      {paginacion && <Paginador {...paginacion} />}
    </div>
  )
}

function BotonDesplegar({ abierta, onClick }: { abierta: boolean; onClick: () => void }) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-expanded={abierta}
      aria-label={abierta ? 'Ocultar datos' : 'Ver más datos'}
      className={cn(
        'focus-visible:ring-ring/50 grid size-5 place-items-center rounded-full transition-colors outline-none focus-visible:ring-[3px]',
        abierta ? 'bg-destructive text-white' : 'bg-primary text-primary-foreground hover:bg-primary/85',
      )}
    >
      {abierta ? <MinusIcon className="size-3.5" strokeWidth={3} /> : <PlusIcon className="size-3.5" strokeWidth={3} />}
    </button>
  )
}

/** Las columnas escondidas de una fila (o del pie), como «etiqueta: valor». */
function Detalle({ datos, negrita }: { datos: { id: string; etiqueta: string; valor: ReactNode }[]; negrita?: boolean }) {
  return (
    <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2 lg:grid-cols-3">
      {datos.map((d) => (
        <div
          key={d.id}
          className="flex min-w-0 items-baseline justify-between gap-3 border-b border-dashed py-1.5 last:border-b-0 sm:block sm:border-b-0 sm:py-0"
        >
          <dt className="text-muted-foreground shrink-0 text-xs">{d.etiqueta}</dt>
          <dd className={cn('min-w-0 text-right break-words sm:mt-0.5 sm:text-left', negrita && 'font-bold')}>{d.valor}</dd>
        </div>
      ))}
    </dl>
  )
}

/** Etiqueta de una columna en el desplegable cuando el encabezado no es un texto. */
function etiqueta<T>(c: Columna<T>): string {
  const d = def(c)
  return d.etiqueta ?? (typeof d.header === 'string' ? d.header : '')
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
