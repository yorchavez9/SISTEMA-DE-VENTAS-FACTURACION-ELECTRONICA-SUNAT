import { useEffect, useRef, useState, type RefObject } from 'react'
import { keepPreviousData, useInfiniteQuery, useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { LayoutGridIcon, ListIcon, Loader2Icon, PackageSearchIcon, PlusIcon, ScanBarcodeIcon, SearchIcon, XIcon } from 'lucide-react'
import { enMoneda, precioDe, ventasApi, ventasKeys, type ProductoVenta } from '@/features/ventas/api'
import { FotoProducto } from '@/components/shared/FotoProducto'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Kbd } from '@/components/ui/kbd'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { useDebounce } from '@/hooks/use-debounce'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatMoneda } from '@/lib/format'
import { cn } from '@/lib/utils'
import { unidad, usePreferencia } from './tipos'

const POR_PAGINA = 48

interface Props {
  buscador: RefObject<HTMLInputElement | null>
  almacenId: number
  listaId: number | null
  /** Tipo de cambio si se vende en dólares. */
  tc: string | null
  /** Cantidad de cada producto en el carrito. */
  enCarrito: Map<number, string>
  onElegir: (p: ProductoVenta) => void
}

/** Precio que se cobra por una unidad y, si una lista lo rebaja o hay precio por volumen, la promoción. */
function precios(p: ProductoVenta, listaId: number | null, tc: string | null) {
  const moneda = tc ? 'USD' : 'PEN'
  const unidadPrecio = precioDe(p, listaId, '1')
  const tramo = p.precios
    .filter((x) => x.lista_precio_id === listaId && Number(x.cantidad_minima) > 1 && Number(x.precio) < Number(unidadPrecio))
    .sort((a, b) => Number(a.cantidad_minima) - Number(b.cantidad_minima))[0]
  return {
    precio: formatMoneda(enMoneda(unidadPrecio, tc), moneda),
    antes: Number(unidadPrecio) < Number(p.precio_venta) ? formatMoneda(enMoneda(p.precio_venta, tc), moneda) : null,
    volumen: tramo ? `Desde ${formatCantidad(tramo.cantidad_minima)}: ${formatMoneda(enMoneda(tramo.precio, tc), moneda)}` : null,
  }
}

