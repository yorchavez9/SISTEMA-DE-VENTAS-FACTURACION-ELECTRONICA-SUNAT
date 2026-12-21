import { useRef, useState } from 'react'
import { Link } from 'react-router'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { METODOS } from '@/features/caja/api'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { FormDialog } from '@/components/shared/FormDialog'
import { Button } from '@/components/ui/button'
import { formatMoneda } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'
import { cobrarApi, cuentasKeys, type PercepcionFila } from './api'
import { ComprobantesTributariosPage } from './ComprobantesTributarios'
import { useSesion } from '@/features/auth/sesion-context'

/** Comprobantes de percepción (tipo 40). Se emiten al cobrar una factura al crédito sujeta a percepción, desde Cuentas por cobrar. */
export function PercepcionesPage() {
  const { puede } = useSesion()
  const verCuenta = puede('cuentas.ver')
  const [devolviendo, setDevolviendo] = useState<PercepcionFila | null>(null)

  return (
    <ComprobantesTributariosPage<PercepcionFila>
      titulo="Percepciones"
      descripcion="Comprobantes de percepción emitidos al cobrar facturas al crédito sujetas a percepción. Se generan desde Cuentas por cobrar; las ventas al contado la llevan en la misma factura."
      queryKey={cuentasKeys.percepciones}
      fetcher={cobrarApi.percepciones}
      buscador="Buscar por serie, cliente, RUC o factura…"
      importe="Cobrado"
      monto="Percibido"
      reintentar={puede('cuentas.cobrar') ? cobrarApi.reintentarPercepcion : undefined}
      revertir={puede('facturacion.percepciones') ? cobrarApi.revertirPercepcion : undefined}
      acciones={(p) =>
        p.por_devolver !== null &&
        puede('cuentas.cobrar') && (
          <Button size="sm" variant="outline" onClick={() => setDevolviendo(p)}>
            Devolver {formatMoneda(p.por_devolver)}
          </Button>
        )
      }
      pdf={cobrarApi.pdfPercepcion}
      documento={{
        header: 'Cliente y factura',
        cell: ({ row: { original: p } }) =>
          p.comprobante && (
            <div className="grid leading-tight">
              <span>{p.comprobante.cliente_nombre}</span>
              <span className="text-muted-foreground text-xs">
                RUC {p.comprobante.cliente_num_doc} ·{' '}
                {verCuenta ? (
                  <Link to={`/cuentas/cobrar?ver=${p.comprobante.id}`} className="underline-offset-4 hover:underline">
                    {p.comprobante.numero}
                  </Link>
                ) : (
                  p.comprobante.numero
                )}
              </span>
            </div>
          ),
      }}
    >
      {devolviendo && <DevolverDialog p={devolviendo} onCerrar={() => setDevolviendo(null)} />}
    </ComprobantesTributariosPage>
  )
}

const schema = z.object({ metodo: z.string(), referencia: z.string().trim().max(50) })

/** SUNAT aceptó la reversión: lo percibido vuelve al cliente desde la caja de quien lo devuelve. */
function DevolverDialog({ p, onCerrar }: { p: PercepcionFila; onCerrar: () => void }) {
  const clave = useRef(nuevaIdempotencyKey())
  const form = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema), defaultValues: { metodo: 'efectivo', referencia: '' } })
  return (
    <FormDialog
      form={form}
      queryKey={cuentasKeys.percepciones}
      titulo={`Devolver ${formatMoneda(p.por_devolver ?? 0)}`}
      descripcion={`Lo percibido con ${p.numero}, revertido ante SUNAT. Saldrá de su turno de caja.`}
      onCerrar={onCerrar}
      guardar={(v) => cobrarApi.devolverPercepcion(p.id, { metodo: v.metodo, referencia: v.referencia || null }, clave.current)}
    >
      <CampoSelect control={form.control} name="metodo" label="Medio" opciones={Object.entries(METODOS).map(([value, label]) => ({ value, label }))} />
      <CampoTexto control={form.control} name="referencia" label="N.º de operación (opcional)" maxLength={50} />
    </FormDialog>
  )
}
