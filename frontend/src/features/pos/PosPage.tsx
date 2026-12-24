import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { KeyboardIcon, ShoppingBagIcon, StoreIcon } from 'lucide-react'
import { toast } from 'sonner'
import { AbrirTurno } from '@/features/caja/AbrirTurno'
import { cajaApi, cajaKeys, type Pago } from '@/features/caja/api'
import { CobroDialog } from '@/features/caja/CobroDialog'
import { useSesion } from '@/features/auth/sesion-context'
import { inventarioKeys } from '@/features/inventario/api'
import { TerceroDialog } from '@/features/terceros/TerceroDialog'
import { ventasApi, ventasKeys, type Comprobante, type OpcionesVenta } from '@/features/ventas/api'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Kbd } from '@/components/ui/kbd'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatMoneda } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'
import { Carrito } from './Carrito'
import { Catalogo } from './Catalogo'
import { useVentaPos } from './use-venta-pos'
import { VentaHecha } from './VentaHecha'

type Turno = NonNullable<OpcionesVenta['turno']>

const ATAJOS: [string, string][] = [
  ['F2', 'Buscar o escanear'],
  ['F4', 'Cobrar'],
  ['F6', 'Elegir cliente'],
  ['F8', 'Vaciar carrito'],
  ['Esc', 'Limpiar búsqueda'],
]

export function PosPage() {
  const { puede } = useSesion()
  const conNota = puede('cotizaciones.crear')
  const opciones = useQuery({ queryKey: ventasKeys.opciones, queryFn: ventasApi.opciones, staleTime: 0 })
  const o = opciones.data
  const series = (o?.puede_emitir ? o.series : []).filter((s) => s.sucursal_id === o?.turno?.caja.sucursal_id)
  const almacenes = o?.almacenes.filter((a) => a.sucursal_id === o.turno?.caja.sucursal_id) ?? []

  if (opciones.error) return <Aviso texto={mensajeError(opciones.error)} />
  if (!o) return <Cargando />
  if (!o.puede_emitir && !conNota) return <Aviso texto="Conecte la API de facturación en Configuración › Conexión antes de vender." />
  if (!o.turno) return <SinTurno />
  if ((series.length === 0 && !conNota) || almacenes.length === 0)
    return <Aviso texto="La sucursal de su caja necesita un almacén activo y una serie de boleta o factura sincronizada con la API." />
  return <Venta key={o.turno.id} o={{ ...o, series, almacenes }} turno={o.turno} conNota={conNota} />
}

function Aviso({ texto }: { texto: string }) {
  return (
    <Alert>
      <AlertDescription>{texto}</AlertDescription>
    </Alert>
  )
}

function Cargando() {
  return (
    <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_24rem]">
      <div className="grid content-start gap-4">
        <Skeleton className="h-12 rounded-xl" />
        <div className="grid grid-cols-[repeat(auto-fill,minmax(min(9.25rem,calc(50%-0.375rem)),1fr))] gap-3">
          {Array.from({ length: 8 }, (_, i) => (
            <Skeleton key={i} className="aspect-[4/5] rounded-2xl" />
          ))}
        </div>
      </div>
      <Skeleton className="hidden h-[70svh] rounded-2xl lg:block" />
    </div>
  )
}

function SinTurno() {
  const { puede } = useSesion()
  const actual = useQuery({ queryKey: cajaKeys.actual, queryFn: cajaApi.actual, enabled: puede('caja.ver'), staleTime: 0 })
  if (!puede('caja.ver')) return <Aviso texto="Para usar el punto de venta debe abrir un turno de caja, y su rol no tiene ese permiso. Pídalo al administrador." />
  if (actual.error) return <Aviso texto={mensajeError(actual.error)} />
  return actual.data ? <AbrirTurno cajas={actual.data.cajas} /> : <Skeleton className="h-64" />
}

