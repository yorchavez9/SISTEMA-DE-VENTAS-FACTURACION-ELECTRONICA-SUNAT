import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router'
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { Loader2Icon, MinusIcon, PlusIcon, PrinterIcon, SearchIcon, Trash2Icon, UserPlusIcon, XIcon } from 'lucide-react'
import { toast } from 'sonner'
import { AbrirTurno } from '@/features/caja/AbrirTurno'
import { cajaApi, cajaKeys, type Pago } from '@/features/caja/api'
import { CobroDialog } from '@/features/caja/CobroDialog'
import { useSesion } from '@/features/auth/sesion-context'
import { inventarioKeys } from '@/features/inventario/api'
import { TerceroDialog } from '@/features/terceros/TerceroDialog'
import { abrirPdf, FACTURA, NOTA_VENTA, precioDe, TIPOS_COMPROBANTE, ventasApi, ventasKeys, type Comprobante, type OpcionesVenta, type ProductoVenta } from '@/features/ventas/api'
import { ResumenTotales } from '@/features/ventas/ResumenTotales'
import { BuscadorCliente, type ClienteVenta } from '@/features/ventas/Selectores'
import { useCalculo } from '@/features/ventas/use-calculo'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { useDebounce } from '@/hooks/use-debounce'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatMoneda } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

type Turno = NonNullable<OpcionesVenta['turno']>

export function PosPage() {
  const { puede } = useSesion()
  const conNota = puede('cotizaciones.crear')
  const opciones = useQuery({ queryKey: ventasKeys.opciones, queryFn: ventasApi.opciones, staleTime: 0 })
  const o = opciones.data
  const series = (o?.puede_emitir ? o.series : []).filter((s) => s.sucursal_id === o?.turno?.caja.sucursal_id)
  const almacenes = o?.almacenes.filter((a) => a.sucursal_id === o.turno?.caja.sucursal_id) ?? []

  return (
    <>
      <PageHeader titulo="Punto de venta" descripcion={o?.turno ? `${o.turno.caja.nombre} · F2 buscar, F4 cobrar` : 'Venta rápida al contado.'} />
      {opciones.error ? (
        <Aviso texto={mensajeError(opciones.error)} />
      ) : !o ? (
        <Skeleton className="h-64" />
      ) : !o.puede_emitir && !conNota ? (
        <Aviso texto="Conecte la API de facturación en Configuración > Facturación electrónica antes de vender." />
      ) : !o.turno ? (
        <SinTurno />
      ) : (series.length === 0 && !conNota) || almacenes.length === 0 ? (
        <Aviso texto="La sucursal de su caja necesita un almacén activo y una serie de boleta o factura sincronizada con la API." />
      ) : (
        <Venta key={o.turno.id} o={{ ...o, series, almacenes }} turno={o.turno} conNota={conNota} />
      )}
    </>
  )
}

function Aviso({ texto }: { texto: string }) {
  return (
    <Alert>
      <AlertDescription>{texto}</AlertDescription>
    </Alert>
  )
}

function SinTurno() {
  const { puede } = useSesion()
  const actual = useQuery({ queryKey: cajaKeys.actual, queryFn: cajaApi.actual, enabled: puede('caja.ver'), staleTime: 0 })
  if (!puede('caja.ver')) return <Aviso texto="Para usar el punto de venta debe abrir un turno de caja, y su rol no tiene ese permiso. Pídalo al administrador." />
  if (actual.error) return <Aviso texto={mensajeError(actual.error)} />
  return actual.data ? <AbrirTurno cajas={actual.data.cajas} /> : <Skeleton className="h-64" />
}

interface Linea {
  producto: ProductoVenta
  cantidad: string
}

const cantidadValida = (c: string) => /^\d{1,9}(\.\d{1,6})?$/.test(c) && Number(c) > 0

