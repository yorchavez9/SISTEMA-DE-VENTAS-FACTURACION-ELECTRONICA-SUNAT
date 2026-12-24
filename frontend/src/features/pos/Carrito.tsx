import { useState } from 'react'
import { MinusIcon, PencilIcon, PlusIcon, ShoppingBagIcon, SlidersHorizontalIcon, Trash2Icon, UserPlusIcon, XIcon } from 'lucide-react'
import { useSesion } from '@/features/auth/sesion-context'
import { BOLETA, FACTURA, NOTA_VENTA } from '@/features/ventas/api'
import { ResumenTotales } from '@/features/ventas/ResumenTotales'
import { BuscadorCliente } from '@/features/ventas/Selectores'
import { FotoProducto } from '@/components/shared/FotoProducto'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Kbd } from '@/components/ui/kbd'
import { Label } from '@/components/ui/label'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatMoneda } from '@/lib/format'
import { cn } from '@/lib/utils'
import { cantidadValida, descuentoValido, faltaStock, precioValido, sumar, unidad, type Linea } from './tipos'
import type { VentaPos } from './use-venta-pos'

const TIPOS = [
  { tipo: BOLETA, nombre: 'Boleta' },
  { tipo: FACTURA, nombre: 'Factura' },
  { tipo: NOTA_VENTA, nombre: 'Nota de venta' },
]

interface Props {
  v: VentaPos
  conNota: boolean
  onCobrar: () => void
  onNuevoCliente: () => void
  onVaciar: () => void
  className?: string
}

/** Comprobante, cliente, productos y total. El botón de cobro queda siempre a la vista. */
export function Carrito({ v, conNota, onCobrar, onNuevoCliente, onVaciar, className }: Props) {
  const { puede } = useSesion()
  const [editando, setEditando] = useState<number | null>(null)
  const unidades = v.lineas.reduce((s, l) => s + (Number(l.cantidad) || 0), 0)

  return (
    // -mx-2 px-2: el panel toma 8 px del relleno del contenedor para que la lista (que usa -mx-2 por los anillos de
    // foco) quepa sin desbordar; si desborda, al enfocar el navegador desplaza el panel de lado y corta el borde.
    <div className={cn('no-scrollbar -mx-2 flex min-h-0 flex-col overflow-x-hidden overflow-y-auto bg-inherit px-2', className)}>
      <div className="grid gap-3 pb-3">
        <Comprobante v={v} conNota={conNota} />
        <div className="flex gap-2">
          <BuscadorCliente id="cliente" cliente={v.cliente} vacio={v.factura ? 'Cliente con RUC' : 'Consumidor final'} onElegir={v.setCliente} />
          {v.cliente && (
            <Button type="button" variant="ghost" size="icon" aria-label="Quitar cliente" onClick={() => v.setCliente(null)}>
              <XIcon />
            </Button>
          )}
          {puede('terceros.crear') && (
            <Button type="button" variant="outline" size="icon" aria-label="Nuevo cliente" onClick={onNuevoCliente}>
              <UserPlusIcon />
            </Button>
          )}
        </div>
      </div>

      <div className="flex items-center justify-between pt-1 pb-2">
        <p className="text-sm font-medium">
          Productos {v.lineas.length > 0 && <span className="text-muted-foreground font-normal tabular-nums">· {formatCantidad(unidades)}</span>}
        </p>
        {v.lineas.length > 0 && (
          <Button type="button" variant="ghost" size="xs" className="text-muted-foreground" onClick={onVaciar}>
            Vaciar
            <Kbd className="ml-0.5 hidden sm:inline-flex">F8</Kbd>
          </Button>
        )}
      </div>

      <div className="no-scrollbar -mx-2 min-h-28 flex-1 overflow-y-auto px-2">
        {v.lineas.length === 0 ? (
          <div className="grid h-full min-h-28 place-content-center justify-items-center gap-3 py-8 text-center">
            <span className="bg-muted text-muted-foreground grid size-12 place-items-center rounded-2xl">
              <ShoppingBagIcon className="size-5" />
            </span>
            <p className="text-muted-foreground text-sm">Toque un producto o escanee su código</p>
          </div>
        ) : (
          <ul className="grid gap-1">
            {v.lineas.map((l, i) => (
              <LineaCarrito
                key={l.producto.id}
                l={l}
                v={v}
                total={v.alDia && v.totales?.lineas[i] ? formatMoneda(v.totales.lineas[i], v.moneda) : null}
                editando={editando === l.producto.id}
                onEditar={() => setEditando(editando === l.producto.id ? null : l.producto.id)}
                conDescuento={puede('ventas.descuento_extra')}
              />
            ))}
          </ul>
        )}
      </div>

      <div className="sticky bottom-0 grid gap-3 bg-inherit pt-4">
        {v.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(v.error)}</AlertDescription>
          </Alert>
        ) : v.totales ? (
          <div className={cn('transition-opacity', !v.alDia && 'opacity-60')}>
            <ResumenTotales t={v.totales} moneda={v.moneda} />
          </div>
        ) : v.lineas.length > 0 ? (
          <Skeleton className="h-16" />
        ) : null}
        {v.sinRuc && v.lineas.length > 0 && <p className="text-destructive text-sm">La factura necesita un cliente con RUC.</p>}
        {v.tc && v.listo && (
          <p className="text-muted-foreground text-xs tabular-nums">
            Se cobra {formatMoneda(v.aCobrar)} al tipo de cambio {v.tc}
          </p>
        )}
        <Button size="lg" className="h-14 justify-between rounded-xl px-5 text-base" disabled={!v.listo} onClick={onCobrar}>
          <span className="flex items-center gap-2">
            Cobrar
            <Kbd className="hidden sm:inline-flex">F4</Kbd>
          </span>
          <span className="tabular-nums">{v.totales ? formatMoneda(v.porPagar, v.moneda) : formatMoneda(0, v.moneda)}</span>
        </Button>
      </div>
    </div>
  )
}

