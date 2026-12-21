import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { Loader2Icon, PlusIcon } from 'lucide-react'
import { inventarioApi, inventarioKeys, stockEn, type StockProducto } from './api'
import { Button } from '@/components/ui/button'
import { Command, CommandGroup, CommandInput, CommandItem, CommandList } from '@/components/ui/command'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { useDebounce } from '@/hooks/use-debounce'
import { mensajeError } from '@/lib/errors'
import { formatCantidad } from '@/lib/format'

/** Busca por nombre, código interno o de barras. Queda abierto para agregar varios productos seguidos. */
export function BuscadorProducto({ almacenId, excluir, onElegir }: { almacenId: number; excluir: number[]; onElegir: (p: StockProducto) => void }) {
  const [abierto, setAbierto] = useState(false)
  const [texto, setTexto] = useState('')
  const escrito = texto.trim()
  const q = useDebounce(escrito, 300)
  const busqueda = useQuery({
    queryKey: [...inventarioKeys.stocks, 'buscador', q],
    queryFn: () => inventarioApi.stocks({ search: q || undefined, per_page: 20, sort: 'nombre' }),
    enabled: abierto,
    placeholderData: keepPreviousData,
    staleTime: 0,
  })
  // Mientras carga no se puede elegir: el stock mostrado podría ser de una búsqueda anterior.
  const buscando = busqueda.isFetching || q !== escrito
  const items = (busqueda.data?.data ?? []).filter((p) => !excluir.includes(p.id))

  return (
    <Popover open={abierto} onOpenChange={setAbierto} modal>
      <PopoverTrigger asChild>
        <Button type="button" variant="outline" className="justify-self-start">
          <PlusIcon />
          Agregar producto
        </Button>
      </PopoverTrigger>
      <PopoverContent align="start" className="w-[min(28rem,85vw)] p-0">
        <Command shouldFilter={false}>
          <CommandInput placeholder="Nombre, código o código de barras" value={texto} onValueChange={setTexto} maxLength={100} />
          <CommandList>
            {(buscando || busqueda.error || items.length === 0) && (
              <div className="text-muted-foreground flex items-center gap-2 px-3 py-2 text-xs" role="status">
                {buscando && <Loader2Icon className="size-3 animate-spin" />}
                {buscando ? 'Buscando…' : busqueda.error ? mensajeError(busqueda.error) : 'Sin resultados.'}
              </div>
            )}
            <CommandGroup>
              {items.map((p) => (
                <CommandItem
                  key={p.id}
                  value={String(p.id)}
                  disabled={buscando}
                  onSelect={() => {
                    onElegir(p)
                    setTexto('')
                  }}
                >
                  <div className="grid min-w-0 flex-1 leading-tight">
                    <span className="truncate">{p.nombre}</span>
                    <span className="text-muted-foreground font-mono text-xs">{p.sku}</span>
                  </div>
                  <span className="text-muted-foreground text-xs tabular-nums">
                    {formatCantidad(stockEn(p, almacenId))} {p.unidad}
                  </span>
                </CommandItem>
              ))}
            </CommandGroup>
          </CommandList>
        </Command>
      </PopoverContent>
    </Popover>
  )
}
