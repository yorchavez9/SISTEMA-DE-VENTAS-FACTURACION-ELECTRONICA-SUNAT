import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useNavigate } from 'react-router'
import { toast } from 'sonner'
import { EllipsisIcon, Loader2Icon, PlusIcon } from 'lucide-react'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { cuentaApi, ESTADOS_CUENTA, saasKeys, type EmpresaCuenta } from './api'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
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
import { mensajeError } from '@/lib/errors'
import { formatFecha, formatLimite, formatMoneda } from '@/lib/format'

export function MiCuentaPage() {
  const { sesion } = useSesion()
  return sesion?.user.es_propietario ? <Contenido /> : <SinAcceso mensaje="Solo el propietario administra la cuenta." />
}

function Contenido() {
  const { empresa: actual } = useSesion()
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
  const columnas: DataTableColumn<EmpresaCuenta>[] = [
    { id: 'ruc', header: 'RUC', cell: ({ row }) => <span className="font-mono">{row.original.ruc}</span> },
    {
      id: 'razon_social',
      header: 'Razón social',
      movil: 'titulo',
      cell: ({ row: { original: e } }) => (
        <div className="grid leading-tight">
          <span className="font-medium">{e.razon_social}</span>
          {e.nombre_comercial && <span className="text-muted-foreground text-xs">{e.nombre_comercial}</span>}
        </div>
      ),
    },
    {
      id: 'integracion',
      header: 'Facturación electrónica',
      cell: ({ row: { original: e } }) => (
        <div className="flex flex-wrap items-center gap-1">
          <Badge variant={e.integracion === 'verificada' ? 'secondary' : e.integracion === 'error' ? 'destructive' : 'outline'}>
            {CONEXION[e.integracion]}
          </Badge>
          <span className="text-muted-foreground text-xs">{e.entorno === 'production' ? 'Producción' : 'Beta'}</span>
        </div>
      ),
    },
    {
      id: 'estado',
      header: 'Estado',
      cell: ({ row: { original: e } }) => (
        <>
          <Badge variant={e.estado === 'activa' ? 'secondary' : 'outline'}>{e.estado === 'activa' ? 'Activa' : 'Inactiva'}</Badge>
          {actual?.id === e.id && <span className="text-muted-foreground ml-2 text-xs">en uso</span>}
        </>
      ),
    },
    { id: 'acciones', header: '', cell: ({ row }) => <AccionesEmpresa e={row.original} /> },
  ]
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
      <DataTable datos={data.empresas} columns={columnas} porPagina={false} />
      {nueva && <NuevaEmpresa onCerrar={() => setNueva(false)} />}
    </>
  )
}

const CONEXION: Record<EmpresaCuenta['integracion'], string> = { sin_configurar: 'Sin conectar', verificada: 'Conectada', error: 'Con error' }

/** Menú de acciones de una empresa, con sus diálogos. */
function AccionesEmpresa({ e }: { e: EmpresaCuenta }) {
  const { empresa: actual, seleccionarEmpresa } = useSesion()
  const queryClient = useQueryClient()
  const navigate = useNavigate()
  const [dialogo, setDialogo] = useState<'estado' | 'eliminar' | null>(null)
  const activa = e.estado === 'activa'
  const esActual = actual?.id === e.id
  const refrescar = () => Promise.all([queryClient.invalidateQueries({ queryKey: saasKeys.cuenta }), queryClient.invalidateQueries({ queryKey: ['sesion'] })])
  const configurar = useMutation({
    mutationFn: async () => {
      if (!esActual) await seleccionarEmpresa(e.id)
    },
    onSuccess: () => navigate('/configuracion/empresa'),
    onError: (err) => toast.error(mensajeError(err)),
  })

  return (
    <>
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <Button variant="ghost" size="icon-sm" aria-label={`Acciones de ${e.razon_social}`}>
            <EllipsisIcon />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem disabled={!activa || configurar.isPending} onSelect={() => configurar.mutate()}>
            Configurar
          </DropdownMenuItem>
          <DropdownMenuItem disabled={esActual} onSelect={() => setDialogo('estado')}>
            {activa ? 'Desactivar' : 'Activar'}
          </DropdownMenuItem>
          <DropdownMenuSeparator />
          <DropdownMenuItem variant="destructive" disabled={esActual} onSelect={() => setDialogo('eliminar')}>
            Eliminar
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
      <ConfirmDialog
        abierto={dialogo === 'estado'}
        onAbiertoChange={(v) => !v && setDialogo(null)}
        titulo={`¿${activa ? 'Desactivar' : 'Activar'} ${e.razon_social}?`}
        descripcion={
          activa
            ? 'Nadie podrá entrar a esta empresa ni emitir con ella. Sus datos y comprobantes se conservan, y puede activarla de nuevo.'
            : 'Los usuarios con acceso podrán volver a entrar. Requiere cupo de empresas en su plan.'
        }
        textoConfirmar={activa ? 'Desactivar' : 'Activar'}
        destructivo={activa}
        onConfirmar={async () => {
          try {
            await cuentaApi.estadoEmpresa(e.id, !activa)
            await refrescar()
            toast.success(activa ? 'Empresa desactivada.' : 'Empresa activada.')
          } catch (err) {
            toast.error(mensajeError(err))
          }
        }}
      />
      {dialogo === 'eliminar' && <EliminarEmpresa e={e} onCerrar={() => setDialogo(null)} onEliminada={refrescar} />}
    </>
  )
}

function EliminarEmpresa({ e, onCerrar, onEliminada }: { e: EmpresaCuenta; onCerrar: () => void; onEliminada: () => Promise<unknown> }) {
  const [ruc, setRuc] = useState('')
  const bloqueada = e.movimientos.length > 0
  const eliminar = useMutation({
    mutationFn: () => cuentaApi.eliminarEmpresa(e.id, ruc.trim()),
    onSuccess: async () => {
      await onEliminada()
      toast.success('Empresa eliminada.')
      onCerrar()
    },
    onError: (err) => toast.error(mensajeError(err)),
  })

  return (
    <Dialog open onOpenChange={(v) => !v && !eliminar.isPending && onCerrar()}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Eliminar {e.razon_social}</DialogTitle>
          <DialogDescription>
            {bloqueada
              ? `No se puede eliminar: tiene ${e.movimientos.join(', ')}. Desactívela para conservar su información.`
              : 'Se borrarán sus sucursales, series, productos, clientes, proveedores y accesos de usuarios. No se puede deshacer. La empresa en la API de facturación no se modifica.'}
          </DialogDescription>
        </DialogHeader>
        {!bloqueada && (
          <Field>
            <FieldLabel htmlFor="confirmar-ruc">Escriba {e.ruc} para confirmar</FieldLabel>
            <Input
              placeholder="Escriba el RUC para confirmar"
              id="confirmar-ruc"
              value={ruc}
              onChange={(v) => setRuc(v.target.value)}
              inputMode="numeric"
              autoComplete="off"
              autoFocus
            />
          </Field>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={onCerrar} disabled={eliminar.isPending}>
            {bloqueada ? 'Cerrar' : 'Cancelar'}
          </Button>
          {!bloqueada && (
            <Button variant="destructive" disabled={ruc.trim() !== e.ruc || eliminar.isPending} onClick={() => eliminar.mutate()}>
              {eliminar.isPending && <Loader2Icon className="animate-spin" />}
              Eliminar definitivamente
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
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
