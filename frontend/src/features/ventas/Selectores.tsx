import { useState, type ReactNode } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { ChevronsUpDownIcon, Loader2Icon, PlusIcon } from 'lucide-react'
import { ventasApi, ventasKeys, type ProductoVenta } from './api'
import { tercerosApi, tercerosKeys, type Tercero } from '@/features/terceros/api'
import { Button } from '@/components/ui/button'
import { Command, CommandGroup, CommandInput, CommandItem, CommandList } from '@/components/ui/command'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { useDebounce } from '@/hooks/use-debounce'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatMoneda } from '@/lib/format'
import type { Paginated } from '@/types/api'

interface BuscadorProps<T> {
  trigger: ReactNode
  placeholder: string
  queryKey: readonly unknown[]
  buscar: (texto: string | undefined) => Promise<Paginated<T>>
  fila: (item: T) => ReactNode
  excluir?: number[]
  cerrarAlElegir?: boolean
  onElegir: (item: T) => void
}

function Buscador<T extends { id: number }>({ trigger, placeholder, queryKey, buscar, fila, excluir = [], cerrarAlElegir, onElegir }: BuscadorProps<T>) {
  const [abierto, setAbierto] = useState(false)
  const [texto, setTexto] = useState('')
  const escrito = texto.trim()
  const q = useDebounce(escrito, 300)
  const busqueda = useQuery({
    queryKey: [...queryKey, 'buscador', q],
    queryFn: () => buscar(q || undefined),
    enabled: abierto,
    placeholderData: keepPreviousData,
    staleTime: 0,
  })
  // Mientras carga no se puede elegir: precio y stock podrían ser de una búsqueda anterior.
  const buscando = busqueda.isFetching || q !== escrito
  const items = (busqueda.data?.data ?? []).filter((x) => !excluir.includes(x.id))

  return (
    <Popover open={abierto} onOpenChange={setAbierto}>
      <PopoverTrigger asChild>{trigger}</PopoverTrigger>
      <PopoverContent align="start" className="w-[min(30rem,90vw)] p-0">
        <Command shouldFilter={false}>
          <CommandInput placeholder={placeholder} value={texto} onValueChange={setTexto} maxLength={100} />
          <CommandList>
            {(buscando || busqueda.error || items.length === 0) && (
              <div className="text-muted-foreground flex items-center gap-2 px-3 py-2 text-xs" role="status">
                {buscando && <Loader2Icon className="size-3 animate-spin" />}
                {buscando ? 'Buscando…' : busqueda.error ? mensajeError(busqueda.error) : 'Sin resultados.'}
              </div>
            )}
            <CommandGroup>
              {items.map((x) => (
                <CommandItem
                  key={x.id}
                  value={String(x.id)}
                  disabled={buscando}
                  onSelect={() => {
                    onElegir(x)
                    setTexto('')
                    if (cerrarAlElegir) setAbierto(false)
                  }}
                >
                  {fila(x)}
                </CommandItem>
              ))}
            </CommandGroup>
          </CommandList>
        </Command>
      </PopoverContent>
    </Popover>
  )
}

export function BuscadorProductoVenta({ almacenId, excluir, onElegir }: { almacenId: number; excluir: number[]; onElegir: (p: ProductoVenta) => void }) {
  return (
    <Buscador
      trigger={
        <Button type="button" variant="outline" className="justify-self-start" disabled={!almacenId}>
          <PlusIcon />
          Agregar producto
        </Button>
      }
      placeholder="Nombre, código o código de barras"
      queryKey={[...ventasKeys.productos, almacenId]}
      buscar={(search) => ventasApi.productos({ search, almacen_id: almacenId, per_page: 20 })}
      excluir={excluir}
      onElegir={onElegir}
      fila={(p) => (
        <>
          <div className="grid min-w-0 flex-1 leading-tight">
            <span className="truncate">{p.nombre}</span>
            <span className="text-muted-foreground font-mono text-xs">{p.sku}</span>
          </div>
          <div className="grid text-right text-xs leading-tight tabular-nums">
            <span>{formatMoneda(p.precio_venta)}</span>
            <span className="text-muted-foreground">{p.stock === null ? 'Servicio' : `${formatCantidad(p.stock)} ${p.unidad}`}</span>
          </div>
        </>
      )}
    />
  )
}

export type ClienteVenta = Pick<Tercero, 'id' | 'tipo_doc' | 'num_doc' | 'razon_social'> & { dias_credito?: number }

export function BuscadorCliente({ id, cliente, vacio, onElegir }: { id: string; cliente: ClienteVenta | null; vacio: string; onElegir: (t: Tercero) => void }) {
  return (
    <Buscador
      trigger={
        <Button id={id} type="button" variant="outline" className="min-w-0 flex-1 justify-between font-normal">
          <span className="truncate">{cliente ? `${cliente.num_doc} · ${cliente.razon_social}` : vacio}</span>
          <ChevronsUpDownIcon className="opacity-50" />
        </Button>
      }
      placeholder="Nombre, RUC o DNI"
      queryKey={tercerosKeys.todo}
      buscar={(search) => tercerosApi.listar({ search, rol: 'cliente', activo: 1, per_page: 20, sort: 'razon_social' })}
      cerrarAlElegir
      onElegir={onElegir}
      fila={(t) => (
        <div className="grid min-w-0 leading-tight">
          <span className="truncate">{t.razon_social}</span>
          <span className="text-muted-foreground text-xs tabular-nums">{t.num_doc}</span>
        </div>
      )}
    />
  )
}