export function Catalogo({ buscador, almacenId, listaId, tc, enCarrito, onElegir }: Props) {
  const [texto, setTexto] = useState('')
  const [leyendo, setLeyendo] = useState(false)
  const [categoria, setCategoria] = useState<number | null>(null)
  const [disponibles, setDisponibles] = usePreferencia('pos.disponibles', false)
  const [vista, setVista] = usePreferencia<'cuadricula' | 'lista'>('pos.vista', 'cuadricula')
  const q = useDebounce(texto.trim(), 250)

  const categorias = useQuery({ queryKey: [...ventasKeys.todo, 'categorias'], queryFn: ventasApi.categorias, staleTime: 5 * 60_000 })
  const filtros = { search: q || undefined, almacen_id: almacenId, categoria_id: categoria ?? undefined, disponibles: disponibles ? (1 as const) : undefined }
  const lista = useInfiniteQuery({
    queryKey: [...ventasKeys.productos, 'pos', filtros],
    queryFn: ({ pageParam }) => ventasApi.productos({ ...filtros, per_page: POR_PAGINA, page: pageParam }),
    initialPageParam: 1,
    getNextPageParam: (u) => (u.meta.current_page < u.meta.last_page ? u.meta.current_page + 1 : undefined),
    placeholderData: keepPreviousData,
    staleTime: 0,
  })
  const productos = lista.data?.pages.flatMap((p) => p.data) ?? []
  const { hasNextPage, isFetchingNextPage, fetchNextPage } = lista

  // Carga la siguiente página antes de llegar al final.
  const fin = useRef<HTMLDivElement>(null)
  useEffect(() => {
    const el = fin.current
    if (!el || !hasNextPage) return
    const o = new IntersectionObserver(([e]) => e.isIntersecting && !isFetchingNextPage && void fetchNextPage(), { rootMargin: '800px' })
    o.observe(el)
    return () => o.disconnect()
  }, [hasNextPage, isFetchingNextPage, fetchNextPage])

  /** El lector escribe el código y pulsa Enter: se consulta al momento, sin esperar a la lista. */
  const leer = async () => {
    const codigo = texto.trim()
    if (!codigo || leyendo) return
    setLeyendo(true)
    try {
      const { data } = await ventasApi.productos({ search: codigo, almacen_id: almacenId, per_page: 24 })
      const exacto = data.find((p) => p.codigo_barras === codigo || p.sku.toLowerCase() === codigo.toLowerCase()) ?? (data.length === 1 ? data[0] : null)
      if (exacto) {
        onElegir(exacto)
        setTexto('')
      } else if (data.length === 0) {
        toast.error(`No se encontró "${codigo}".`)
        buscador.current?.select()
      }
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setLeyendo(false)
    }
  }

  const ocupado = lista.isPlaceholderData // precio y stock podrían ser de la búsqueda anterior

  return (
    <section aria-label="Productos" className="grid min-w-0 content-start gap-4">
      <div className="grid grid-cols-[minmax(0,1fr)] gap-3">
        <form
          className="relative"
          onSubmit={(e) => {
            e.preventDefault()
            void leer()
          }}
        >
          {leyendo ? (
            <Loader2Icon className="text-muted-foreground absolute top-1/2 left-3.5 size-4.5 -translate-y-1/2 animate-spin" />
          ) : (
            <SearchIcon className="text-muted-foreground absolute top-1/2 left-3.5 size-4.5 -translate-y-1/2" />
          )}
          <Input
            ref={buscador}
            autoFocus
            autoComplete="off"
            maxLength={100}
            className="h-12 rounded-xl pr-20 pl-11 text-base md:text-sm"
            aria-label="Buscar producto por nombre, código o código de barras"
            placeholder="Buscar o escanear código"
            value={texto}
            onChange={(e) => setTexto(e.target.value)}
            onKeyDown={(e) => e.key === 'Escape' && texto && (e.preventDefault(), setTexto(''))}
          />
          <span className="absolute top-1/2 right-3 flex -translate-y-1/2 items-center gap-1.5">
            {texto ? (
              <Button type="button" variant="ghost" size="icon-xs" aria-label="Limpiar búsqueda" onClick={() => (setTexto(''), buscador.current?.focus())}>
                <XIcon />
              </Button>
            ) : (
              <ScanBarcodeIcon className="text-muted-foreground size-4" aria-hidden />
            )}
            <Kbd className="text-muted-foreground hidden sm:inline-flex">F2</Kbd>
          </span>
        </form>

        <div className="flex items-center gap-3">
          <div className="no-scrollbar -mx-1 flex min-w-0 flex-1 gap-1.5 overflow-x-auto px-1 py-0.5" role="tablist" aria-label="Categorías">
            {[{ id: null, nombre: 'Todo' }, ...(categorias.data ?? [])].map((c) => (
              <button
                key={c.id ?? 'todo'}
                type="button"
                role="tab"
                aria-selected={categoria === c.id}
                onClick={() => setCategoria(c.id)}
                className={cn(
                  'focus-ring h-8 shrink-0 rounded-full px-3.5 text-sm whitespace-nowrap transition-colors',
                  categoria === c.id ? 'bg-primary-solid font-medium text-white' : 'bg-muted text-muted-foreground hover:bg-accent hover:text-foreground',
                )}
              >
                {c.nombre}
              </button>
            ))}
          </div>
          <label className="text-muted-foreground flex shrink-0 cursor-pointer items-center gap-2 text-sm">
            <Switch size="sm" checked={disponibles} onCheckedChange={setDisponibles} />
            <span className="hidden sm:inline">Con stock</span>
            <span className="sm:hidden">Stock</span>
          </label>
          <div className="bg-muted hidden shrink-0 rounded-lg p-0.5 sm:flex" role="group" aria-label="Vista">
            {(
              [
                ['cuadricula', LayoutGridIcon, 'Cuadrícula'],
                ['lista', ListIcon, 'Lista'],
              ] as const
            ).map(([v, Icono, nombre]) => (
              <Button
                key={v}
                type="button"
                size="icon-sm"
                variant="ghost"
                aria-label={`Vista en ${nombre.toLowerCase()}`}
                aria-pressed={vista === v}
                onClick={() => setVista(v)}
                className={cn('size-7', vista === v && 'bg-background text-foreground hover:bg-background')}
              >
                <Icono />
              </Button>
            ))}
          </div>
        </div>
      </div>

      {lista.error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(lista.error)}</AlertDescription>
        </Alert>
      ) : !lista.data ? (
        <Cargando vista={vista} />
      ) : productos.length === 0 ? (
        <div className="grid justify-items-center gap-3 py-16 text-center">
          <span className="bg-muted text-muted-foreground grid size-12 place-items-center rounded-2xl">
            <PackageSearchIcon className="size-6" />
          </span>
          <p className="font-medium">Sin productos</p>
          <p className="text-muted-foreground text-sm">{q ? `Nada coincide con "${q}".` : disponibles ? 'No hay productos con stock en este almacén.' : 'No hay productos en esta categoría.'}</p>
        </div>
      ) : (
        <div className={cn('transition-opacity', ocupado && 'opacity-60')}>
          {vista === 'cuadricula' ? (
            <ul className="grid grid-cols-[repeat(auto-fill,minmax(min(9.25rem,calc(50%-0.375rem)),1fr))] gap-3">
              {productos.map((p, i) => (
                <Tarjeta key={p.id} p={p} listaId={listaId} tc={tc} cantidad={enCarrito.get(p.id)} prioridad={i < 12} deshabilitado={ocupado} onElegir={onElegir} />
              ))}
            </ul>
          ) : (
            <ul className="grid gap-1">
              {productos.map((p, i) => (
                <Fila key={p.id} p={p} listaId={listaId} tc={tc} cantidad={enCarrito.get(p.id)} prioridad={i < 12} deshabilitado={ocupado} onElegir={onElegir} />
              ))}
            </ul>
          )}
          <div ref={fin} className="grid place-items-center py-6">
            {isFetchingNextPage && <Loader2Icon className="text-muted-foreground size-5 animate-spin" />}
          </div>
        </div>
      )}
    </section>
  )
}