function Venta({ o, turno, conNota }: { o: OpcionesVenta; turno: Turno; conNota: boolean }) {
  const queryClient = useQueryClient()
  const v = useVentaPos(o)
  const buscador = useRef<HTMLInputElement>(null)
  // Misma clave mientras no haya respuesta: reintentar el cobro no vende dos veces.
  const clave = useRef(nuevaIdempotencyKey())
  const [nuevoCliente, setNuevoCliente] = useState(false)
  const [cobrando, setCobrando] = useState(false)
  const [vaciando, setVaciando] = useState(false)
  const [carritoAbierto, setCarritoAbierto] = useState(false)
  const [hecha, setHecha] = useState<{ venta: Comprobante; vuelto: number } | null>(null)
  const enCarrito = useMemo(() => new Map(v.lineas.map((l) => [l.producto.id, l.cantidad])), [v.lineas])
  const unidades = v.lineas.reduce((s, l) => s + (Number(l.cantidad) || 0), 0)
  const documento = v.interna ? 'nota de venta' : v.factura ? 'factura' : 'boleta'

  const cobrar = () => {
    if (hecha || cobrando || nuevoCliente || v.lineas.length === 0) return
    if (v.sinRuc) return void toast.error('La factura necesita un cliente con RUC.')
    if (v.listo) {
      setCarritoAbierto(false)
      setCobrando(true)
    }
  }

  const emitir = async (pagos: Pago[], vuelto: number) => {
    try {
      const datos = { ...v.entrada, pagos }
      const c = await (v.interna ? ventasApi.notaVenta(datos, clave.current) : ventasApi.emitir({ ...datos, envio_modo: v.envioModo }, clave.current))
      clave.current = nuevaIdempotencyKey()
      setCobrando(false)
      setHecha({ venta: c, vuelto })
      v.reiniciar()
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

  const teclas = useRef({ cobrar, vaciar: () => v.lineas.length > 0 && setVaciando(true), bloqueado: false })
  useEffect(() => {
    teclas.current = { cobrar, vaciar: () => v.lineas.length > 0 && setVaciando(true), bloqueado: cobrando || hecha !== null || nuevoCliente || vaciando }
  })
  useEffect(() => {
    const alPulsar = (e: KeyboardEvent) => {
      if (!['F2', 'F4', 'F6', 'F8'].includes(e.key) || e.altKey || e.ctrlKey || e.metaKey) return // Alt+F4 cierra la ventana
      e.preventDefault()
      if (teclas.current.bloqueado) return
      if (e.key === 'F2') buscador.current?.focus()
      else if (e.key === 'F4') teclas.current.cobrar()
      else if (e.key === 'F6') document.getElementById('cliente')?.click()
      else teclas.current.vaciar()
    }
    window.addEventListener('keydown', alPulsar)
    return () => window.removeEventListener('keydown', alPulsar)
  }, [])

  // El carrito ocupa el alto visible: el total y el botón de cobro nunca quedan bajo el borde.
  const aside = useRef<HTMLElement>(null)
  useLayoutEffect(() => {
    const el = aside.current
    if (!el) return
    const ajustar = () => {
      const top = Math.max(el.getBoundingClientRect().top, 72)
      el.style.height = `${Math.max(window.innerHeight - top - 16, 360)}px`
    }
    ajustar()
    window.addEventListener('scroll', ajustar, { passive: true })
    window.addEventListener('resize', ajustar)
    return () => {
      window.removeEventListener('scroll', ajustar)
      window.removeEventListener('resize', ajustar)
    }
  }, [])

  const carrito = <Carrito v={v} conNota={conNota} onCobrar={cobrar} onNuevoCliente={() => setNuevoCliente(true)} onVaciar={() => setVaciando(true)} className="h-full" />

  return (
    <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_23rem] xl:grid-cols-[minmax(0,1fr)_26rem]">
      <div className="grid min-w-0 gap-4">
        <header className="flex items-center justify-between gap-3">
          <div className="flex min-w-0 items-center gap-3">
            <h1 className="text-2xl font-semibold tracking-tight">Punto de venta</h1>
            <span className="bg-muted text-muted-foreground hidden h-7 items-center gap-1.5 rounded-full px-3 text-xs font-medium sm:inline-flex">
              <StoreIcon className="size-3.5" />
              <span className="truncate">{turno.caja.nombre}</span>
            </span>
          </div>
          <Popover>
            <PopoverTrigger asChild>
              <Button variant="ghost" size="icon" className="hidden md:inline-flex" aria-label="Atajos de teclado">
                <KeyboardIcon />
              </Button>
            </PopoverTrigger>
            <PopoverContent align="end" className="grid w-56 gap-2">
              <p className="text-sm font-medium">Atajos</p>
              {ATAJOS.map(([tecla, accion]) => (
                <div key={tecla} className="flex items-center justify-between text-sm">
                  <span className="text-muted-foreground">{accion}</span>
                  <Kbd>{tecla}</Kbd>
                </div>
              ))}
            </PopoverContent>
          </Popover>
        </header>
        <Catalogo buscador={buscador} almacenId={v.almacenId} listaId={v.listaId} tc={v.tc} enCarrito={enCarrito} onElegir={v.agregar} />
      </div>

      {/* Escritorio: el carrito acompaña al catálogo, a la altura de la pantalla. */}
      <aside ref={aside} aria-label="Carrito" className="bg-card sticky top-[4.5rem] hidden rounded-2xl p-4 lg:block">
        {carrito}
      </aside>

      {/* Tableta y móvil: total siempre a la vista; el carrito se abre desde abajo. */}
      <div className="sticky bottom-3 z-10 lg:hidden">
        <Button
          size="lg"
          className="h-14 w-full justify-between rounded-2xl px-5 text-base"
          onClick={() => setCarritoAbierto(true)}
          aria-label={`Ver carrito: ${formatCantidad(unidades)} productos, ${formatMoneda(v.porPagar, v.moneda)}`}
        >
          <span className="flex items-center gap-2.5">
            <span className="relative">
              <ShoppingBagIcon className="size-5" />
              {v.lineas.length > 0 && (
                <span key={unidades} className="animate-in zoom-in-50 absolute -top-2 -right-2.5 grid h-4.5 min-w-4.5 place-items-center rounded-full bg-white px-1 text-[0.65rem] font-bold text-black tabular-nums">
                  {formatCantidad(unidades)}
                </span>
              )}
            </span>
            Ver carrito
          </span>
          <span className="tabular-nums">{formatMoneda(v.totales ? v.porPagar : 0, v.moneda)}</span>
        </Button>
      </div>
      <Sheet open={carritoAbierto} onOpenChange={setCarritoAbierto}>
        <SheetContent side="bottom" className="h-[92svh] gap-0 rounded-t-3xl p-4 pt-3 lg:hidden" onOpenAutoFocus={(e) => e.preventDefault()}>
          <div className="bg-muted-foreground/30 mx-auto mb-3 h-1.5 w-10 rounded-full" aria-hidden />
          <SheetHeader className="sr-only">
            <SheetTitle>Carrito</SheetTitle>
            <SheetDescription>Productos, cliente y cobro de la venta</SheetDescription>
          </SheetHeader>
          <div className="min-h-0 flex-1">{carrito}</div>
        </SheetContent>
      </Sheet>

      <ConfirmDialog
        abierto={vaciando}
        onAbiertoChange={setVaciando}
        titulo="¿Vaciar el carrito?"
        descripcion="Se quitan todos los productos y el cliente."
        textoConfirmar="Vaciar"
        destructivo
        onConfirmar={() => {
          v.vaciar()
          buscador.current?.focus()
        }}
      />
      {nuevoCliente && <TerceroDialog tercero={null} rol="cliente" onGuardado={v.setCliente} onCerrar={() => setNuevoCliente(false)} />}
      {cobrando && (
        <CobroDialog
          titulo={`Cobrar ${documento}`}
          descripcion={`${v.cliente?.razon_social ?? 'Consumidor final'} · ${turno.caja.nombre}${v.tc ? ` · ${formatMoneda(v.porPagar, 'USD')} al TC ${v.tc}` : ''}`}
          total={v.aCobrar}
          textoConfirmar={v.interna ? 'Cobrar' : 'Cobrar y emitir'}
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
