import { useState, type ReactNode } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { flexRender, getCoreRowModel, useReactTable, type ColumnDef } from '@tanstack/react-table'
import { ArrowDownIcon, ArrowUpDownIcon, ArrowUpIcon, ChevronLeftIcon, ChevronRightIcon, InboxIcon, SearchIcon } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { useDebounce } from '@/hooks/use-debounce'
import { mensajeError } from '@/lib/errors'
import type { ListParams, Paginated } from '@/types/api'

export type DataTableColumn<T> = ColumnDef<T, unknown> & {
  /** Nombre del campo para ?sort= en el backend; si existe, la columna es ordenable. */
  sortKey?: string
}

interface Props<T> {
  queryKey: readonly unknown[]
  fetcher: (params: ListParams) => Promise<Paginated<T>>
  columns: DataTableColumn<T>[]
  filtros?: Record<string, string | number | undefined>
  buscador?: string | false
  defaultSort?: string
  toolbar?: ReactNode
  vacio?: string
  /** Si alguna fila visible lo cumple, la tabla se refresca sola cada pocos segundos. */
  refrescarSi?: (fila: T) => boolean
}

/**
 * Tabla con paginación, búsqueda y orden en el servidor (convención ListQuery del backend).
 */
export function DataTable<T>({
  queryKey,
  fetcher,
  columns,
  filtros = {},
  buscador = 'Buscar…',
  defaultSort,
  toolbar,
  vacio = 'No hay registros.',
  refrescarSi,
}: Props<T>) {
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

  const alternarOrden = (key: string) => {
    setSort((actual) => (actual === key ? `-${key}` : actual === `-${key}` ? undefined : key))
    setPage(1)
  }

  const meta = data?.meta

  return (
    <div className="space-y-3">
      {(buscador !== false || toolbar) && (
        <div className="flex flex-wrap items-center gap-2">
          {buscador !== false && (
            <div className="relative w-full max-w-xs">
              <SearchIcon className="text-muted-foreground absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
              <Input
                value={search}
                onChange={(e) => {
                  setSearch(e.target.value)
                  setPage(1)
                }}
                placeholder={buscador}
                className="pl-8"
              />
            </div>
          )}
          {toolbar}
        </div>
      )}

      {error && (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(error)}</AlertDescription>
        </Alert>
      )}

      <div className="overflow-hidden rounded-lg border">
        <Table>
          <TableHeader className="bg-muted/50">
            {table.getHeaderGroups().map((hg) => (
              <TableRow key={hg.id}>
                {hg.headers.map((header) => {
                  const sortKey = (header.column.columnDef as DataTableColumn<T>).sortKey
                  const contenido = header.isPlaceholder ? null : flexRender(header.column.columnDef.header, header.getContext())
                  return (
                    <TableHead key={header.id}>
                      {sortKey ? (
                        <Button variant="ghost" size="sm" className="-ml-2.5" onClick={() => alternarOrden(sortKey)}>
                          {contenido}
                          {sort === sortKey ? <ArrowUpIcon /> : sort === `-${sortKey}` ? <ArrowDownIcon /> : <ArrowUpDownIcon className="opacity-40" />}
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
          <TableBody className={isFetching && !isPending ? 'opacity-60 transition-opacity' : undefined}>
            {isPending ? (
              Array.from({ length: 5 }).map((_, i) => (
                <TableRow key={i}>
                  {columns.map((_, j) => (
                    <TableCell key={j}>
                      <Skeleton className="h-4 w-full max-w-40" />
                    </TableCell>
                  ))}
                </TableRow>
              ))
            ) : table.getRowModel().rows.length === 0 ? (
              <TableRow>
                <TableCell colSpan={columns.length} className="h-32 text-center">
                  <div className="text-muted-foreground flex flex-col items-center gap-2">
                    <InboxIcon className="size-6" />
                    {vacio}
                  </div>
                </TableCell>
              </TableRow>
            ) : (
              table.getRowModel().rows.map((row) => (
                <TableRow key={row.id}>
                  {row.getVisibleCells().map((cell) => (
                    <TableCell key={cell.id}>{flexRender(cell.column.columnDef.cell, cell.getContext())}</TableCell>
                  ))}
                </TableRow>
              ))
            )}
          </TableBody>
        </Table>
      </div>

      {meta && meta.total > 0 && (
        <div className="text-muted-foreground flex flex-wrap items-center justify-between gap-2 text-sm">
          <span>
            {meta.from}–{meta.to} de {meta.total}
          </span>
          <div className="flex items-center gap-2">
            <Select
              value={String(perPage)}
              onValueChange={(v) => {
                setPerPage(Number(v))
                setPage(1)
              }}
            >
              <SelectTrigger size="sm" className="w-20">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {[15, 30, 50, 100].map((n) => (
                  <SelectItem key={n} value={String(n)}>
                    {n}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <span>
              Página {meta.current_page} de {meta.last_page}
            </span>
            <Button variant="outline" size="icon-sm" disabled={page <= 1} onClick={() => setPage((p) => p - 1)} aria-label="Página anterior">
              <ChevronLeftIcon />
            </Button>
            <Button
              variant="outline"
              size="icon-sm"
              disabled={page >= meta.last_page}
              onClick={() => setPage((p) => p + 1)}
              aria-label="Página siguiente"
            >
              <ChevronRightIcon />
            </Button>
          </div>
        </div>
      )}
    </div>
  )
}
