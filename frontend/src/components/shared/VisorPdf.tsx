import { useEffect, useRef, useState, type ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Dialog as DialogPrimitive } from 'radix-ui'
import { toast } from 'sonner'
import { FileCode2Icon, FileDownIcon, FileTextIcon, Loader2Icon, PrinterIcon, ShieldCheckIcon, XIcon } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'
import { guardarArchivo } from '@/features/ventas/api'
import { mensajeError } from '@/lib/errors'
import { FORMATOS_TICKET, guardarPreferencia, imprimirPdf, leerPreferencia, type FormatoTicket } from '@/lib/impresion'
import { cn } from '@/lib/utils'

type FormatoPdf = FormatoTicket

/** Nombre corto de cada tamaño para el selector flotante. */
const CORTO: Record<FormatoPdf, string> = { 'ticket-80': '80 mm', 'ticket-58': '58 mm', a5: 'A5', a4: 'A4' }
/** Ancho de la hoja (en mm) mientras el PDF se genera, para que el marcador tenga su forma. */
const ANCHO_MM: Record<FormatoPdf, number> = { 'ticket-80': 80, 'ticket-58': 58, a5: 148, a4: 210 }

export interface VisorPdfProps {
  /** Clave del documento: el PDF de cada tamaño se pide una vez. */
  clave: string
  titulo: string
  /** Nombre de los archivos descargados, sin extensión. */
  nombreArchivo: string
  /** Tamaños que la API genera para este tipo de documento. */
  formatos: FormatoPdf[]
  estado?: { titulo: string; variante: 'default' | 'secondary' | 'outline' | 'destructive'; enCurso?: boolean } | null
  /** El PDF existe cuando la API ya recibió el documento. */
  listo: boolean
  /** En lugar de la hoja: el documento no se pudo enviar. */
  aviso?: ReactNode
  pdf: (formato: FormatoPdf) => Promise<Blob>
  /** XML y CDR; sin esta función no se ofrecen. */
  archivo?: (a: 'xml' | 'cdr') => Promise<Blob>
  /** Panel flotante propio de quien abre el visor (el vuelto en el POS). El botón con data-autofocus recibe el foco. */
  extra?: ReactNode
  /** Imprimir en cuanto el PDF esté listo (preferencia del POS). */
  imprimirAlListo?: boolean
  onCerrar: () => void
}

/**
 * Muestra la representación impresa tal cual, sin marco: solo la hoja flotando, con el estado, el tamaño, la impresión
 * y las descargas como botones flotantes. El tamaño elegido queda como preferencia de este equipo.
 */