function Venta({ o, turno, conNota }: { o: OpcionesVenta; turno: Turno; conNota: boolean }) {
  const { puede } = useSesion()
  const queryClient = useQueryClient()
  const buscador = useRef<HTMLInputElement>(null)
  const clave = useRef(nuevaIdempotencyKey())
  const [serieId, setSerieId] = useState(String((o.series.find((s) => s.tipo_comprobante !== FACTURA) ?? o.series[0])?.id ?? NOTA_VENTA))
  const [almacenId, setAlmacenId] = useState(o.almacenes[0].id)
  const [listaId, setListaId] = useState<number | null>(null)
  const [envio, setEnvio] = useState(o.boleta_envio)
  const [cliente, setCliente] = useState<ClienteVenta | null>(null)
  const [nuevoCliente, setNuevoCliente] = useState(false)
  const [lineas, setLineas] = useState<Linea[]>([])
  const [cobrando, setCobrando] = useState(false)
  const [hecha, setHecha] = useState<{ venta: Comprobante; vuelto: number } | null>(null)

  const interna = serieId === NOTA_VENTA
  const factura = o.series.find((s) => String(s.id) === serieId)?.tipo_comprobante === FACTURA
  const faltaStock = (l: Linea) => l.producto.stock !== null && Number(l.cantidad) > Number(l.producto.stock)
  const validas = lineas.length > 0 && lineas.every((l) => cantidadValida(l.cantidad))
  const venta = {
    serie_id: interna ? null : Number(serieId),
    nota_venta: interna,
    almacen_id: almacenId,
    lista_precio_id: listaId,
    forma_pago: 'contado',
    tercero_id: cliente?.id ?? null,
    items: lineas.map((l) => ({ producto_id: l.producto.id, cantidad: l.cantidad, precio_unitario: precioDe(l.producto, listaId, l.cantidad) })),
  }
  const { totales, alDia, porPagar, error } = useCalculo(validas ? venta : null)
  const sinRuc = factura && cliente?.tipo_doc !== '6'
  const listo = validas && alDia && !lineas.some(faltaStock) && !sinRuc

  const agregar = (p: ProductoVenta) => {
    const previa = lineas.find((l) => l.producto.id === p.id)
    const cantidad = previa ? String(Math.round((Number(previa.cantidad) + 1) * 1e6) / 1e6) : '1'
    if (p.stock !== null && Number(cantidad) > Number(p.stock)) {
      toast.error(`${p.nombre}: hay ${formatCantidad(p.stock)} ${p.unidad}.`)
      return
    }
    // Se guarda el producto recién consultado: trae precio y stock actuales.
    setLineas(previa ? lineas.map((l) => (l === previa ? { producto: p, cantidad } : l)) : [...lineas, { producto: p, cantidad }])
  }
  const cambiar = (id: number, cantidad: string) => setLineas((ls) => ls.map((l) => (l.producto.id === id ? { ...l, cantidad } : l)))
  const sumar = (l: Linea, n: number) => {
    const c = Math.round(((Number(l.cantidad) || 0) + n) * 1e6) / 1e6
    if (c > 0) cambiar(l.producto.id, String(c))
  }

  const cobrar = () => {
    if (hecha || cobrando || nuevoCliente || lineas.length === 0) return
    if (sinRuc) return void toast.error('La factura necesita un cliente con RUC.')
    if (listo) setCobrando(true)
  }

  const emitir = async (pagos: Pago[], vuelto: number) => {
    try {
      const datos = { ...venta, tercero_id: cliente?.id ?? null, pagos }
      const c = await (interna ? ventasApi.notaVenta(datos, clave.current) : ventasApi.emitir({ ...datos, envio_modo: factura ? null : envio }, clave.current))
      clave.current = nuevaIdempotencyKey()
      setCobrando(false)
      setHecha({ venta: c, vuelto })
      setLineas([])
      setCliente(null)
      for (const queryKey of [ventasKeys.todo, inventarioKeys.todo, cajaKeys.todo]) queryClient.invalidateQueries({ queryKey })
    } catch (e) {
      // Sin respuesta (o error 5xx) se conserva la clave: reintentar no vende dos veces.
      if (isAxiosError(e) && e.response && e.response.status < 500 && e.response.status !== 409) {
        clave.current = nuevaIdempotencyKey()
        queryClient.invalidateQueries({ queryKey: ventasKeys.opciones })
      }
      toast.error(mensajeError(e))
    }
  }

  const teclas = useRef({ cobrar })
  useEffect(() => {
    teclas.current = { cobrar }
  })
  useEffect(() => {
    const alPulsar = (e: KeyboardEvent) => {
      if (e.key !== 'F2' && e.key !== 'F4') return
      if (e.altKey || e.ctrlKey || e.metaKey) return // Alt+F4 cierra la ventana
      e.preventDefault()
      if (e.key === 'F2') buscador.current?.focus()
      else teclas.current.cobrar()
    }
    window.addEventListener('keydown', alPulsar)
    return () => window.removeEventListener('keydown', alPulsar)
  }, [])

  return (
    <div className="grid items-start gap-4 lg:grid-cols-[1fr_24rem]">
      <Catalogo ref={buscador} almacenId={almacenId} listaId={listaId} onElegir={agregar} />

      <Card className="lg:sticky lg:top-18">
        <CardContent className="grid gap-4">
          <div className="grid grid-cols-2 gap-2">
            <Opciones
              etiqueta="Comprobante"
              valor={serieId}
              alCambiar={setSerieId}
              opciones={[
                ...o.series.map((s): [string, string] => [String(s.id), `${TIPOS_COMPROBANTE[s.tipo_comprobante]} ${s.serie}`]),
                ...(conNota ? [[NOTA_VENTA, 'Nota de venta (interna)'] as [string, string]] : []),
              ]}
            />
            {!factura && !interna && (
              <Opciones
                etiqueta="Envío a SUNAT"
                valor={envio}
                alCambiar={(v) => setEnvio(v as typeof envio)}
                opciones={[
                  ['individual', 'Envío individual'],
                  ['resumen', 'Resumen diario'],
                ]}
              />
            )}
            {o.almacenes.length > 1 && (
              <Opciones
                etiqueta="Almacén"
                valor={String(almacenId)}
                // El stock mostrado es el del almacén elegido: el carrito empieza de nuevo.
                alCambiar={(v) => {
                  setAlmacenId(Number(v))
                  setLineas([])
                }}
                opciones={o.almacenes.map((a) => [String(a.id), a.nombre])}
              />
            )}
            {o.listas_precio.length > 0 && (
              <Opciones
                etiqueta="Precios"
                valor={String(listaId ?? 'normal')}
                alCambiar={(v) => setListaId(v === 'normal' ? null : Number(v))}
                opciones={[['normal', 'Precio normal'], ...o.listas_precio.map((l): [string, string] => [String(l.id), l.nombre])]}
              />
            )}
          </div>
          <div className="flex gap-2">
            <BuscadorCliente id="cliente" cliente={cliente} vacio={factura ? 'Cliente con RUC' : 'Consumidor final'} onElegir={setCliente} />
            {cliente && (
              <Button type="button" variant="ghost" size="icon" aria-label="Quitar cliente" onClick={() => setCliente(null)}>
                <XIcon />
              </Button>
            )}
            {puede('terceros.crear') && (
              <Button type="button" variant="outline" size="icon" aria-label="Nuevo cliente" onClick={() => setNuevoCliente(true)}>
                <UserPlusIcon />
              </Button>
            )}
          </div>

          {lineas.length === 0 ? (
            <p className="text-muted-foreground py-6 text-center text-sm">Busque o escanee un producto.</p>
          ) : (
            <ul className="grid max-h-[40svh] gap-3 overflow-y-auto">
              {lineas.map((l, i) => (
                <li key={l.producto.id} className="grid gap-1 border-b pb-3 text-sm last:border-0">
                  <div className="flex items-start justify-between gap-2">
                    <span className="font-medium">{l.producto.nombre}</span>
                    <span className="tabular-nums">{alDia && totales?.lineas[i] ? formatMoneda(totales.lineas[i]) : '…'}</span>
                  </div>
                  <div className="flex items-center gap-1">
                    <Button variant="outline" size="icon-sm" aria-label={`Quitar uno de ${l.producto.nombre}`} disabled={Number(l.cantidad) <= 1} onClick={() => sumar(l, -1)}>
                      <MinusIcon />
                    </Button>
                    <Input
                      className="h-8 w-20 text-center"
                      inputMode="decimal"
                      autoComplete="off"
                      aria-label={`Cantidad de ${l.producto.nombre}`}
                      aria-invalid={!cantidadValida(l.cantidad) || faltaStock(l)}
                      value={l.cantidad}
                      onFocus={(e) => e.target.select()}
                      onChange={(e) => cambiar(l.producto.id, e.target.value.trim())}
                    />
                    <Button variant="outline" size="icon-sm" aria-label={`Agregar uno de ${l.producto.nombre}`} onClick={() => sumar(l, 1)}>
                      <PlusIcon />
                    </Button>
                    <span className="text-muted-foreground ml-1 flex-1 text-xs">× {formatMoneda(precioDe(l.producto, listaId, l.cantidad))}</span>
                    <Button
                      variant="ghost"
                      size="icon-sm"
                      aria-label={`Quitar ${l.producto.nombre}`}
                      onClick={() => setLineas((ls) => ls.filter((x) => x.producto.id !== l.producto.id))}
                    >
                      <Trash2Icon />
                    </Button>
                  </div>
                  {faltaStock(l) && (
                    <span className="text-destructive text-xs">
                      Solo hay {formatCantidad(l.producto.stock ?? 0)} {l.producto.unidad}.
                    </span>
                  )}
                </li>
              ))}
            </ul>
          )}

          {error ? (
            <Alert variant="destructive">
              <AlertDescription>{mensajeError(error)}</AlertDescription>
            </Alert>
          ) : (
            totales && <ResumenTotales t={totales} />
          )}
          {sinRuc && lineas.length > 0 && <p className="text-destructive text-sm">La factura necesita un cliente con RUC.</p>}
          <Button size="lg" disabled={!listo} onClick={cobrar}>
            Cobrar {listo && formatMoneda(porPagar)} (F4)
          </Button>
        </CardContent>
      </Card>

      {nuevoCliente && <TerceroDialog tercero={null} rol="cliente" onGuardado={setCliente} onCerrar={() => setNuevoCliente(false)} />}
      {cobrando && (
        <CobroDialog
          titulo={`Cobrar ${interna ? 'nota de venta' : factura ? 'factura' : 'boleta'}`}
          descripcion={`${cliente?.razon_social ?? 'Consumidor final'} · ${turno.caja.nombre}`}
          total={porPagar}
          textoConfirmar={interna ? 'Cobrar' : 'Cobrar y emitir'}
          onConfirmar={emitir}
          onCerrar={() => setCobrando(false)}
        />
      )}
      {hecha && (
        <VentaHecha
          {...hecha}
          onCerrar={() => {
            setHecha(null)
            setTimeout(() => buscador.current?.focus())
          }}
        />
      )}
    </div>
  )
}

