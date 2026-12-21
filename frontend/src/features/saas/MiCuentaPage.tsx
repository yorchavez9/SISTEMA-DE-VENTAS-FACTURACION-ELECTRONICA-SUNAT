import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { PlusIcon } from 'lucide-react'
import { cuentaApi, ESTADOS_CUENTA, saasKeys } from './api'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoTexto } from '@/components/shared/Campos'
import { FormDialog } from '@/components/shared/FormDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { SinAcceso } from '@/components/shared/SinAcceso'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatLimite, formatMoneda } from '@/lib/format'

export function MiCuentaPage() {
  const { sesion } = useSesion()
  return sesion?.user.es_propietario ? <Contenido /> : <SinAcceso mensaje="Solo el propietario administra la cuenta." />
}

function Contenido() {
  const { data, isPending, error } = useQuery({ queryKey: saasKeys.cuenta, queryFn: cuentaApi.obtener })
  const [nueva, setNueva] = useState(false)
  if (isPending) return <Skeleton className="h-96" />
  if (error)
    return (
      <Alert variant="destructive">
        <AlertDescription>{mensajeError(error)}</AlertDescription>
      </Alert>
    )

  const s = data.suscripcion
  return (
    <>
      <PageHeader titulo="Mi cuenta" descripcion={data.nombre} />
      <div className="grid gap-4 md:grid-cols-2">
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2">
              {s ? `Plan ${s.plan.nombre}` : 'Sin plan asignado'}
              <Badge variant={data.estado === 'vencida' ? 'destructive' : 'secondary'}>{ESTADOS_CUENTA[data.estado]}</Badge>
            </CardTitle>
            {s && (
              <CardDescription>
                {s.ciclo === 'prueba' ? 'Prueba gratis' : `${formatMoneda(s.monto)} · ${s.ciclo}`} · Vence el {formatFecha(s.fin)}
              </CardDescription>
            )}
          </CardHeader>
          <CardContent className="text-muted-foreground text-sm">Para renovar o cambiar de plan, contacte a soporte.</CardContent>
        </Card>
        <Card>
          <CardHeader>
            <CardTitle>Uso del plan</CardTitle>
          </CardHeader>
          <CardContent>
            <dl className="grid grid-cols-[1fr_auto] gap-y-2 text-sm">
              <dt>Empresas</dt>
              <dd>
                {data.uso.empresas} de {formatLimite(s?.plan.max_empresas ?? null)}
              </dd>
              <dt>Usuarios</dt>
              <dd>
                {data.uso.usuarios} de {formatLimite(s?.plan.max_usuarios ?? null)}
              </dd>
              <dt>Sucursales por empresa</dt>
              <dd>{formatLimite(s?.plan.max_sucursales ?? null)}</dd>
              <dt>Comprobantes al mes</dt>
              <dd>{formatLimite(s?.plan.max_comprobantes_mes ?? null)}</dd>
            </dl>
          </CardContent>
        </Card>
      </div>
      <div className="flex items-center justify-between">
        <h2 className="font-semibold">Empresas</h2>
        <Button onClick={() => setNueva(true)}>
          <PlusIcon />
          Nueva empresa
        </Button>
      </div>
      <div className="overflow-hidden rounded-lg border">
        <Table>
          <TableHeader className="bg-muted/50">
            <TableRow>
              <TableHead>RUC</TableHead>
              <TableHead>Razón social</TableHead>
              <TableHead>Entorno</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {data.empresas.map((e) => (
              <TableRow key={e.id}>
                <TableCell>{e.ruc}</TableCell>
                <TableCell>{e.razon_social}</TableCell>
                <TableCell>{e.entorno === 'production' ? 'Producción' : 'Beta'}</TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>
      {nueva && <NuevaEmpresa onCerrar={() => setNueva(false)} />}
    </>
  )
}

const schema = z.object({
  ruc: z.string().regex(/^\d{11}$/, 'El RUC tiene 11 dígitos.'),
  razon_social: z.string().trim().min(1, 'Campo obligatorio.').max(200),
  nombre_comercial: z.string().trim().max(200),
})

function NuevaEmpresa({ onCerrar }: { onCerrar: () => void }) {
  const queryClient = useQueryClient()
  const form = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema), defaultValues: { ruc: '', razon_social: '', nombre_comercial: '' } })

  return (
    <FormDialog
      form={form}
      queryKey={saasKeys.cuenta}
      titulo="Nueva empresa"
      descripcion="Después de crearla, selecciónela en la barra superior para configurarla."
      guardar={async (v) => {
        const r = await cuentaApi.crearEmpresa(v)
        await queryClient.invalidateQueries({ queryKey: ['sesion'] })
        return r
      }}
      onCerrar={onCerrar}
    >
      <CampoTexto control={form.control} name="ruc" label="RUC" inputMode="numeric" maxLength={11} />
      <CampoTexto control={form.control} name="razon_social" label="Razón social" />
      <CampoTexto control={form.control} name="nombre_comercial" label="Nombre comercial (opcional)" className="sm:col-span-2" />
    </FormDialog>
  )
}