/** Tipo de comprobante en un toque; serie, moneda, envío, almacén y lista, solo si hay para elegir. */
function Comprobante({ v, conNota }: { v: VentaPos; conNota: boolean }) {
  const { o } = v
  const tipoActual = v.interna ? NOTA_VENTA : o.series.find((s) => String(s.id) === v.serieId)?.tipo_comprobante
  const tipos = TIPOS.filter((t) => (t.tipo === NOTA_VENTA ? conNota : o.series.some((s) => s.tipo_comprobante === t.tipo)))
  const seriesDelTipo = o.series.filter((s) => s.tipo_comprobante === tipoActual)
  const avanzadas = o.almacenes.length > 1 || o.listas_precio.length > 0
  const boletaEnSoles = tipoActual === BOLETA && v.moneda === 'PEN'

  return (
    <div className="grid gap-2">
      <div className="flex gap-2">
        <div className="bg-muted grid flex-1 auto-cols-fr grid-flow-col gap-0.5 rounded-xl p-1" role="radiogroup" aria-label="Comprobante">
          {tipos.map((t) => (
            <button
              key={t.tipo}
              type="button"
              role="radio"
              aria-checked={tipoActual === t.tipo}
              onClick={() => v.setSerieId(t.tipo === NOTA_VENTA ? NOTA_VENTA : String(o.series.find((s) => s.tipo_comprobante === t.tipo)?.id))}
              className={cn(
                'focus-ring h-8 truncate rounded-lg px-2 text-sm transition-colors',
                tipoActual === t.tipo ? 'bg-background text-foreground font-medium' : 'text-muted-foreground hover:text-foreground',
              )}
            >
              {t.nombre}
            </button>
          ))}
        </div>
        {avanzadas && (
          <Popover>
            <PopoverTrigger asChild>
              <Button type="button" variant="outline" size="icon" className="size-10 rounded-xl" aria-label="Almacén y lista de precios">
                <SlidersHorizontalIcon />
              </Button>
            </PopoverTrigger>
            <PopoverContent align="end" className="grid w-64 gap-3">
              {o.almacenes.length > 1 && (
                <div className="grid gap-1.5">
                  <Label>Almacén</Label>
                  <Opciones
                    valor={String(v.almacenId)}
                    alCambiar={(x) => v.setAlmacenId(Number(x))}
                    opciones={o.almacenes.map((a) => [String(a.id), a.nombre])}
                  />
                  <p className="text-muted-foreground text-xs">Al cambiarlo se vacía el carrito.</p>
                </div>
              )}
              {o.listas_precio.length > 0 && (
                <div className="grid gap-1.5">
                  <Label>Precios</Label>
                  <Opciones
                    valor={String(v.listaId ?? 'normal')}
                    alCambiar={(x) => v.setListaId(x === 'normal' ? null : Number(x))}
                    opciones={[['normal', 'Precio normal'], ...o.listas_precio.map((l): [string, string] => [String(l.id), l.nombre])]}
                  />
                </div>
              )}
            </PopoverContent>
          </Popover>
        )}
      </div>

      {(seriesDelTipo.length > 1 || !v.interna || boletaEnSoles) && (
        <div className="flex flex-wrap gap-2">
          {seriesDelTipo.length > 1 && (
            <Opciones
              etiqueta="Serie"
              className="h-8 w-auto min-w-24 flex-1"
              valor={v.serieId}
              alCambiar={v.setSerieId}
              opciones={seriesDelTipo.map((s): [string, string] => [String(s.id), s.serie])}
            />
          )}
          {!v.interna && (
            <div className="bg-muted flex rounded-lg p-0.5" role="radiogroup" aria-label="Moneda">
              {(['PEN', 'USD'] as const).map((m) => {
                const sinTc = m === 'USD' && !o.tipo_cambio
                return (
                  <button
                    key={m}
                    type="button"
                    role="radio"
                    aria-checked={v.moneda === m}
                    disabled={sinTc}
                    title={sinTc ? 'Registre el tipo de cambio de hoy para vender en dólares' : undefined}
                    onClick={() => v.setMoneda(m)}
                    className={cn(
                      'focus-ring h-7 rounded-md px-2.5 text-xs font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-40',
                      v.moneda === m ? 'bg-background text-foreground' : 'text-muted-foreground hover:text-foreground',
                    )}
                  >
                    {m === 'PEN' ? 'S/' : 'US$'}
                  </button>
                )
              })}
            </div>
          )}
          {boletaEnSoles && (
            <Opciones
              etiqueta="Envío a SUNAT"
              className="h-8 w-auto min-w-36 flex-1"
              valor={v.envio}
              alCambiar={(x) => v.setEnvio(x as typeof v.envio)}
              opciones={[
                ['individual', 'Envío individual'],
                ['resumen', 'Resumen diario'],
              ]}
            />
          )}
        </div>
      )}
    </div>
  )
}

