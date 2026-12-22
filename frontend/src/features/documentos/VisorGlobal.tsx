import type { ReactNode } from 'react'
import { useQuery } from '@tanstack/react-query'
import { VisorPdf } from '@/components/shared/VisorPdf'
import { TODOS_LOS_FORMATOS, type FormatoTicket as FormatoPdf } from '@/lib/impresion'
import { comprasApi } from '@/features/compras/api'
import { enCursoLiquidacion, ESTADOS_LIQUIDACION, liquidacionesApi, liquidacionesKeys, type LiquidacionDetalle } from '@/features/compras/liquidacionesApi'
import { cobrarApi } from '@/features/cuentas/api'
import { enCursoGuia, ESTADOS_GUIA, guiasApi, guiasKeys, type GuiaDetalle } from '@/features/guias/api'
import { cotizacionesApi, enCurso, ESTADOS_SUNAT, SITUACIONES, TIPOS_COMPROBANTE, ventasApi, ventasKeys, type Comprobante } from '@/features/ventas/api'
import { cerrarDocumento, useDocumentoVisible } from './visor'

/** Se monta una vez en el layout: muestra el documento pedido con mostrarDocumento(). */
export function VisorGlobal() {
  const d = useDocumentoVisible()
  if (!d) return null
  switch (d.tipo) {
    case 'venta':
      return <VisorVenta key={`v${d.id}`} id={d.id} onCerrar={cerrarDocumento} />
    case 'guia':
      return <VisorGuia key={`g${d.id}`} id={d.id} onCerrar={cerrarDocumento} />
    case 'liquidacion':
      return <VisorLiquidacion key={`l${d.id}`} id={d.id} onCerrar={cerrarDocumento} />
    case 'cotizacion':
      return <VisorCotizacion key={`c${d.id}`} id={d.id} onCerrar={cerrarDocumento} />
    case 'nota_venta':
      return <VisorNotaVenta key={`n${d.id}`} id={d.id} onCerrar={cerrarDocumento} />
    case 'retencion':
    case 'percepcion': {
      const archivo = (a: 'pdf' | 'xml' | 'cdr', f?: FormatoPdf) =>
        d.tipo === 'retencion' ? comprasApi.archivoRetencion(d.id, a, f) : cobrarApi.archivoPercepcion(d.id, a, f)
      return (
        <VisorPdf
          key={`${d.tipo}${d.id}`}
          clave={`${d.tipo}-${d.id}`}
          titulo={`${d.tipo === 'retencion' ? 'Retención' : 'Percepción'} ${d.numero}`}
          nombreArchivo={d.numero}
          formatos={TODOS_LOS_FORMATOS}
          estado={d.estado}
          listo
          pdf={(f) => archivo('pdf', f)}
          archivo={(a) => archivo(a)}
          onCerrar={cerrarDocumento}
        />
      )
    }
  }
}

/** Mientras SUNAT no responde, se consulta seguido (unos 2 minutos como mucho). */
const sondeo =
  <T,>(sigue: (x: T) => boolean, recibido: (x: T) => boolean) =>
  ({ state }: { state: { data?: T; dataUpdateCount: number } }) =>
    (state.data && !sigue(state.data)) || state.dataUpdateCount > 40 ? false : state.data && recibido(state.data) ? 3000 : 1500

/** Factura, boleta o nota: 4 tamaños, XML y CDR. */
export function VisorVenta({ id, onCerrar, extra, imprimirAlListo }: { id: number; onCerrar: () => void; extra?: ReactNode; imprimirAlListo?: boolean }) {
  const { data: c } = useQuery({
    queryKey: ventasKeys.detalle(id),
    queryFn: () => ventasApi.ver(id),
    refetchInterval: sondeo<Comprobante>(enCurso, (x) => x.api_id !== null),
  })
  const e = c ? ESTADOS_SUNAT[c.sunat_estado] : null
  return (
    <VisorPdf
      clave={`venta-${id}`}
      titulo={c ? `${TIPOS_COMPROBANTE[c.tipo_comprobante]} ${c.numero}` : 'Comprobante'}
      nombreArchivo={c?.numero ?? String(id)}
      formatos={TODOS_LOS_FORMATOS}
      estado={c && e ? { ...e, enCurso: enCurso(c) } : null}
      listo={c?.api_id != null}
      aviso={
        c?.sunat_estado === 'error' && c.api_id === null ? (
          <Aviso>No se pudo enviar: {c.envio_error} El comprobante está guardado; revíselo en Comprobantes.</Aviso>
        ) : null
      }
      pdf={(f) => ventasApi.archivo(id, 'pdf', f)}
      archivo={(a) => ventasApi.archivo(id, a)}
      extra={extra}
      imprimirAlListo={imprimirAlListo}
      onCerrar={onCerrar}
    />
  )
}