interface ItemProps {
  p: ProductoVenta
  listaId: number | null
  tc: string | null
  cantidad: string | undefined
  prioridad: boolean
  deshabilitado: boolean
  onElegir: (p: ProductoVenta) => void
}

function Disponibilidad({ p }: { p: ProductoVenta }) {
  if (p.stock === null) return <span className="text-muted-foreground">Servicio</span>
  const hay = Number(p.stock) > 0
  return (
    <span className={cn('inline-flex items-center gap-1.5', hay ? 'text-muted-foreground' : 'text-destructive')}>
      <span className={cn('size-1.5 rounded-full', hay ? 'bg-emerald-500' : 'bg-destructive')} aria-hidden />
      {hay ? `${formatCantidad(p.stock)} ${unidad(p.unidad)}` : 'Agotado'}
    </span>
  )
}

function EnCarrito({ cantidad, className }: { cantidad: string | undefined; className?: string }) {
  if (!cantidad) return null
  return (
    <span
      key={cantidad} // vuelve a animarse con cada unidad agregada
      aria-label={`${formatCantidad(cantidad)} en el carrito`}
      className={cn('bg-primary-solid animate-in zoom-in-50 grid h-6 min-w-6 place-items-center rounded-full px-1.5 text-xs font-semibold text-white tabular-nums duration-200', className)}
    >
      {formatCantidad(cantidad)}
    </span>
  )
}

