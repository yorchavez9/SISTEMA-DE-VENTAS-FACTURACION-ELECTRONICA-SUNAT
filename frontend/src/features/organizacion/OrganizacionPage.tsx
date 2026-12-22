import { useMemo, useState } from 'react'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Loader2Icon, PencilIcon, PlusIcon, PowerIcon, RefreshCwIcon, Trash2Icon } from 'lucide-react'
import {
  almacenesApi,
  cajasApi,
  organizacionKeys,
  seriesApi,
  sucursalesApi,
  TIPOS_SERIE,
  type Almacen,
  type Caja,
  type Serie,
  type Sucursal,
} from './api'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoCheck, CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { FormDialog } from '@/components/shared/FormDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { mensajeError } from '@/lib/errors'

/** undefined = cerrado; null = nuevo; T = editar. */
type Edicion<T> = T | null | undefined

export function OrganizacionPage() {
  const { puede } = useSesion()
  const verSucursales = puede('sucursales.ver')

  return (
    <>
      <PageHeader titulo="Sucursales y series" descripcion="Establecimientos, almacenes, cajas y numeración de comprobantes." />
      <Tabs defaultValue={verSucursales ? 'sucursales' : 'series'}>
        <TabsList>
          {verSucursales && (
            <>
              <TabsTrigger value="sucursales">Sucursales</TabsTrigger>
              <TabsTrigger value="almacenes">Almacenes</TabsTrigger>
              <TabsTrigger value="cajas">Cajas</TabsTrigger>
            </>
          )}
          {puede('series.ver') && <TabsTrigger value="series">Series</TabsTrigger>}
        </TabsList>
        {verSucursales && (
          <>
            <TabsContent value="sucursales" className="pt-2">
              <Sucursales />
            </TabsContent>
            <TabsContent value="almacenes" className="pt-2">
              <Almacenes />
            </TabsContent>
            <TabsContent value="cajas" className="pt-2">
              <Cajas />
            </TabsContent>
          </>
        )}
        {puede('series.ver') && (
          <TabsContent value="series" className="pt-2">
            <Series />
          </TabsContent>
        )}
      </Tabs>
    </>
  )
}

function EstadoBadge({ activo }: { activo: boolean }) {
  return <Badge variant={activo ? 'default' : 'outline'}>{activo ? 'Activo' : 'Inactivo'}</Badge>
}

function EstadoApi({ id, error }: { id: number | null; error: string | null }) {
  if (error)
    return (
      <span className="text-destructive block max-w-64 text-xs whitespace-normal" role="status">
        {error}
      </span>
    )
  return <Badge variant={id ? 'secondary' : 'outline'}>{id ? 'Sincronizada' : 'Sin sincronizar'}</Badge>
}

function BotonNuevo({ onClick, children }: { onClick: () => void; children: string }) {
  return (
    <Button className="ml-auto" onClick={onClick}>
      <PlusIcon />
      {children}
    </Button>
  )
}

/** Editar/eliminar con confirmación, según permisos de sucursales. */
const TODOS = 'todos'

function Acciones({ nombre, onEditar, eliminar }: { nombre: string; onEditar: () => void; eliminar?: () => Promise<void> }) {
  const { puede } = useSesion()
  const queryClient = useQueryClient()

  return (
    <div className="flex justify-end gap-1">
      {puede('sucursales.editar') && (
        <Button variant="ghost" size="icon-sm" aria-label={`Editar ${nombre}`} onClick={onEditar}>
          <PencilIcon />
        </Button>
      )}
      {eliminar && puede('sucursales.eliminar') && (
        <ConfirmDialog
          trigger={
            <Button variant="ghost" size="icon-sm" aria-label={`Eliminar ${nombre}`}>
              <Trash2Icon />
            </Button>
          }
          titulo={`¿Eliminar "${nombre}"?`}
          descripcion="Esta acción no se puede deshacer."
          textoConfirmar="Eliminar"
          destructivo
          onConfirmar={async () => {
            try {
              await eliminar()
              toast.success('Eliminado.')
              await queryClient.invalidateQueries({ queryKey: organizacionKeys.todo })
            } catch (e) {
              toast.error(mensajeError(e))
            }
          }}
        />
      )}
    </div>
  )
}

function useOpcionesSucursal(soloActivas = false) {
  const { data } = useQuery({
    queryKey: [...organizacionKeys.sucursales, 'opciones'],
    queryFn: () => sucursalesApi.listar({ per_page: 100, sort: 'cod_local' }),
  })
  return (data?.data ?? []).filter((s) => !soloActivas || s.activo).map((s) => ({ value: String(s.id), label: `${s.cod_local} · ${s.nombre}` }))
}

