import { useState } from 'react'
import { Controller, type Control, type FieldPath, type FieldValues } from 'react-hook-form'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { ChevronsUpDownIcon, Loader2Icon, XIcon } from 'lucide-react'
import { catalogoApi } from './api'
import { Button } from '@/components/ui/button'
import { Command, CommandGroup, CommandInput, CommandItem, CommandList } from '@/components/ui/command'
import { Field, FieldError, FieldLabel } from '@/components/ui/field'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { useDebounce } from '@/hooks/use-debounce'
import { mensajeError } from '@/lib/errors'

interface Props<T extends FieldValues> {
  control: Control<T>
  name: FieldPath<T>
  className?: string
}

/** Buscador del catálogo 25 de SUNAT. El valor del formulario es el código de 8 dígitos o ''. */
export function CampoProductoSunat<T extends FieldValues>({ control, name, className }: Props<T>) {
  return (
    <Controller
      control={control}
      name={name}
      render={({ field, fieldState }) => (
        <Field data-invalid={fieldState.invalid} className={className}>
          <FieldLabel htmlFor={name}>Código de producto SUNAT</FieldLabel>
          <Buscador id={name} valor={field.value ?? ''} onCambio={field.onChange} />
          <FieldError errors={[fieldState.error]} />
        </Field>
      )}
    />
  )
}

function Buscador({ id, valor, onCambio }: { id: string; valor: string; onCambio: (codigo: string) => void }) {
  const [abierto, setAbierto] = useState(false)
  const [texto, setTexto] = useState('')
  const [elegido, setElegido] = useState<{ codigo: string; descripcion: string } | null>(null)
  const escrito = texto.trim()
  const q = useDebounce(escrito, 450)

  const busqueda = useQuery({
    queryKey: ['producto-sunat', 'buscar', q.toLowerCase()],
    queryFn: () => catalogoApi.buscarSunat(q),
    enabled: abierto && q.length >= 2,
    placeholderData: keepPreviousData,
    staleTime: Infinity,
    retry: false,
  })
  // Al editar solo se conoce el código guardado: se busca su descripción.
  const detalle = useQuery({
    queryKey: ['producto-sunat', 'codigo', valor],
    queryFn: () => catalogoApi.productoSunat(valor),
    enabled: /^\d{8}$/.test(valor) && elegido?.codigo !== valor,
    staleTime: Infinity,
    retry: false,
  })
  const descripcion = elegido?.codigo === valor ? elegido.descripcion : detalle.data?.descripcion

  const elegir = (item: { codigo: string; descripcion: string } | null) => {
    setElegido(item)
    onCambio(item?.codigo ?? '')
    setAbierto(false)
    setTexto('')
  }

  const corto = escrito.length < 2
  const buscando = !corto && (busqueda.isFetching || q !== escrito)
  const items = corto || busqueda.error ? [] : (busqueda.data?.data ?? [])
  const total = busqueda.data?.total ?? 0

  return (
    <div className="flex gap-1">
      {/* modal: sin él, la lista no se puede desplazar dentro de un diálogo. */}
      <Popover open={abierto} onOpenChange={setAbierto} modal>
        <PopoverTrigger asChild>
          <Button id={id} type="button" variant="outline" className="min-w-0 flex-1 justify-between font-normal">
            {valor ? (
              <span className="truncate">
                <span className="font-mono">{valor}</span>
                {descripcion && ` · ${descripcion}`}
              </span>
            ) : (
              <span className="text-muted-foreground">Buscar en el catálogo de SUNAT…</span>
            )}
            <ChevronsUpDownIcon className="opacity-50" />
          </Button>
        </PopoverTrigger>
        <PopoverContent align="start" className="w-(--radix-popover-trigger-width) p-0">
          <Command shouldFilter={false}>
            <CommandInput placeholder="Nombre o código, p. ej. teclado" value={texto} onValueChange={setTexto} maxLength={100} />
            <CommandList>
              <div className="text-muted-foreground flex items-center gap-2 px-3 py-2 text-xs" role="status">
                {buscando && <Loader2Icon className="size-3 animate-spin" />}
                {corto
                  ? 'Escriba al menos 2 caracteres.'
                  : buscando
                    ? 'Buscando…'
                    : busqueda.error
                      ? mensajeError(busqueda.error)
                      : items.length === 0
                        ? 'Sin resultados. Pruebe un sinónimo o un término más general: SUNAT usa «notebook», no «laptop».'
                        : total > items.length
                          ? `Se muestran ${items.length} de ${total}. Escriba más para afinar.`
                          : `${total} resultado${total === 1 ? '' : 's'}.`}
              </div>
              {items.length > 0 && (
                <CommandGroup className={buscando ? 'opacity-50' : undefined}>
                  {items.map((i) => (
                    <CommandItem key={i.codigo} value={i.codigo} data-checked={i.codigo === valor} onSelect={() => elegir(i)}>
                      <span className="text-muted-foreground font-mono text-xs">{i.codigo}</span>
                      <span className="whitespace-normal">{i.descripcion}</span>
                    </CommandItem>
                  ))}
                </CommandGroup>
              )}
              {/* Sin conexión con la API todavía se puede ingresar un código conocido. */}
              {!buscando && busqueda.error && /^\d{8}$/.test(escrito) && (
                <CommandGroup>
                  <CommandItem value="manual" onSelect={() => elegir({ codigo: escrito, descripcion: 'sin comprobar' })}>
                    Usar el código {escrito} sin comprobar
                  </CommandItem>
                </CommandGroup>
              )}
            </CommandList>
          </Command>
        </PopoverContent>
      </Popover>
      {valor && (
        <Button type="button" variant="ghost" size="icon" aria-label="Quitar código SUNAT" onClick={() => elegir(null)}>
          <XIcon />
        </Button>
      )}
    </div>
  )
}
