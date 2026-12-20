import { useSesion } from '@/features/auth/sesion-context'
import { PageHeader } from '@/components/shared/PageHeader'
import { Card, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'

/** Indicadores comerciales: se completan en F12 (plan §10). */
export function DashboardPage() {
  const { sesion, empresa } = useSesion()

  return (
    <>
      <PageHeader titulo={`Hola, ${sesion?.user.name.split(' ')[0]}`} descripcion={empresa?.razon_social} />
      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {['Ventas del día', 'Comprobantes emitidos', 'Por cobrar', 'Estado SUNAT'].map((t) => (
          <Card key={t}>
            <CardHeader>
              <CardDescription>{t}</CardDescription>
              <CardTitle className="text-muted-foreground text-2xl">—</CardTitle>
            </CardHeader>
          </Card>
        ))}
      </div>
      <p className="text-muted-foreground text-sm">Los indicadores se activan a medida que se implementan los módulos de ventas (F4) y dashboard (F12).</p>
    </>
  )
}
