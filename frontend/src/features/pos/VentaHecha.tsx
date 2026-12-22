import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { CheckIcon, FileDownIcon, Loader2Icon, PrinterIcon } from 'lucide-react'
import { useSesion } from '@/features/auth/sesion-context'
import { VisorNotaVenta, VisorVenta } from '@/features/documentos/VisorGlobal'
import { abrirPdf, enCurso, ESTADOS_SUNAT, NOTA_VENTA, TIPOS_COMPROBANTE, ventasApi, ventasKeys, type Comprobante } from '@/features/ventas/api'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog'
import { Kbd } from '@/components/ui/kbd'
import { mensajeError } from '@/lib/errors'
import { formatMoneda } from '@/lib/format'
import { FORMATOS_TICKET, guardarPreferencia, imprimirPdf, leerPreferencia, type FormatoTicket } from '@/lib/impresion'
import { Checkbox } from '@/components/ui/checkbox'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'

type Props = { venta: Comprobante; vuelto: number; onCerrar: () => void }

/**
 * Resultado del cobro. Un comprobante electrónico se muestra al instante en el visor (hoja, estado, tamaño y descargas)
 * con el vuelto al lado (también la nota de venta registrada en la API); si no, o quien no puede ver ventas, ve el resumen.
 * Enter empieza la siguiente venta.
 */
export function VentaHecha(p: Props) {
  const { puede } = useSesion()
  const conVisor = p.venta.tipo_comprobante !== NOTA_VENTA || p.venta.nota_venta_api_id != null
  return conVisor && puede('ventas.ver') ? <VentaEnVisor {...p} /> : <Resumen {...p} />
}

function VentaEnVisor({ venta, vuelto, onCerrar }: Props) {
  const [pref, setPref] = useState(leerPreferencia)
  const alTerminar = (v: boolean) => {
    // Se relee: el visor guarda el tamaño elegido en la misma preferencia.
    const nueva = { ...leerPreferencia(), alTerminar: v }
    setPref(nueva)
    guardarPreferencia(nueva)
  }
  const Visor = venta.tipo_comprobante === NOTA_VENTA ? VisorNotaVenta : VisorVenta
  return (
    <Visor
      id={venta.id}
      onCerrar={onCerrar}
      imprimirAlListo={pref.alTerminar}
      extra={
        <div className="bg-background/95 grid gap-3 rounded-2xl p-4 shadow-xl">
          <div className="flex items-center gap-3">
            <span className="bg-primary-solid grid size-9 shrink-0 place-items-center rounded-full text-white">
              <CheckIcon className="size-5" strokeWidth={2.5} />
            </span>
            <div className="grid leading-tight">
              <span className="text-muted-foreground text-xs">Vuelto · venta por {formatMoneda(venta.total, venta.moneda)}</span>
              <span className="text-2xl font-bold tabular-nums">{formatMoneda(vuelto)}</span>
            </div>
          </div>
          <label className="text-muted-foreground flex items-center gap-2 text-sm">
            <Checkbox checked={pref.alTerminar} onCheckedChange={(v) => alTerminar(v === true)} />
            Imprimir al terminar
          </label>
          <Button size="lg" className="h-11" data-autofocus onClick={onCerrar}>
            Nueva venta
            <Kbd>Enter</Kbd>
          </Button>
        </div>
      }
    />
  )
}