export function VisorPdf({ clave, titulo, nombreArchivo, formatos, estado, listo, aviso, pdf, archivo, extra, imprimirAlListo, onCerrar }: VisorPdfProps) {
  const [formato, setFormato] = useState<FormatoPdf>(() => {
    const preferido = leerPreferencia().formato
    return formatos.includes(preferido) ? preferido : formatos[0]
  })
  const elegir = (f: FormatoPdf) => {
    setFormato(f)
    guardarPreferencia({ ...leerPreferencia(), formato: f })
  }

  // La API puede tardar unos segundos en tener el PDF después de recibir el documento: se reintenta.
  const q = useQuery({
    queryKey: ['visor-pdf', clave, formato],
    queryFn: () => pdf(formato),
    enabled: listo && !aviso,
    staleTime: Infinity,
    gcTime: 5 * 60_000,
    retry: 4,
    retryDelay: (n) => 1500 * (n + 1),
  })
  const blob = q.data

  const [ocupado, setOcupado] = useState<string | null>(null)
  const hacer = async (que: string, accion: () => Promise<void>) => {
    setOcupado(que)
    try {
      await accion()
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setOcupado(null)
    }
  }
  const imprimir = () => blob && hacer('imprimir', () => imprimirPdf(blob))
  const descargar = (a: 'pdf' | 'xml' | 'cdr') =>
    hacer(a, async () => {
      if (a === 'pdf') return guardarArchivo(blob ?? (await pdf(formato)), `${nombreArchivo}.pdf`)
      if (archivo) guardarArchivo(await archivo(a), a === 'cdr' ? `R-${nombreArchivo}.zip` : `${nombreArchivo}.xml`)
    })

  const impreso = useRef(false)
  useEffect(() => {
    if (blob && imprimirAlListo && !impreso.current) {
      impreso.current = true
      void imprimirPdf(blob)
    }
  }, [blob, imprimirAlListo])

  const sinPdf = !blob

  return (
    <DialogPrimitive.Root open onOpenChange={(v) => !v && onCerrar()}>
      <DialogPrimitive.Portal>
        <DialogPrimitive.Overlay className="data-[state=open]:animate-in data-[state=open]:fade-in-0 fixed inset-0 z-50 bg-black/80 backdrop-blur-sm" />
        <DialogPrimitive.Content
          className="fixed inset-0 z-50 overflow-y-auto outline-none"
          aria-describedby={undefined}
          onOpenAutoFocus={(e) => {
            const destino = (e.currentTarget as HTMLElement | null)?.querySelector<HTMLElement>('[data-autofocus]')
            if (destino) {
              e.preventDefault()
              destino.focus()
            }
          }}
          onClick={(e) => e.target === e.currentTarget && onCerrar()}
        >
          <DialogPrimitive.Title className="sr-only">{titulo}</DialogPrimitive.Title>

          {/* Arriba: qué documento es, su estado y cerrar. */}
          <div className="pointer-events-none fixed inset-x-0 top-0 z-10 flex items-start justify-between gap-3 p-3 sm:p-4">
            <div className="bg-background/95 pointer-events-auto flex min-w-0 items-center gap-2 rounded-full py-1.5 pr-2 pl-4 shadow-lg">
              <span className="truncate text-sm font-bold">{titulo}</span>
              {estado && (
                <Badge variant={estado.variante} className="shrink-0 gap-1.5">
                  {estado.enCurso ? <Loader2Icon className="size-3 animate-spin" /> : estado.variante === 'default' && <ShieldCheckIcon className="size-3" />}
                  {estado.titulo}
                </Badge>
              )}
            </div>
            <DialogPrimitive.Close asChild>
              <Button size="icon" variant="secondary" className="pointer-events-auto size-10 shrink-0 rounded-full shadow-lg" aria-label="Cerrar">
                <XIcon />
              </Button>
            </DialogPrimitive.Close>
          </div>

          {/* La hoja. */}
          <div className="pointer-events-none grid min-h-full justify-items-center px-3 pt-20 pb-32 sm:px-6">
            {aviso ? (
              <div className="bg-background pointer-events-auto max-w-sm self-center rounded-2xl p-6 text-sm shadow-2xl">{aviso}</div>
            ) : sinPdf ? (
              <HojaEnEspera formato={formato} error={q.isError ? mensajeError(q.error) : null} reintentar={() => void q.refetch()} />
            ) : (
              <HojasPdf key={formato} pdf={blob} />
            )}
          </div>

          {extra && <div className="fixed top-20 right-3 z-10 w-64 max-sm:hidden sm:right-4">{extra}</div>}

          {/* Abajo: tamaño, impresión y descargas. */}
          <div className="pointer-events-none fixed inset-x-0 bottom-0 z-10 grid justify-items-center gap-2 p-3 sm:p-4">
            {extra && <div className="pointer-events-auto w-full max-w-sm sm:hidden">{extra}</div>}
            <div className="bg-background/95 pointer-events-auto flex max-w-full items-center gap-1 overflow-x-auto rounded-full p-1.5 shadow-xl [scrollbar-width:none]">
              {formatos.length > 1 && (
                <>
                  <div role="radiogroup" aria-label="Tamaño de la hoja" className="bg-muted flex shrink-0 rounded-full p-0.5">
                    {formatos.map((f) => (
                      <button
                        key={f}
                        type="button"
                        role="radio"
                        aria-checked={formato === f}
                        title={FORMATOS_TICKET[f]}
                        onClick={() => elegir(f)}
                        className={cn(
                          'focus-visible:ring-ring/50 h-8 rounded-full px-3 text-xs whitespace-nowrap transition-colors outline-none focus-visible:ring-[3px]',
                          formato === f ? 'bg-primary text-primary-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
                        )}
                      >
                        {CORTO[f]}
                      </button>
                    ))}
                  </div>
                  <span className="bg-border mx-1 h-6 w-px shrink-0" />
                </>
              )}
              <Accion etiqueta="Imprimir" icono={<PrinterIcon />} cargando={ocupado === 'imprimir'} deshabilitado={sinPdf || !!ocupado} onClick={imprimir} />
              <Accion
                etiqueta="Descargar PDF"
                icono={<FileDownIcon />}
                cargando={ocupado === 'pdf'}
                deshabilitado={sinPdf || !!ocupado}
                onClick={() => descargar('pdf')}
              />
              {archivo && (
                <>
                  <Accion
                    etiqueta="Descargar XML"
                    icono={<FileCode2Icon />}
                    cargando={ocupado === 'xml'}
                    deshabilitado={!listo || !!ocupado}
                    onClick={() => descargar('xml')}
                  />
                  <Accion
                    etiqueta="Descargar CDR"
                    icono={<FileTextIcon />}
                    cargando={ocupado === 'cdr'}
                    deshabilitado={!listo || !!ocupado}
                    onClick={() => descargar('cdr')}
                  />
                </>
              )}
            </div>
          </div>
        </DialogPrimitive.Content>
      </DialogPrimitive.Portal>
    </DialogPrimitive.Root>
  )
}

