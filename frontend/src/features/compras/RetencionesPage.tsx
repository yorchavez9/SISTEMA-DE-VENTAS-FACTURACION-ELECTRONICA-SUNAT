import { useState } from 'react'
import { comprasApi, comprasKeys, type RetencionFila } from './api'
import { CompraDialog } from './CompraDialog'
import { useSesion } from '@/features/auth/sesion-context'
import { ComprobantesTributariosPage } from '@/features/cuentas/ComprobantesTributarios'

/** Comprobantes de retención (tipo 20). Se emiten al pagar facturas a un proveedor, desde Cuentas por pagar; uno puede cubrir varias. */
export function RetencionesPage() {
  const { puede } = useSesion()
  const [compra, setCompra] = useState<number | null>(null)
  const verCompra = puede('compras.ver') || puede('cuentas.ver')

  return (
    <ComprobantesTributariosPage<RetencionFila>
      titulo="Retenciones"
      descripcion="Comprobantes de retención emitidos al pagar facturas de proveedores. Se generan desde Cuentas por pagar."
      queryKey={comprasKeys.retenciones}
      fetcher={comprasApi.retenciones}
      buscador="Buscar por serie, proveedor, RUC o factura…"
      importe="Pago"
      monto="Retenido"
      reintentar={puede('cuentas.pagar') ? comprasApi.reintentarRetencion : undefined}
      revertir={puede('facturacion.retenciones') ? comprasApi.revertirRetencion : undefined}
      pdf={comprasApi.pdfRetencion}
      documento={{
        header: 'Proveedor y facturas',
        cell: ({ row: { original: r } }) =>
          r.compra && (
            <div className="grid leading-tight">
              <span>{r.compra.proveedor_nombre}</span>
              <span className="text-muted-foreground text-xs">
                RUC {r.compra.proveedor_num_doc} ·{' '}
                {(r.documentos.length > 0 ? r.documentos : [{ compra_id: r.compra.id, numero: r.compra.numero }]).map((d, i) => (
                  <span key={d.compra_id}>
                    {i > 0 && ', '}
                    {verCompra ? (
                      <button type="button" className="underline-offset-4 hover:underline" onClick={() => setCompra(d.compra_id)}>
                        {d.numero}
                      </button>
                    ) : (
                      d.numero
                    )}
                  </span>
                ))}
              </span>
            </div>
          ),
      }}
    >
      {compra !== null && <CompraDialog key={compra} id={compra} onCerrar={() => setCompra(null)} />}
    </ComprobantesTributariosPage>
  )
}