function Resumen({ venta, vuelto, onCerrar }: Props) {
  const { puede } = useSesion()
  const interna = venta.tipo_comprobante === NOTA_VENTA
  const [abriendo, setAbriendo] = useState<string | null>(null)
  // El PDF existe cuando la API recibe el comprobante, unos segundos después de cobrar.
  const q = useQuery({
    queryKey: ventasKeys.detalle(venta.id),
    queryFn: () => ventasApi.ver(venta.id),
    enabled: puede('ventas.ver') && !interna,
    // Hasta que SUNAT responda (el servidor consulta como mucho cada 5 s), por unos 2 minutos.
    refetchInterval: ({ state }) => ((state.data && !enCurso(state.data)) || state.dataUpdateCount > 40 ? false : state.data?.api_id ? 3000 : 1500),
  })
  const c = q.data
  const listo = c != null && c.api_id !== null
  const estado = c ? ESTADOS_SUNAT[c.sunat_estado] : null

  const abrir = async (formato: string) => {
    setAbriendo(formato)
    try {
      await abrirPdf(venta.id, formato)
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setAbriendo(null)
    }
  }

  // Papel e impresión automática: preferencias de este equipo.
  const [pref, setPref] = useState(leerPreferencia)
  const cambiarPref = (p: Partial<typeof pref>) => {
    const nueva = { ...pref, ...p }
    setPref(nueva)
    guardarPreferencia(nueva)
  }
  const imprimir = async () => {
    setAbriendo('imprimir')
    try {
      await imprimirPdf(await ventasApi.archivo(venta.id, 'pdf', pref.formato))
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setAbriendo(null)
    }
  }
  const impreso = useRef(false)
  useEffect(() => {
    if (listo && pref.alTerminar && !impreso.current) {
      impreso.current = true
      void imprimir()
    }
    // Solo cuando el PDF queda disponible.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [listo])

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="gap-6 sm:max-w-sm" showCloseButton={false}>
        <div className="grid justify-items-center gap-3 pt-2 text-center">
          <span className="bg-primary-solid animate-in zoom-in-50 grid size-14 place-items-center rounded-full text-white duration-300">
            <CheckIcon className="size-7" strokeWidth={2.5} />
          </span>
          <div className="grid gap-1">
            <DialogTitle className="text-lg">
              {TIPOS_COMPROBANTE[venta.tipo_comprobante]} {venta.numero}
            </DialogTitle>
            <DialogDescription>Venta por {formatMoneda(venta.total, venta.moneda)}</DialogDescription>
          </div>
          {estado && !interna && (
            <Badge variant={estado.variante} className="gap-1.5">
              {c && enCurso(c) && <Loader2Icon className="size-3 animate-spin" />}
              {estado.titulo}
            </Badge>
          )}
        </div>

        <div className="bg-muted grid justify-items-center gap-1 rounded-2xl p-5">
          <span className="text-muted-foreground text-sm">Vuelto</span>
          <span className="text-4xl font-semibold tracking-tight tabular-nums">{formatMoneda(vuelto)}</span>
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

        <div className="grid gap-2">
          {puede('ventas.ver') && interna && (
            <Button variant="outline" asChild>
              <Link to={`/ventas/notas-venta/${venta.id}/imprimir`} target="_blank">
                <PrinterIcon />
                Imprimir ticket
              </Link>
            </Button>
          )}
          {puede('ventas.ver') && !interna && c?.sunat_estado !== 'error' && (
            <>
              <div className="grid grid-cols-2 gap-2">
                <Button variant="outline" disabled={!listo || abriendo !== null} onClick={imprimir}>
                  {!listo || abriendo === 'imprimir' ? <Loader2Icon className="animate-spin" /> : <PrinterIcon />}
                  Imprimir
                </Button>
                <Button variant="outline" disabled={!listo || abriendo !== null} onClick={() => abrir('a4')}>
                  {!listo || abriendo === 'a4' ? <Loader2Icon className="animate-spin" /> : <FileDownIcon />}
                  PDF A4
                </Button>
              </div>
              <div className="flex items-center justify-between gap-2 text-sm">
                <Select value={pref.formato} onValueChange={(v) => cambiarPref({ formato: v as FormatoTicket })}>
                  <SelectTrigger size="sm" className="w-36" aria-label="Papel de este equipo">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {Object.entries(FORMATOS_TICKET).map(([v, t]) => (
                      <SelectItem key={v} value={v}>
                        {t}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <label className="text-muted-foreground flex items-center gap-2">
                  <Checkbox checked={pref.alTerminar} onCheckedChange={(v) => cambiarPref({ alTerminar: v === true })} />
                  Imprimir al terminar
                </label>
              </div>
            </>
          )}
          <Button size="lg" className="h-12" autoFocus onClick={onCerrar}>
            Nueva venta
            <Kbd>Enter</Kbd>
          </Button>
        </div>
      </DialogContent>
    </Dialog>
  )
}