/** Documento interno: su PDF lo genera la API (no tiene XML ni CDR). Sin registrar, se ofrece la impresión del sistema. */
function SinRegistrar({ error, imprimir }: { error: string | null | undefined; imprimir: string }) {
  return (
    <Aviso>
      Aún no está registrada en la API{error ? `: ${error}` : '.'}{' '}
      <a href={imprimir} target="_blank" rel="noreferrer" className="underline">
        Imprimir desde el sistema
      </a>
    </Aviso>
  )
}

function VisorCotizacion({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const { data: c } = useQuery({ queryKey: ventasKeys.cotizacion(id), queryFn: () => cotizacionesApi.ver(id) })
  return (
    <VisorPdf
      clave={`cotizacion-${id}`}
      titulo={c ? `Cotización ${c.numero}` : 'Cotización'}
      nombreArchivo={c ? `COT-${c.numero}` : String(id)}
      formatos={TODOS_LOS_FORMATOS}
      estado={c ? SITUACIONES[c.situacion] : null}
      listo={c?.api_id != null}
      aviso={c && c.api_id === null ? <SinRegistrar error={c.api_error} imprimir={`/ventas/cotizaciones/${id}/imprimir`} /> : null}
      pdf={(f) => cotizacionesApi.pdf(id, f)}
      onCerrar={onCerrar}
    />
  )
}

/** Nota de venta registrada en la API: 4 tamaños, sin XML ni CDR. */
export function VisorNotaVenta({ id, onCerrar, extra, imprimirAlListo }: { id: number; onCerrar: () => void; extra?: ReactNode; imprimirAlListo?: boolean }) {
  const { data: c } = useQuery({ queryKey: ventasKeys.detalle(id), queryFn: () => ventasApi.ver(id) })
  return (
    <VisorPdf
      clave={`nota-venta-${id}`}
      titulo={c ? `Nota de venta NV-${c.nota_venta}` : 'Nota de venta'}
      nombreArchivo={c ? `NV-${c.nota_venta}` : String(id)}
      formatos={TODOS_LOS_FORMATOS}
      estado={c ? (c.estado === 'anulado' ? { titulo: 'Anulada', variante: 'destructive' } : { titulo: 'Interna', variante: 'outline' }) : null}
      listo={c?.nota_venta_api_id != null}
      aviso={c && c.nota_venta_api_id == null ? <SinRegistrar error={c.nota_venta_api_error} imprimir={`/ventas/notas-venta/${id}/imprimir`} /> : null}
      pdf={(f) => ventasApi.pdfNotaVenta(id, f)}
      extra={extra}
      imprimirAlListo={imprimirAlListo}
      onCerrar={onCerrar}
    />
  )
}

/** La colección solo documenta el PDF A4 de guías y liquidaciones. */
const SOLO_A4: FormatoPdf[] = ['a4']

function VisorGuia({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const { data: g } = useQuery({
    queryKey: guiasKeys.detalle(id),
    queryFn: () => guiasApi.ver(id),
    refetchInterval: sondeo<GuiaDetalle>(enCursoGuia, (x) => x.api_id !== null),
  })
  return (
    <VisorPdf
      clave={`guia-${id}`}
      titulo={g ? `Guía ${g.numero}` : 'Guía de remisión'}
      nombreArchivo={g?.numero ?? String(id)}
      formatos={SOLO_A4}
      estado={g ? { ...ESTADOS_GUIA[g.sunat_estado], enCurso: enCursoGuia(g) } : null}
      listo={g?.api_id != null}
      aviso={
        g?.sunat_estado === 'error' && g.api_id === null ? <Aviso>No se pudo enviar: {g.envio_error} La guía está guardada; revísela en Guías.</Aviso> : null
      }
      pdf={() => guiasApi.archivo(id, 'pdf')}
      archivo={(a) => guiasApi.archivo(id, a)}
      onCerrar={onCerrar}
    />
  )
}

function VisorLiquidacion({ id, onCerrar }: { id: number; onCerrar: () => void }) {
  const { data: l } = useQuery({
    queryKey: liquidacionesKeys.detalle(id),
    queryFn: () => liquidacionesApi.ver(id),
    refetchInterval: sondeo<LiquidacionDetalle>(enCursoLiquidacion, (x) => x.api_id !== null),
  })
  return (
    <VisorPdf
      clave={`liquidacion-${id}`}
      titulo={l ? `Liquidación ${l.numero}` : 'Liquidación de compra'}
      nombreArchivo={l?.numero ?? String(id)}
      formatos={SOLO_A4}
      estado={l ? { ...ESTADOS_LIQUIDACION[l.sunat_estado], enCurso: enCursoLiquidacion(l) } : null}
      listo={l?.api_id != null}
      aviso={
        l?.sunat_estado === 'error' && l.api_id === null ? (
          <Aviso>No se pudo enviar: {l.envio_error} La liquidación está guardada; revísela en Liquidaciones.</Aviso>
        ) : null
      }
      pdf={() => liquidacionesApi.archivo(id, 'pdf')}
      archivo={(a) => liquidacionesApi.archivo(id, a)}
      onCerrar={onCerrar}
    />
  )
}

function Aviso({ children }: { children: ReactNode }) {
  return <p className="text-destructive">{children}</p>
}
