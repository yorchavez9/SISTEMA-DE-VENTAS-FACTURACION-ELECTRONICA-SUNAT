import { useState } from 'react'
import { NOTA_CREDITO, NOTA_DEBITO } from './api'
import { TablaComprobantes } from './TablaComprobantes'
import { PageHeader } from '@/components/shared/PageHeader'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'

export function NotasPage() {
  const [tipo, setTipo] = useState(NOTA_CREDITO)
  return (
    <>
      <PageHeader titulo="Notas de crédito y débito" descripcion="Se emiten desde el detalle de una factura o boleta aceptada." />
      <Tabs value={tipo} onValueChange={setTipo}>
        <TabsList>
          <TabsTrigger value={NOTA_CREDITO}>Crédito</TabsTrigger>
          <TabsTrigger value={NOTA_DEBITO}>Débito</TabsTrigger>
        </TabsList>
      </Tabs>
      <TablaComprobantes
        key={tipo}
        filtros={{ tipo }}
        vacio={tipo === NOTA_CREDITO ? 'Todavía no hay notas de crédito.' : 'Todavía no hay notas de débito.'}
      />
    </>
  )
}