const nombre = z.string().trim().min(1, 'Campo obligatorio.').max(100)
const sucursalId = z.string().min(1, 'Seleccione la sucursal.')

// ---------- Sucursales ----------

const sucursalSchema = z.object({
  nombre,
  cod_local: z.string().regex(/^\d{4}$/, 'Debe tener 4 dígitos.'),
  direccion: z.string().trim().min(1, 'Campo obligatorio.').max(250),
  ubigeo: z.string().regex(/^\d{6}$/, 'Debe tener 6 dígitos.'),
  telefono: z.string().trim().max(30),
  email: z.union([z.literal(''), z.email('Correo inválido.')]),
  activo: z.boolean(),
})

function Sucursales() {
  const { puede } = useSesion()
  const [edicion, setEdicion] = useState<Edicion<Sucursal>>()
  const columns = useMemo<DataTableColumn<Sucursal>[]>(
    () => [
      { id: 'cod', header: 'Código', sortKey: 'cod_local', cell: ({ row }) => row.original.cod_local },
      {
        id: 'nombre',
        header: 'Sucursal',
        sortKey: 'nombre',
        cell: ({ row: { original: s } }) => (
          <div className="grid leading-tight">
            <span className="font-medium">
              {s.nombre} {s.es_principal && <Badge variant="secondary">Principal</Badge>}
            </span>
            <span className="text-muted-foreground text-xs">{s.direccion}</span>
          </div>
        ),
      },
      { id: 'estado', header: 'Estado', cell: ({ row }) => <EstadoBadge activo={row.original.activo} /> },
      { id: 'api', header: 'API', cell: ({ row: { original: s } }) => <EstadoApi id={s.api_sucursal_id} error={s.api_error} /> },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: s } }) => (
          <Acciones nombre={s.nombre} onEditar={() => setEdicion(s)} eliminar={s.es_principal ? undefined : () => sucursalesApi.eliminar(s.id)} />
        ),
      },
    ],
    [],
  )

  return (
    <>
      <DataTable
        queryKey={organizacionKeys.sucursales}
        fetcher={sucursalesApi.listar}
        columns={columns}
        defaultSort="cod_local"
        toolbar={puede('sucursales.crear') && <BotonNuevo onClick={() => setEdicion(null)}>Nueva sucursal</BotonNuevo>}
      />
      {edicion !== undefined && <SucursalDialog sucursal={edicion} onCerrar={() => setEdicion(undefined)} />}
    </>
  )
}

function SucursalDialog({ sucursal, onCerrar }: { sucursal: Sucursal | null; onCerrar: () => void }) {
  const form = useForm<z.infer<typeof sucursalSchema>>({
    resolver: zodResolver(sucursalSchema),
    defaultValues: {
      nombre: sucursal?.nombre ?? '',
      cod_local: sucursal?.cod_local ?? '',
      direccion: sucursal?.direccion ?? '',
      ubigeo: sucursal?.ubigeo ?? '',
      telefono: sucursal?.telefono ?? '',
      email: sucursal?.email ?? '',
      activo: sucursal?.activo ?? true,
    },
  })
  const codigoFijo = !!sucursal && (sucursal.es_principal || sucursal.api_sucursal_id !== null)

  return (
    <FormDialog
      form={form}
      queryKey={organizacionKeys.todo}
      titulo={sucursal ? 'Editar sucursal' : 'Nueva sucursal'}
      descripcion="El código de establecimiento es el que figura en su ficha RUC."
      guardar={(v) => sucursalesApi.guardar(sucursal?.id ?? null, v)}
      onCerrar={onCerrar}
    >
      <CampoTexto control={form.control} name="nombre" label="Nombre" />
      <CampoTexto control={form.control} name="cod_local" label="Código SUNAT" inputMode="numeric" maxLength={4} readOnly={codigoFijo} placeholder="0001" />
      <CampoTexto control={form.control} name="direccion" label="Dirección" className="sm:col-span-2" />
      <CampoTexto control={form.control} name="ubigeo" label="Ubigeo" inputMode="numeric" maxLength={6} />
      <CampoTexto control={form.control} name="telefono" label="Teléfono" />
      <CampoTexto control={form.control} name="email" label="Correo" type="email" className="sm:col-span-2" />
      {!sucursal?.es_principal && <CampoCheck control={form.control} name="activo" label="Activa" />}
    </FormDialog>
  )
}

// ---------- Almacenes ----------

const almacenSchema = z.object({ sucursal_id: sucursalId, nombre, es_principal: z.boolean(), activo: z.boolean() })