function Tarjeta({ p, listaId, tc, cantidad, prioridad, deshabilitado, onElegir }: ItemProps) {
  const agotado = p.stock !== null && Number(p.stock) <= 0
  const { precio, antes, volumen } = precios(p, listaId, tc)
  return (
    <li className="[contain-intrinsic-size:auto_15rem] [content-visibility:auto]">
      <button
        type="button"
        disabled={agotado || deshabilitado}
        onClick={() => onElegir(p)}
        className="group focus-ring bg-card hover:bg-accent/60 relative grid h-full w-full content-start gap-2.5 rounded-2xl p-2 text-left transition-[background-color,transform] duration-150 active:scale-[0.97] disabled:cursor-not-allowed"
      >
        <div className="relative overflow-hidden rounded-xl">
          <FotoProducto
            url={p.imagen_url}
            nombre={p.nombre}
            prioridad={prioridad}
            className={cn('transition-transform duration-300 group-hover:scale-[1.04]', agotado && 'opacity-50 grayscale')}
          />
          {(antes || volumen) && !agotado && (
            <span className="absolute top-2 left-2 rounded-md bg-emerald-600 px-1.5 py-0.5 text-[0.7rem] font-semibold text-white">{antes ? 'Oferta' : 'x volumen'}</span>
          )}
          <EnCarrito cantidad={cantidad} className="absolute top-2 right-2" />
          {!agotado && (
            <span className="bg-primary-solid absolute right-2 bottom-2 grid size-8 translate-y-1 place-items-center rounded-full text-white opacity-0 transition-all duration-200 group-hover:translate-y-0 group-hover:opacity-100 group-focus-visible:translate-y-0 group-focus-visible:opacity-100">
              <PlusIcon className="size-4" />
            </span>
          )}
        </div>
        <div className="grid gap-1 px-1 pb-1">
          <span className="line-clamp-2 min-h-[2.5em] text-sm leading-tight font-medium">{p.nombre}</span>
          <span className="flex flex-wrap items-baseline gap-x-1.5">
            <span className="text-base font-semibold tracking-tight tabular-nums">{precio}</span>
            {antes && <span className="text-muted-foreground text-xs tabular-nums line-through">{antes}</span>}
          </span>
          {volumen && <span className="text-xs font-medium text-emerald-700 tabular-nums dark:text-emerald-400">{volumen}</span>}
          <span className="text-xs">
            <Disponibilidad p={p} />
          </span>
        </div>
      </button>
    </li>
  )
}

function Fila({ p, listaId, tc, cantidad, prioridad, deshabilitado, onElegir }: ItemProps) {
  const agotado = p.stock !== null && Number(p.stock) <= 0
  const { precio, antes, volumen } = precios(p, listaId, tc)
  return (
    <li className="[contain-intrinsic-size:auto_4rem] [content-visibility:auto]">
      <button
        type="button"
        disabled={agotado || deshabilitado}
        onClick={() => onElegir(p)}
        className="group focus-ring hover:bg-accent/60 flex w-full items-center gap-3 rounded-xl p-2 text-left transition-colors active:scale-[0.99] disabled:cursor-not-allowed"
      >
        <FotoProducto url={p.imagen_url} nombre={p.nombre} prioridad={prioridad} className={cn('size-12 shrink-0 rounded-lg', agotado && 'opacity-50 grayscale')} />
        <span className="grid min-w-0 flex-1 gap-0.5">
          <span className="truncate text-sm font-medium">{p.nombre}</span>
          <span className="text-muted-foreground flex min-w-0 gap-3 text-xs">
            <span className="truncate">{p.sku}</span>
            <Disponibilidad p={p} />
          </span>
        </span>
        <span className="grid shrink-0 justify-items-end gap-0.5">
          <span className="text-sm font-semibold tabular-nums">{precio}</span>
          {(antes || volumen) && <span className="text-xs text-emerald-700 tabular-nums dark:text-emerald-400">{antes ? `Antes ${antes}` : volumen}</span>}
        </span>
        <EnCarrito cantidad={cantidad} />
        <span className="bg-muted text-muted-foreground group-hover:bg-primary-solid grid size-8 shrink-0 place-items-center rounded-full transition-colors group-hover:text-white">
          <PlusIcon className="size-4" />
        </span>
      </button>
    </li>
  )
}

function Cargando({ vista }: { vista: 'cuadricula' | 'lista' }) {
  return vista === 'cuadricula' ? (
    <div className="grid grid-cols-[repeat(auto-fill,minmax(min(9.25rem,calc(50%-0.375rem)),1fr))] gap-3" aria-busy>
      {Array.from({ length: 12 }, (_, i) => (
        <div key={i} className="grid gap-2.5 p-2">
          <Skeleton className="aspect-square rounded-xl" />
          <Skeleton className="h-4 w-4/5" />
          <Skeleton className="h-4 w-1/2" />
        </div>
      ))}
    </div>
  ) : (
    <div className="grid gap-1" aria-busy>
      {Array.from({ length: 8 }, (_, i) => (
        <Skeleton key={i} className="h-16 rounded-xl" />
      ))}
    </div>
  )
}