function Accion({
  etiqueta,
  icono,
  cargando,
  deshabilitado,
  onClick,
}: {
  etiqueta: string
  icono: ReactNode
  cargando: boolean
  deshabilitado: boolean
  onClick: () => void
}) {
  const corto = etiqueta.replace('Descargar ', '')
  return (
    <Tooltip>
      <TooltipTrigger asChild>
        <Button variant="ghost" size="sm" className="h-8 shrink-0 rounded-full" disabled={deshabilitado} onClick={onClick} aria-label={etiqueta}>
          {cargando ? <Loader2Icon className="animate-spin" /> : icono}
          <span className="max-sm:hidden">{corto}</span>
        </Button>
      </TooltipTrigger>
      <TooltipContent>{etiqueta}</TooltipContent>
    </Tooltip>
  )
}

/** Marcador con la forma de la hoja mientras la API genera el PDF. */
function HojaEnEspera({ formato, error, reintentar }: { formato: FormatoPdf; error: string | null; reintentar: () => void }) {
  const ancho = Math.min(ANCHO_MM[formato] * (ANCHO_MM[formato] < 100 ? 4.5 : 3.6), 760)
  return (
    <div
      className="pointer-events-auto grid max-w-full place-items-center rounded-sm bg-white text-neutral-500 shadow-2xl"
      style={{ width: ancho, aspectRatio: ANCHO_MM[formato] < 100 ? '1 / 2' : '1 / 1.414' }}
    >
      {error ? (
        <div className="grid justify-items-center gap-3 p-6 text-center text-sm">
          <p>{error}</p>
          <Button size="sm" variant="outline" onClick={reintentar} className="text-neutral-900">
            Reintentar
          </Button>
        </div>
      ) : (
        <div className="grid justify-items-center gap-3 text-sm">
          <Loader2Icon className="size-6 animate-spin" />
          Generando el PDF…
        </div>
      )}
    </div>
  )
}

/** Dibuja cada página del PDF en un canvas, ajustada al ancho disponible y nítida en pantallas de alta densidad. */
function HojasPdf({ pdf }: { pdf: Blob }) {
  const caja = useRef<HTMLDivElement>(null)
  const [error, setError] = useState<string | null>(null)
  const [dibujado, setDibujado] = useState(false)

  useEffect(() => {
    const destino = caja.current
    if (!destino) return
    let cancelado = false
    let liberar: (() => void) | undefined

    const dibujar = async () => {
      const pdfjs = await import('pdfjs-dist')
      if (!pdfjs.GlobalWorkerOptions.workerSrc) {
        pdfjs.GlobalWorkerOptions.workerSrc = (await import('pdfjs-dist/build/pdf.worker.min.mjs?url')).default
      }
      const tarea = pdfjs.getDocument({ data: new Uint8Array(await pdf.arrayBuffer()) })
      liberar = () => void tarea.destroy()
      const doc = await tarea.promise
      const disponible = Math.max(destino.parentElement?.parentElement?.clientWidth ?? window.innerWidth, 200) - 8
      const hojas: HTMLCanvasElement[] = []
      for (let n = 1; n <= doc.numPages; n++) {
        const pagina = await doc.getPage(n)
        const base = pagina.getViewport({ scale: 1 })
        // Los tickets se agrandan para leerse cómodos; A5 y A4 se acercan a su tamaño real.
        const escala = Math.min(disponible / base.width, base.width < 300 ? 1.7 : base.width < 450 ? 1.4 : 1.3)
        const densidad = window.devicePixelRatio || 1
        const vista = pagina.getViewport({ scale: escala * densidad })
        const canvas = document.createElement('canvas')
        canvas.width = Math.floor(vista.width)
        canvas.height = Math.floor(vista.height)
        canvas.style.width = `${Math.floor(vista.width / densidad)}px`
        canvas.className = 'pointer-events-auto block max-w-full rounded-sm bg-white shadow-2xl'
        await pagina.render({ canvas, viewport: vista }).promise
        if (cancelado) return
        hojas.push(canvas)
      }
      destino.replaceChildren(...hojas)
      setDibujado(true)
    }

    dibujar().catch((e) => !cancelado && setError(mensajeError(e)))
    return () => {
      cancelado = true
      liberar?.()
    }
  }, [pdf])

  if (error) return <div className="pointer-events-auto rounded-2xl bg-white p-6 text-sm text-neutral-700 shadow-2xl">No se pudo mostrar el PDF: {error}</div>
  return (
    <div className="grid justify-items-center gap-4">
      {/* Los canvas van en un contenedor propio: React no maneja sus hijos. */}
      <div ref={caja} className="animate-in fade-in-0 zoom-in-95 grid justify-items-center gap-4 duration-300" />
      {!dibujado && (
        <div className="grid place-items-center rounded-sm bg-white p-10 text-sm text-neutral-500 shadow-2xl">
          <Loader2Icon className="size-6 animate-spin" />
        </div>
      )}
    </div>
  )
}