function Almacenes() {
  const { puede } = useSesion()
  const [edicion, setEdicion] = useState<Edicion<Almacen>>()
  const columns = useMemo<DataTableColumn<Almacen>[]>(
    () => [
      {
        id: 'nombre',
        header: 'Almacén',
        sortKey: 'nombre',
        cell: ({ row: { original: a } }) => (
          <span className="font-medium">
            {a.nombre} {a.es_principal && <Badge variant="secondary">Principal</Badge>}
          </span>
        ),
      },
      { id: 'sucursal', header: 'Sucursal', cell: ({ row }) => row.original.sucursal.nombre },
      { id: 'estado', header: 'Estado', cell: ({ row }) => <EstadoBadge activo={row.original.activo} /> },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: a } }) => <Acciones nombre={a.nombre} onEditar={() => setEdicion(a)} eliminar={() => almacenesApi.eliminar(a.id)} />,
      },
    ],
    [],
  )

  return (
    <>
      <DataTable
        queryKey={organizacionKeys.almacenes}
        fetcher={almacenesApi.listar}
        columns={columns}
        defaultSort="nombre"
        toolbar={puede('sucursales.crear') && <BotonNuevo onClick={() => setEdicion(null)}>Nuevo almacén</BotonNuevo>}
      />
      {edicion !== undefined && <AlmacenDialog almacen={edicion} onCerrar={() => setEdicion(undefined)} />}
    </>
  )
}

function AlmacenDialog({ almacen, onCerrar }: { almacen: Almacen | null; onCerrar: () => void }) {
  const sucursales = useOpcionesSucursal()
  const form = useForm<z.infer<typeof almacenSchema>>({
    resolver: zodResolver(almacenSchema),
    defaultValues: {
      sucursal_id: almacen ? String(almacen.sucursal_id) : '',
      nombre: almacen?.nombre ?? '',
      es_principal: almacen?.es_principal ?? false,
      activo: almacen?.activo ?? true,
    },
  })

  return (
    <FormDialog
      form={form}
      queryKey={organizacionKeys.todo}
      titulo={almacen ? 'Editar almacén' : 'Nuevo almacén'}
      descripcion="El almacén principal es el que usa la sucursal por defecto."
      guardar={(v) => almacenesApi.guardar(almacen?.id ?? null, v)}
      onCerrar={onCerrar}
    >
      <CampoTexto control={form.control} name="nombre" label="Nombre" />
      <CampoSelect control={form.control} name="sucursal_id" label="Sucursal" opciones={sucursales} />
      <CampoCheck control={form.control} name="es_principal" label="Principal de la sucursal" />
      <CampoCheck control={form.control} name="activo" label="Activo" />
    </FormDialog>
  )
}

// ---------- Cajas ----------

const cajaSchema = z.object({ sucursal_id: sucursalId, nombre, activo: z.boolean() })

function Cajas() {
  const { puede } = useSesion()
  const [edicion, setEdicion] = useState<Edicion<Caja>>()
  const columns = useMemo<DataTableColumn<Caja>[]>(
    () => [
      { id: 'nombre', header: 'Caja', sortKey: 'nombre', cell: ({ row }) => <span className="font-medium">{row.original.nombre}</span> },
      { id: 'sucursal', header: 'Sucursal', cell: ({ row }) => row.original.sucursal.nombre },
      { id: 'estado', header: 'Estado', cell: ({ row }) => <EstadoBadge activo={row.original.activo} /> },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: c } }) => <Acciones nombre={c.nombre} onEditar={() => setEdicion(c)} eliminar={() => cajasApi.eliminar(c.id)} />,
      },
    ],
    [],
  )

  return (
    <>
      <DataTable
        queryKey={organizacionKeys.cajas}
        fetcher={cajasApi.listar}
        columns={columns}
        defaultSort="nombre"
        toolbar={puede('sucursales.crear') && <BotonNuevo onClick={() => setEdicion(null)}>Nueva caja</BotonNuevo>}
      />
      {edicion !== undefined && <CajaDialog caja={edicion} onCerrar={() => setEdicion(undefined)} />}
    </>
  )
}

function CajaDialog({ caja, onCerrar }: { caja: Caja | null; onCerrar: () => void }) {
  const sucursales = useOpcionesSucursal()
  const form = useForm<z.infer<typeof cajaSchema>>({
    resolver: zodResolver(cajaSchema),
    defaultValues: { sucursal_id: caja ? String(caja.sucursal_id) : '', nombre: caja?.nombre ?? '', activo: caja?.activo ?? true },
  })

  return (
    <FormDialog
      form={form}
      queryKey={organizacionKeys.todo}
      titulo={caja ? 'Editar caja' : 'Nueva caja'}
      descripcion="Punto de cobro de una sucursal."
      guardar={(v) => cajasApi.guardar(caja?.id ?? null, v)}
      onCerrar={onCerrar}
    >
      <CampoTexto control={form.control} name="nombre" label="Nombre" />
      <CampoSelect control={form.control} name="sucursal_id" label="Sucursal" opciones={sucursales} />
      <CampoCheck control={form.control} name="activo" label="Activa" />
    </FormDialog>
  )
}

