import { useState } from 'react'
import { Link } from 'react-router'
import { PlusIcon } from 'lucide-react'
import { ESTADOS_SUNAT, NOTA_VENTA, TIPOS_COMPROBANTE, type EstadoSunat } from './api'
import { TablaComprobantes } from './TablaComprobantes'
import { useSesion } from '@/features/auth/sesion-context'
import { PageHeader } from '@/components/shared/PageHeader'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'

const TODOS = 'todos'
const estados = (Object.entries(ESTADOS_SUNAT) as [EstadoSunat, (typeof ESTADOS_SUNAT)[EstadoSunat]][]).filter(([valor]) => valor !== 'interno')

export function ComprobantesPage() {
  const { puede } = useSesion()
  const [tipo, setTipo] = useState(TODOS)
  const [estado, setEstado] = useState(TODOS)
  const [desde, setDesde] = useState('')
  const [hasta, setHasta] = useState('')

  return (
    <>
      <PageHeader
        titulo="Comprobantes"
        descripcion="Facturas, boletas y notas emitidas, con su estado en SUNAT."
        acciones={
          puede('ventas.crear') && (
            <Button asChild>
              <Link to="/ventas/nueva">
                <PlusIcon />
                Nueva venta
              </Link>
            </Button>
          )
        }
      />
      <TablaComprobantes
        filtros={{
          tipo: tipo === TODOS ? undefined : tipo,
          sunat_estado: estado === TODOS ? undefined : estado,
          desde: desde || undefined,
          hasta: hasta || undefined,
        }}
        toolbar={
          <>
            <Select value={tipo} onValueChange={setTipo}>
              <SelectTrigger className="w-40" aria-label="Tipo de comprobante">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={TODOS}>Todos los tipos</SelectItem>
                {Object.entries(TIPOS_COMPROBANTE).filter(([valor]) => valor !== NOTA_VENTA).map(([valor, titulo]) => (
                  <SelectItem key={valor} value={valor}>
                    {titulo}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <Select value={estado} onValueChange={setEstado}>
              <SelectTrigger className="w-44" aria-label="Estado en SUNAT">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={TODOS}>Todos los estados</SelectItem>
                {estados.map(([valor, e]) => (
                  <SelectItem key={valor} value={valor}>
                    {e.titulo}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <Input type="date" className="w-40" aria-label="Desde" value={desde} onChange={(e) => setDesde(e.target.value)} />
            <Input type="date" className="w-40" aria-label="Hasta" value={hasta} onChange={(e) => setHasta(e.target.value)} />
          </>
        }
      />
    </>
  )
}
