import { Link } from 'react-router'
import { PlusIcon } from 'lucide-react'
import { NOTA_VENTA } from './api'
import { TablaComprobantes } from './TablaComprobantes'
import { useSesion } from '@/features/auth/sesion-context'
import { PageHeader } from '@/components/shared/PageHeader'
import { Button } from '@/components/ui/button'

export function NotasVentaPage() {
  const { puede } = useSesion()
  return (
    <>
      <PageHeader
        titulo="Notas de venta"
        descripcion="Ventas internas: mueven stock y caja, pero no son comprobantes de pago. Al convertirlas pasan a Comprobantes."
        acciones={
          puede('cotizaciones.crear') &&
          puede('ventas.crear') && (
            <Button asChild>
              <Link to="/ventas/nueva?nota=1">
                <PlusIcon />
                Nueva nota de venta
              </Link>
            </Button>
          )
        }
      />
      <TablaComprobantes filtros={{ tipo: NOTA_VENTA }} vacio="No hay notas de venta por convertir." />
    </>
  )
}