// ---------- Series ----------

const serieSchema = z.object({
  sucursal_id: sucursalId,
  tipo_comprobante: z.string().min(1, 'Seleccione el tipo.'),
  serie: z
    .string()
    .trim()
    .toUpperCase()
    .regex(/^[A-Z][A-Z0-9]{3}$/, 'Una letra y 3 letras o números.'),
  correlativo_actual: z.string().regex(/^\d{1,8}$/, 'Número entre 0 y 99999999.'),
})

function Series() {
  const { puede, empresa } = useSesion()
  const gestionar = puede('series.gestionar')
  const conectada = empresa?.integracion_estado === 'verificada'
  const queryClient = useQueryClient()
  const [dialogo, setDialogo] = useState<'nueva' | 'defecto' | null>(null)
  const refrescar = () => queryClient.invalidateQueries({ queryKey: organizacionKeys.todo })
  const onError = (e: unknown) => {
    toast.error(mensajeError(e))
  }

  const sincronizar = useMutation({
    mutationFn: seriesApi.sincronizar,
    onSuccess: (r) => {
      refrescar()
      if (r.data.errores) toast.warning(r.message)
      else toast.success(r.message)
    },
    onError,
  })
  const { mutate: cambiarEstado, isPending: cambiando } = useMutation({
    mutationFn: (s: Serie) => seriesApi.cambiarEstado(s.id, !s.activo),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: organizacionKeys.series }),
    onError,
  })
  const [aEliminar, setAEliminar] = useState<Serie | null>(null)
  const [tipo, setTipo] = useState(TODOS)
  const [sucursal, setSucursal] = useState(TODOS)
  const sucursales = useOpcionesSucursal()

  const columns = useMemo<DataTableColumn<Serie>[]>(
    () => [
      { id: 'serie', header: 'Serie', sortKey: 'serie', cell: ({ row }) => <span className="font-mono font-medium">{row.original.serie}</span> },
      {
        id: 'tipo',
        header: 'Comprobante',
        sortKey: 'tipo_comprobante',
        cell: ({ row }) => TIPOS_SERIE.find((t) => t.value === row.original.tipo_comprobante)?.label ?? row.original.tipo_comprobante,
      },
      { id: 'sucursal', header: 'Sucursal', cell: ({ row }) => row.original.sucursal.nombre },
      { id: 'correlativo', header: 'Último número', cell: ({ row }) => row.original.correlativo_actual },
      { id: 'estado', header: 'Estado', cell: ({ row }) => <EstadoBadge activo={row.original.activo} /> },
      { id: 'api', header: 'API', cell: ({ row: { original: s } }) => <EstadoApi id={s.api_serie_id} error={s.api_error} /> },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: s } }) =>
          gestionar && (
            <div className="flex justify-end gap-1">
              <Button
                variant="ghost"
                size="icon-sm"
                disabled={cambiando}
                aria-label={`${s.activo ? 'Desactivar' : 'Activar'} ${s.serie}`}
                title={s.activo ? 'Desactivar' : 'Activar'}
                onClick={() => cambiarEstado(s)}
              >
                <PowerIcon />
              </Button>
              {s.correlativo_actual === 0 && (
                <Button variant="ghost" size="icon-sm" aria-label={`Eliminar ${s.serie}`} onClick={() => setAEliminar(s)}>
                  <Trash2Icon />
                </Button>
              )}
            </div>
          ),
      },
    ],
    [gestionar, cambiando, cambiarEstado],
  )

  return (
    <>
      <DataTable
        queryKey={organizacionKeys.series}
        fetcher={seriesApi.listar}
        columns={columns}
        defaultSort="tipo_comprobante"
        buscador="Buscar serie…"
        filtros={{ tipo_comprobante: tipo === TODOS ? undefined : tipo, sucursal_id: sucursal === TODOS ? undefined : sucursal }}
        vacio="No hay series con estos filtros. Cree las series por defecto o sincronice con la API para traer las que ya tenga allí."
        toolbar={
          <>
            <Select value={tipo} onValueChange={setTipo}>
              <SelectTrigger className="w-48" aria-label="Tipo de comprobante">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value={TODOS}>Todos los tipos</SelectItem>
                {TIPOS_SERIE.map((t) => (
                  <SelectItem key={t.value} value={t.value}>
                    {t.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            {sucursales.length > 1 && (
              <Select value={sucursal} onValueChange={setSucursal}>
                <SelectTrigger className="w-48" aria-label="Sucursal">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value={TODOS}>Todas las sucursales</SelectItem>
                  {sucursales.map((s) => (
                    <SelectItem key={s.value} value={s.value}>
                      {s.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            )}
            {gestionar && (
              <div className="ml-auto flex flex-wrap gap-2">
                <Button
                  variant="outline"
                  onClick={() => sincronizar.mutate()}
                  disabled={!conectada || sincronizar.isPending}
                  title={conectada ? undefined : 'Primero conecte la API en Configuración › Conexión'}
                >
                  {sincronizar.isPending ? <Loader2Icon className="animate-spin" /> : <RefreshCwIcon />}
                  Sincronizar con la API
                </Button>
                <Button variant="outline" onClick={() => setDialogo('defecto')}>
                  Series por defecto
                </Button>
                <Button onClick={() => setDialogo('nueva')}>
                  <PlusIcon />
                  Nueva serie
                </Button>
              </div>
            )}
          </>
        }
      />
      {dialogo === 'nueva' && <SerieDialog onCerrar={() => setDialogo(null)} />}
      {dialogo === 'defecto' && <SeriesDefectoDialog onCerrar={() => setDialogo(null)} />}
      <ConfirmDialog
        abierto={aEliminar !== null}
        onAbiertoChange={(v) => !v && setAEliminar(null)}
        titulo={`¿Eliminar la serie ${aEliminar?.serie ?? ''}?`}
        descripcion="Solo se eliminan series sin comprobantes, aquí y en la API; si ya existe en la API, también se elimina allí. Una serie usada se desactiva."
        textoConfirmar="Eliminar"
        destructivo
        onConfirmar={async () => {
          if (!aEliminar) return
          try {
            await seriesApi.eliminar(aEliminar.id)
            await refrescar()
            toast.success('Serie eliminada.')
          } catch (e) {
            onError(e)
          }
        }}
      />
    </>
  )
}

function SerieDialog({ onCerrar }: { onCerrar: () => void }) {
  const sucursales = useOpcionesSucursal(true)
  const form = useForm<z.infer<typeof serieSchema>>({
    resolver: zodResolver(serieSchema),
    defaultValues: { sucursal_id: '', tipo_comprobante: '01', serie: '', correlativo_actual: '0' },
  })
  const tipo = useWatch({ control: form.control, name: 'tipo_comprobante' })

  return (
    <FormDialog
      form={form}
      queryKey={organizacionKeys.todo}
      titulo="Nueva serie"
      descripcion="Si ya emitía con esta serie en otro sistema, indique el último número usado."
      guardar={(v) => seriesApi.guardar(null, { ...v, correlativo_actual: Number(v.correlativo_actual) })}
      onCerrar={onCerrar}
    >
      <CampoSelect control={form.control} name="tipo_comprobante" label="Comprobante" opciones={TIPOS_SERIE} />
      <CampoSelect control={form.control} name="sucursal_id" label="Sucursal" opciones={sucursales} />
      <CampoTexto
        control={form.control}
        name="serie"
        label="Serie"
        maxLength={4}
        descripcion={`Empieza con ${TIPOS_SERIE.find((t) => t.value === tipo)?.prefijo ?? 'letra'}.`}
      />
      <CampoTexto control={form.control} name="correlativo_actual" label="Último número emitido" inputMode="numeric" maxLength={8} />
    </FormDialog>
  )
}

const defectoSchema = z.object({ sucursal_id: sucursalId })

function SeriesDefectoDialog({ onCerrar }: { onCerrar: () => void }) {
  const sucursales = useOpcionesSucursal(true)
  const form = useForm<z.infer<typeof defectoSchema>>({ resolver: zodResolver(defectoSchema), defaultValues: { sucursal_id: '' } })

  return (
    <FormDialog
      form={form}
      queryKey={organizacionKeys.todo}
      titulo="Crear series por defecto"
      descripcion="Crea factura, boleta, notas de crédito y débito, y guía de remitente con la siguiente numeración libre."
      guardar={(v) => seriesApi.porDefecto(Number(v.sucursal_id))}
      onCerrar={onCerrar}
    >
      <CampoSelect control={form.control} name="sucursal_id" label="Sucursal" opciones={sucursales} className="sm:col-span-2" />
    </FormDialog>
  )
}
