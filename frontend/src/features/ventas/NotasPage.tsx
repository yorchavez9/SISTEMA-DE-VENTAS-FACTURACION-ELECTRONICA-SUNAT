import { NOTA_CREDITO } from './api'
import { TablaComprobantes } from './TablaComprobantes'
import { PageHeader } from '@/components/shared/PageHeader'

export function NotasPage() {
  return (
    <>
      <PageHeader titulo="Notas de crédito" descripcion="Se emiten desde el detalle de una factura o boleta aceptada." />
      <TablaComprobantes filtros={{ tipo: NOTA_CREDITO }} vacio="Todavía no hay notas de crédito." />
    </>
  )
}