function Opciones({ etiqueta, valor, opciones, alCambiar }: { etiqueta: string; valor: string; opciones: [string, string][]; alCambiar: (v: string) => void }) {
  return (
    <Select value={valor} onValueChange={alCambiar}>
      <SelectTrigger className="w-full" aria-label={etiqueta}>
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

interface CatalogoProps {
  ref: React.RefObject<HTMLInputElement | null>
  almacenId: number
  listaId: number | null
  onElegir: (p: ProductoVenta) => void
}

function Catalogo({ ref, almacenId, listaId, onElegir }: CatalogoProps) {
  const [texto, setTexto] = useState('')
  const [leyendo, setLeyendo] = useState(false)
  const q = useDebounce(texto.trim(), 300)
  const pedir = (search: string) => ventasApi.productos({ search: search || undefined, almacen_id: almacenId, per_page: 24 })
  const lista = useQuery({
    queryKey: [...ventasKeys.productos, almacenId, 'pos', q],
    queryFn: () => pedir(q),
    placeholderData: keepPreviousData,
    staleTime: 0,
  })

  /** El lector escribe el código y pulsa Enter: se consulta al momento, sin esperar a la lista. */
  const leer = async () => {
    const codigo = texto.trim()
    if (!codigo || leyendo) return
    setLeyendo(true)
    try {
      const { data } = await pedir(codigo)
      const exacto = data.find((p) => p.codigo_barras === codigo || p.sku.toLowerCase() === codigo.toLowerCase()) ?? (data.length === 1 ? data[0] : null)
      if (exacto) {
        onElegir(exacto)
        setTexto('')
      } else if (data.length === 0) {
        toast.error(`No se encontró "${codigo}".`)
        ref.current?.select()
      }
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setLeyendo(false)
    }
  }

  return (
    <div className="grid min-w-0 gap-3">
      <form
        className="relative"
        onSubmit={(e) => {
          e.preventDefault()
          void leer()
        }}
      >
        {leyendo ? (
          <Loader2Icon className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2 animate-spin" />
        ) : (
          <SearchIcon className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
        )}
        <Input
          ref={ref}
          autoFocus
          autoComplete="off"
          maxLength={100}
          className="h-11 pl-9"
          aria-label="Buscar producto"
          placeholder="Escanee o busque por nombre o código (F2)"
          value={texto}
          onChange={(e) => setTexto(e.target.value)}
        />
      </form>
      {lista.error ? (
        <Aviso texto={mensajeError(lista.error)} />
      ) : !lista.data ? (
        <Skeleton className="h-64" />
      ) : lista.data.data.length === 0 ? (
        <p className="text-muted-foreground py-10 text-center text-sm">Sin resultados.</p>
      ) : (
        <div className={`grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-4 ${lista.isPlaceholderData ? 'opacity-60' : ''}`}>
          {lista.data.data.map((p) => {
            const agotado = p.stock !== null && Number(p.stock) <= 0
            return (
              <button
                key={p.id}
                type="button"
                // Mientras carga, precio y stock podrían ser de una búsqueda anterior.
                disabled={agotado || lista.isPlaceholderData}
                onClick={() => onElegir(p)}
                className="hover:bg-muted/50 focus-visible:ring-ring grid content-between gap-2 rounded-lg border p-3 text-left text-sm focus-visible:ring-2 focus-visible:outline-none disabled:opacity-50"
              >
                <span className="line-clamp-2 leading-tight font-medium">{p.nombre}</span>
                <span className="flex items-baseline justify-between gap-1">
                  <span className="font-semibold tabular-nums">{formatMoneda(precioDe(p, listaId, '1'))}</span>
                  <span className="text-muted-foreground text-xs">{p.stock === null ? 'Servicio' : agotado ? 'Agotado' : formatCantidad(p.stock)}</span>
                </span>
              </button>
            )
          })}
        </div>
      )}
    </div>
  )
}

function VentaHecha({ venta, vuelto, onCerrar }: { venta: Comprobante; vuelto: number; onCerrar: () => void }) {
  const { puede } = useSesion()
  const interna = venta.tipo_comprobante === NOTA_VENTA
  const [abriendo, setAbriendo] = useState(false)
  // El ticket existe cuando la API recibe el comprobante, unos segundos después de cobrar.
  const q = useQuery({
    queryKey: ventasKeys.detalle(venta.id),
    queryFn: () => ventasApi.ver(venta.id),
    enabled: puede('ventas.ver') && !interna,
    refetchInterval: ({ state }) => (state.data && (state.data.api_id !== null || state.data.sunat_estado === 'error') ? false : 1500),
  })
  const c = q.data
  const imprimible = c != null && c.api_id !== null

  const imprimir = async () => {
    setAbriendo(true)
    try {
      await abrirPdf(venta.id, 'ticket-80')
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setAbriendo(false)
    }
  }

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>
            {TIPOS_COMPROBANTE[venta.tipo_comprobante]} {venta.numero}
          </DialogTitle>
          <DialogDescription>Venta registrada por {formatMoneda(venta.total)}.</DialogDescription>
        </DialogHeader>
        <div className="bg-muted flex items-baseline justify-between rounded-lg p-4">
          <span>Vuelto</span>
          <span className="text-3xl font-semibold tabular-nums">{formatMoneda(vuelto)}</span>
        </div>
        {c?.sunat_estado === 'error' && (
          <Alert variant="destructive">
            <AlertDescription>
              No se pudo enviar: {c.envio_error} La venta está guardada.{' '}
              <Link to={`/ventas/comprobantes?ver=${c.id}`} className="font-medium underline">
                Revisar
              </Link>
            </AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          {puede('ventas.ver') && interna && (
            <Button variant="outline" asChild>
              <Link to={`/ventas/notas-venta/${venta.id}/imprimir`} target="_blank">
                <PrinterIcon />
                Imprimir ticket
              </Link>
            </Button>
          )}
          {puede('ventas.ver') && !interna && c?.sunat_estado !== 'error' && (
            <Button variant="outline" disabled={!imprimible || abriendo} onClick={imprimir}>
              {!imprimible || abriendo ? <Loader2Icon className="animate-spin" /> : <PrinterIcon />}
              {imprimible ? 'Imprimir ticket' : 'Preparando ticket…'}
            </Button>
          )}
          <Button autoFocus onClick={onCerrar}>
            Nueva venta
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
