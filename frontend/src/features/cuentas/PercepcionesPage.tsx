import { Link } from 'react-router'
import { cobrarApi, cuentasKeys, type PercepcionFila } from './api'
import { ComprobantesTributariosPage } from './ComprobantesTributarios'
import { useSesion } from '@/features/auth/sesion-context'

/** Comprobantes de percepción (tipo 40). Se emiten al cobrar una factura al crédito sujeta a percepción, desde Cuentas por cobrar. */
export function PercepcionesPage() {
  const { puede } = useSesion()
  const verCuenta = puede('cuentas.ver')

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
    />
  )
}