function LineaCarrito({
  l,
  v,
  total,
  editando,
  onEditar,
  conDescuento,
}: {
  l: Linea
  v: VentaPos
  total: string | null
  editando: boolean
  onEditar: () => void
  conDescuento: boolean
}) {
  const p = l.producto
  const sinStock = faltaStock(l)
  const automatico = v.precioDeLinea({ ...l, precio: '' })
  const editado = l.precio !== '' || l.descuento !== ''

  return (
    <li className="animate-in fade-in-0 slide-in-from-right-2 grid grid-cols-[2.75rem_minmax(0,1fr)_auto] gap-x-3 gap-y-2 rounded-xl p-2 duration-200">
      <FotoProducto url={p.imagen_url} nombre={p.nombre} className="row-span-2 size-11 rounded-lg" />
      <div className="grid min-w-0">
        <span className="truncate text-sm font-medium">{p.nombre}</span>
        <button
          type="button"
          onClick={onEditar}
          className="focus-ring text-muted-foreground hover:text-foreground flex w-fit items-center gap-1 rounded text-xs tabular-nums"
        >
          {formatMoneda(v.precioDeLinea(l), v.moneda)} / {unidad(p.unidad)}
          {editado && <span className="text-primary">· editado</span>}
          <PencilIcon className="size-3" />
        </button>
      </div>
      <span className="text-right text-sm font-semibold tabular-nums">{total ?? <Skeleton className="h-4 w-14" />}</span>

      <div className="col-span-2 col-start-2 flex items-center justify-between gap-2">
        <div className="bg-muted flex items-center rounded-lg p-0.5">
          <Button
            variant="ghost"
            size="icon-sm"
            className="size-8"
            aria-label={Number(l.cantidad) <= 1 ? `Quitar ${p.nombre}` : `Quitar uno de ${p.nombre}`}
            onClick={() => (Number(l.cantidad) <= 1 ? v.quitar(p.id) : v.cambiar(p.id, { cantidad: String(sumar(l.cantidad, -1)) }))}
          >
            {Number(l.cantidad) <= 1 ? <Trash2Icon /> : <MinusIcon />}
          </Button>
          <Input
            placeholder="0"
            className="h-8 w-14 border-0 bg-transparent px-1 text-center tabular-nums shadow-none dark:bg-transparent"
            inputMode="decimal"
            autoComplete="off"
            aria-label={`Cantidad de ${p.nombre}`}
            aria-invalid={!cantidadValida(l.cantidad) || sinStock}
            value={l.cantidad}
            onFocus={(e) => e.target.select()}
            onChange={(e) => v.cambiar(p.id, { cantidad: e.target.value.trim() })}
          />
          <Button
            variant="ghost"
            size="icon-sm"
            className="size-8"
            aria-label={`Agregar uno de ${p.nombre}`}
            disabled={faltaStock({ producto: p, cantidad: String(sumar(l.cantidad, 1)) })}
            onClick={() => v.cambiar(p.id, { cantidad: String(sumar(l.cantidad, 1)) })}
          >
            <PlusIcon />
          </Button>
        </div>
        <Button variant="ghost" size="icon-sm" className="text-muted-foreground" aria-label={`Quitar ${p.nombre}`} onClick={() => v.quitar(p.id)}>
          <XIcon />
        </Button>
      </div>

      {sinStock && (
        <p className="text-destructive col-span-2 col-start-2 text-xs">
          Solo hay {formatCantidad(p.stock ?? 0)} {unidad(p.unidad)}.
        </p>
      )}

      {editando && (
        <div className="animate-in fade-in-0 slide-in-from-top-1 col-span-2 col-start-2 grid grid-cols-2 gap-2 duration-150">
          <div className="grid gap-1">
            <Label htmlFor={`precio-${p.id}`} className="text-xs">
              Precio ({v.moneda === 'USD' ? 'US$' : 'S/'})
            </Label>
            <Input
              id={`precio-${p.id}`}
              className="h-8"
              inputMode="decimal"
              autoComplete="off"
              placeholder={String(Number(automatico))}
              aria-invalid={!precioValido(l.precio)}
              value={l.precio}
              onChange={(e) => v.cambiar(p.id, { precio: e.target.value.trim() })}
            />
          </div>
          {conDescuento && (
            <div className="grid gap-1">
              <Label htmlFor={`descuento-${p.id}`} className="text-xs">
                Dscto. sin IGV
              </Label>
              <Input
                id={`descuento-${p.id}`}
                className="h-8"
                inputMode="decimal"
                autoComplete="off"
                placeholder="0.00"
                aria-invalid={!descuentoValido(l.descuento)}
                value={l.descuento}
                onChange={(e) => v.cambiar(p.id, { descuento: e.target.value.trim() })}
              />
            </div>
          )}
          {editadoTexto(l, v)}
        </div>
      )}
    </li>
  )
}

/** Vuelve al precio del catálogo y quita el descuento. */
function editadoTexto(l: Linea, v: VentaPos) {
  if (l.precio === '' && l.descuento === '') return null
  return (
    <button
      type="button"
      className="focus-ring text-primary col-span-2 w-fit rounded text-xs hover:underline"
      onClick={() => v.cambiar(l.producto.id, { precio: '', descuento: '' })}
    >
      Restablecer
    </button>
  )
}

function Opciones({
  etiqueta,
  valor,
  opciones,
  alCambiar,
  className,
}: {
  etiqueta?: string
  valor: string
  opciones: [string, string][]
  alCambiar: (v: string) => void
  className?: string
}) {
  return (
    <Select value={valor} onValueChange={alCambiar}>
      <SelectTrigger className={cn('w-full', className)} aria-label={etiqueta}>
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        {opciones.map(([v, titulo]) => (
          <SelectItem key={v} value={v}>
            {titulo}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  )
}
