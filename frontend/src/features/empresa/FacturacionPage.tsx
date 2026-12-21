import { useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { useForm, useWatch, type FieldValues, type UseFormReturn } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { CheckCircle2Icon, CircleIcon, Loader2Icon, PlugZapIcon } from 'lucide-react'
import { empresaApi, empresaKeys, type Credenciales, type Empresa, type Integracion, type IntegracionRespuesta, type SuscripcionApi } from './api'
import { ConsultaTokenCard } from './ConsultaTokenCard'
import { CampoArchivo, CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Skeleton } from '@/components/ui/skeleton'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatFecha, formatFechaHora } from '@/lib/format'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'

/** URL de la colección de la API; cada cliente puede cambiarla. */
const URL_API = 'https://sunat.kodevo.es/api/v1'

const requerido = z.string().trim().min(1, 'Campo obligatorio.')
const certificado = z.custom<File>((v) => v instanceof File, 'Seleccione el certificado.')
const gre = { client_id: z.string().trim(), client_secret: z.string().trim() }
const parGre = (v: { client_id: string; client_secret: string }) => !!v.client_id === !!v.client_secret
const errorGre = { path: ['client_secret'], message: 'Ingrese client_id y client_secret juntos.' }

const REGIMENES = [
  { value: 'general', label: 'Régimen General' },
  { value: 'mype', label: 'Régimen MYPE Tributario' },
  { value: 'rer', label: 'Régimen Especial (RER)' },
  { value: 'rus', label: 'Nuevo RUS' },
]
const ENTORNOS = [
  { value: 'beta', label: 'Beta (pruebas)' },
  { value: 'production', label: 'Producción' },
]

/** Aplica la respuesta a la caché y refresca la sesión (banner, entorno y series dependen de ella). */
function useAplicar(onCredenciales?: (c: Credenciales) => void) {
  const queryClient = useQueryClient()
  return (r: IntegracionRespuesta) => {
    queryClient.setQueryData(empresaKeys.integracion, r.data)
    queryClient.invalidateQueries({ queryKey: ['sesion'] })
    queryClient.invalidateQueries({ queryKey: empresaKeys.empresa })
    if (r.credenciales) onCredenciales?.(r.credenciales)
  }
}

function useErrorFormulario<T extends FieldValues>(form: UseFormReturn<T>) {
  return (e: unknown) => {
    aplicarErroresValidacion(e, form.setError)
    toast.error(mensajeError(e))
  }
}

export function FacturacionPage() {
  const integracion = useQuery({ queryKey: empresaKeys.integracion, queryFn: empresaApi.integracion })
  const empresa = useQuery({ queryKey: empresaKeys.empresa, queryFn: empresaApi.obtener })
  const [credenciales, setCredenciales] = useState<Credenciales | null>(null)
  const i = integracion.data
  const error = integracion.error ?? empresa.error

  return (
    <>
      <PageHeader titulo="Facturación electrónica" descripcion="Conexión de esta empresa con la API de facturación y SUNAT." />
      {error && (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(error)}</AlertDescription>
        </Alert>
      )}
      {(integracion.isPending || empresa.isPending) && <Skeleton className="h-96" />}
      {i && empresa.data && (
        <>
          <Estado i={i} onCredenciales={setCredenciales} />
          <Tabs defaultValue={i.estado === 'verificada' ? 'sunat' : 'conexion'}>
            <TabsList>
              <TabsTrigger value="conexion">Conexión</TabsTrigger>
              <TabsTrigger value="sunat" disabled={i.estado !== 'verificada'}>
                SUNAT y certificado
              </TabsTrigger>
              <TabsTrigger value="regimen" disabled={i.estado !== 'verificada'}>
                Régimen tributario
              </TabsTrigger>
              <TabsTrigger value="plan" disabled={i.estado !== 'verificada'}>
                Plan de la API
              </TabsTrigger>
              <TabsTrigger value="consulta">Consulta DNI/RUC</TabsTrigger>
            </TabsList>
            <TabsContent value="conexion" className="pt-2">
              <Conexion i={i} empresa={empresa.data} onCredenciales={setCredenciales} />
            </TabsContent>
            <TabsContent value="sunat" className="grid items-start gap-4 pt-2 lg:grid-cols-2">
              <DatosSunat i={i} />
              <Certificado i={i} />
            </TabsContent>
            <TabsContent value="regimen" className="pt-2">
              <Regimen key={`${i.tax_regime}-${i.nrus_categoria}-${i.igv_rate_override}`} i={i} />
            </TabsContent>
            <TabsContent value="plan" className="pt-2">
              <PlanApi />
            </TabsContent>
            <TabsContent value="consulta" className="pt-2">
              <ConsultaTokenCard />
            </TabsContent>
          </Tabs>
        </>
      )}
      <CredencialesDialog credenciales={credenciales} onCerrar={() => setCredenciales(null)} />
    </>
  )
}

function Estado({ i, onCredenciales }: { i: Integracion; onCredenciales: (c: Credenciales) => void }) {
  const aplicar = useAplicar(onCredenciales)
  const [confirmar, setConfirmar] = useState(false)
  const probar = useMutation({
    mutationFn: empresaApi.probar,
    onSuccess: (r) => {
      aplicar(r)
      if (!r.conexion?.ok) toast.error(r.conexion?.mensaje ?? 'No se pudo conectar.')
      else if (r.sunat?.disponible === false) toast.warning('La API responde, pero SUNAT no está disponible en este momento.')
      else toast.success(r.conexion.mensaje)
    },
    onError: (e) => toast.error(mensajeError(e)),
  })

  const pasos = [
    { ok: i.estado === 'verificada', texto: 'API conectada' },
    { ok: i.certificado_configurado, texto: i.cert_vence_at ? `Certificado (vence ${i.cert_vence_at})` : 'Certificado cargado desde aquí' },
    { ok: i.gre_configurado, texto: 'Credenciales de guías (GRE)' },
  ]

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex flex-wrap items-center gap-2">
          Estado
          <Badge variant={i.estado === 'verificada' ? 'default' : i.estado === 'error' ? 'destructive' : 'outline'}>
            {i.estado === 'verificada' ? 'Conectada' : i.estado === 'error' ? 'Con error' : 'Sin configurar'}
          </Badge>
          <Badge variant="secondary">{i.entorno === 'production' ? 'Producción' : 'Beta'}</Badge>
        </CardTitle>
        <CardDescription>{i.verificada_at ? `Verificada: ${formatFechaHora(i.verificada_at)}` : 'Aún no se ha verificado la conexión.'}</CardDescription>
      </CardHeader>
      <CardContent className="space-y-4">
        {i.ultimo_error && (
          <Alert variant="destructive">
            <AlertDescription>{i.ultimo_error}</AlertDescription>
          </Alert>
        )}
        <ul className="flex flex-wrap gap-x-6 gap-y-2 text-sm">
          {pasos.map((p) => (
            <li key={p.texto} className="flex items-center gap-2">
              {p.ok ? <CheckCircle2Icon className="size-4 text-green-600" /> : <CircleIcon className="text-muted-foreground size-4" />}
              {p.texto}
            </li>
          ))}
          <li>
            <Link to="/configuracion/sucursales" className="underline underline-offset-4">
              Ver sucursales y series
            </Link>
          </li>
        </ul>
        {i.api_key && (
          <div className="flex flex-wrap gap-2">
            <Button variant="outline" onClick={() => probar.mutate()} disabled={probar.isPending}>
              {probar.isPending ? <Loader2Icon className="animate-spin" /> : <PlugZapIcon />}
              Probar conexión
            </Button>
            {i.estado === 'verificada' && (
              <Button variant="outline" onClick={() => setConfirmar(true)}>
                Regenerar credenciales
              </Button>
            )}
          </div>
        )}
        <ConfirmDialog
          abierto={confirmar}
          onAbiertoChange={setConfirmar}
          titulo="¿Regenerar las credenciales de la API?"
          descripcion="Las credenciales actuales dejarán de funcionar, también en cualquier otro sistema que las use."
          textoConfirmar="Regenerar"
          destructivo
          onConfirmar={async () => {
            try {
              aplicar(await empresaApi.regenerar())
            } catch (e) {
              toast.error(mensajeError(e))
            }
          }}
        />
      </CardContent>
    </Card>
  )
}

function Conexion({ i, empresa, onCredenciales }: { i: Integracion; empresa: Empresa; onCredenciales: (c: Credenciales) => void }) {
  return (
    <Tabs defaultValue="existentes">
      <TabsList>
        <TabsTrigger value="existentes">Ya tengo credenciales</TabsTrigger>
        <TabsTrigger value="registro">Registrar empresa</TabsTrigger>
        <TabsTrigger value="recuperar">Recuperar credenciales</TabsTrigger>
      </TabsList>
      <TabsContent value="existentes" className="pt-2">
        <Conectar i={i} />
      </TabsContent>
      <TabsContent value="registro" className="pt-2">
        <Registrar i={i} empresa={empresa} onCredenciales={onCredenciales} />
      </TabsContent>
      <TabsContent value="recuperar" className="pt-2">
        <Recuperar i={i} onCredenciales={onCredenciales} />
      </TabsContent>
    </Tabs>
  )
}

function Seccion({ titulo, descripcion, children }: { titulo: string; descripcion?: string; children: ReactNode }) {
  return (
    <Card className="max-w-3xl">
      <CardHeader>
        <CardTitle>{titulo}</CardTitle>
        {descripcion && <CardDescription>{descripcion}</CardDescription>}
      </CardHeader>
      <CardContent>{children}</CardContent>
    </Card>
  )
}

function Enviar({ pendiente, children }: { pendiente: boolean; children: ReactNode }) {
  return (
    <div className="flex justify-end sm:col-span-2">
      <Button type="submit" disabled={pendiente}>
        {pendiente && <Loader2Icon className="animate-spin" />}
        {children}
      </Button>
    </div>
  )
}

const conectarSchema = z.object({ api_base_url: requerido, api_key: requerido, api_secret: requerido })

function Conectar({ i }: { i: Integracion }) {
  const aplicar = useAplicar()
  const form = useForm<z.infer<typeof conectarSchema>>({
    resolver: zodResolver(conectarSchema),
    defaultValues: { api_base_url: i.api_base_url ?? URL_API, api_key: '', api_secret: '' },
  })
  const m = useMutation({
    mutationFn: empresaApi.conectar,
    onSuccess: (r) => {
      aplicar(r)
      form.reset({ api_base_url: r.data.api_base_url ?? URL_API, api_key: '', api_secret: '' })
      toast.success('Conexión verificada.')
    },
    onError: useErrorFormulario(form),
  })

  return (
    <Seccion titulo="Credenciales de la API" descripcion="Se comprueban antes de guardarse y deben pertenecer al RUC de esta empresa. Se almacenan cifradas.">
      <form onSubmit={form.handleSubmit((v) => m.mutate(v))} noValidate className="grid gap-4 sm:grid-cols-2">
        <CampoTexto control={form.control} name="api_base_url" label="URL de la API" className="sm:col-span-2" />
        <CampoTexto control={form.control} name="api_key" label="API key" autoComplete="off" placeholder={i.api_key ?? undefined} />
        <CampoTexto control={form.control} name="api_secret" label="API secret" type="password" autoComplete="new-password" />
        <Enviar pendiente={m.isPending}>Verificar y guardar</Enviar>
      </form>
    </Seccion>
  )
}

const registroSchema = z
  .object({
    api_base_url: requerido,
    direccion: requerido,
    ubigeo: z.string().regex(/^\d{6}$/, 'Debe tener 6 dígitos.'),
    departamento: requerido,
    provincia: requerido,
    distrito: requerido,
    sol_user: requerido,
    sol_pass: requerido,
    certificado,
    contrasena_certificado: requerido,
    tax_regime: requerido,
    plan: requerido,
    entorno: requerido,
    ...gre,
  })
  .refine(parGre, errorGre)

function Registrar({ i, empresa, onCredenciales }: { i: Integracion; empresa: Empresa; onCredenciales: (c: Credenciales) => void }) {
  const aplicar = useAplicar(onCredenciales)
  const form = useForm<z.infer<typeof registroSchema>>({
    resolver: zodResolver(registroSchema),
    defaultValues: {
      api_base_url: i.api_base_url ?? URL_API,
      direccion: empresa.direccion ?? '',
      ubigeo: empresa.ubigeo ?? '',
      departamento: empresa.departamento ?? '',
      provincia: empresa.provincia ?? '',
      distrito: empresa.distrito ?? '',
      sol_user: '',
      sol_pass: '',
      contrasena_certificado: '',
      tax_regime: i.tax_regime,
      plan: 'free',
      entorno: 'beta',
      client_id: '',
      client_secret: '',
    },
  })
  const m = useMutation({ mutationFn: empresaApi.registrar, onSuccess: aplicar, onError: useErrorFormulario(form) })
  const { control } = form

  return (
    <Seccion
      titulo={`Registrar ${empresa.razon_social} (RUC ${empresa.ruc})`}
      descripcion="Crea la empresa en la API de facturación. La clave SOL, el certificado y su contraseña se envían a la API y no se guardan en este sistema."
    >
      <form onSubmit={form.handleSubmit((v) => m.mutate(v))} noValidate className="grid gap-4 sm:grid-cols-2">
        <CampoTexto control={control} name="api_base_url" label="URL de la API" className="sm:col-span-2" />
        <CampoTexto control={control} name="direccion" label="Dirección fiscal" className="sm:col-span-2" />
        <CampoTexto control={control} name="ubigeo" label="Ubigeo" inputMode="numeric" maxLength={6} />
        <CampoTexto control={control} name="departamento" label="Departamento" />
        <CampoTexto control={control} name="provincia" label="Provincia" />
        <CampoTexto control={control} name="distrito" label="Distrito" />
        <CampoTexto control={control} name="sol_user" label="Usuario SOL" autoComplete="off" />
        <CampoTexto control={control} name="sol_pass" label="Clave SOL" type="password" autoComplete="new-password" />
        <CampoArchivo control={control} name="certificado" label="Certificado digital (.pfx)" accept=".pfx,.p12" />
        <CampoTexto control={control} name="contrasena_certificado" label="Contraseña del certificado" type="password" autoComplete="new-password" />
        <CampoSelect control={control} name="tax_regime" label="Régimen" opciones={REGIMENES} />
        <CampoSelect control={control} name="entorno" label="Entorno" opciones={ENTORNOS} />
        <CampoSelect
          control={control}
          name="plan"
          label="Plan de la API"
          className="sm:col-span-2"
          descripcion="Lo factura el proveedor de la API. Revise con él precios y límites vigentes."
          opciones={[
            { value: 'free', label: 'Gratis' },
            { value: 'pro', label: 'Profesional' },
            { value: 'business', label: 'Empresarial' },
          ]}
        />
        <CampoTexto control={control} name="client_id" label="client_id (guías, opcional)" autoComplete="off" />
        <CampoTexto control={control} name="client_secret" label="client_secret (guías, opcional)" type="password" autoComplete="new-password" />
        <Enviar pendiente={m.isPending}>Registrar</Enviar>
      </form>
    </Seccion>
  )
}

const recuperarSchema = z.object({ api_base_url: requerido, token: z.string().trim().length(64, 'El código tiene 64 caracteres.') })

function Recuperar({ i, onCredenciales }: { i: Integracion; onCredenciales: (c: Credenciales) => void }) {
  const aplicar = useAplicar(onCredenciales)
  const form = useForm<z.infer<typeof recuperarSchema>>({
    resolver: zodResolver(recuperarSchema),
    defaultValues: { api_base_url: i.api_base_url ?? URL_API, token: '' },
  })
  const onError = useErrorFormulario(form)
  const solicitar = useMutation({ mutationFn: empresaApi.solicitarRecuperacion, onSuccess: (r) => toast.success(r.message), onError })
  const verificar = useMutation({ mutationFn: empresaApi.verificarRecuperacion, onSuccess: aplicar, onError })

  return (
    <Seccion titulo="Recuperar credenciales" descripcion="La API envía un código al correo con el que se registró la empresa.">
      <form onSubmit={form.handleSubmit((v) => verificar.mutate(v))} noValidate className="grid gap-4">
        <CampoTexto control={form.control} name="api_base_url" label="URL de la API" />
        <Button
          type="button"
          variant="outline"
          className="justify-self-start"
          disabled={solicitar.isPending}
          onClick={async () => {
            if (await form.trigger('api_base_url')) solicitar.mutate(form.getValues('api_base_url'))
          }}
        >
          {solicitar.isPending && <Loader2Icon className="animate-spin" />}
          Enviar código al correo
        </Button>
        <CampoTexto control={form.control} name="token" label="Código recibido" autoComplete="off" />
        <Enviar pendiente={verificar.isPending}>Verificar código</Enviar>
      </form>
    </Seccion>
  )
}

const sunatSchema = z.object({ entorno: z.enum(['beta', 'production']), ...gre }).refine(parGre, errorGre)
type SunatValues = z.infer<typeof sunatSchema>

function DatosSunat({ i }: { i: Integracion }) {
  const aplicar = useAplicar()
  const [porConfirmar, setPorConfirmar] = useState<SunatValues | null>(null)
  const form = useForm<SunatValues>({ resolver: zodResolver(sunatSchema), defaultValues: { entorno: i.entorno, client_id: '', client_secret: '' } })
  const m = useMutation({
    mutationFn: empresaApi.sunat,
    onSuccess: (r) => {
      aplicar(r)
      form.reset({ entorno: r.data.entorno, client_id: '', client_secret: '' })
      toast.success('Datos SUNAT actualizados.')
    },
    onError: useErrorFormulario(form),
  })

  return (
    <Seccion titulo="Datos SUNAT">
      <form
        onSubmit={form.handleSubmit((v) => (v.entorno === 'production' && i.entorno !== 'production' ? setPorConfirmar(v) : m.mutate(v)))}
        noValidate
        className="grid gap-4 sm:grid-cols-2"
      >
        <CampoSelect control={form.control} name="entorno" label="Entorno" opciones={ENTORNOS} className="sm:col-span-2" />
        <CampoTexto control={form.control} name="client_id" label="client_id (guías)" autoComplete="off" placeholder={i.gre_configurado ? 'Configurado' : undefined} />
        <CampoTexto control={form.control} name="client_secret" label="client_secret (guías)" type="password" autoComplete="new-password" />
        <p className="text-muted-foreground text-sm sm:col-span-2">
          Deje vacías las credenciales de guías para no cambiarlas. La API solo permite indicar el usuario y la clave SOL al registrar la empresa; para
          cambiarlos después, contacte a su proveedor.
        </p>
        <Enviar pendiente={m.isPending}>Guardar</Enviar>
      </form>
      <ConfirmDialog
        abierto={porConfirmar !== null}
        onAbiertoChange={(v) => !v && setPorConfirmar(null)}
        titulo="¿Pasar a producción?"
        descripcion="Los comprobantes que emita desde ahora tendrán validez tributaria ante SUNAT."
        textoConfirmar="Pasar a producción"
        onConfirmar={async () => {
          if (porConfirmar) await m.mutateAsync(porConfirmar).catch(() => undefined)
        }}
      />
    </Seccion>
  )
}

const certificadoSchema = z.object({ certificado, contrasena_certificado: requerido })

function Certificado({ i }: { i: Integracion }) {
  const aplicar = useAplicar()
  const [version, setVersion] = useState(0)
  const form = useForm<z.infer<typeof certificadoSchema>>({ resolver: zodResolver(certificadoSchema), defaultValues: { contrasena_certificado: '' } })
  const m = useMutation({
    mutationFn: empresaApi.certificado,
    onSuccess: (r) => {
      aplicar(r)
      form.reset({ certificado: undefined, contrasena_certificado: '' })
      setVersion((v) => v + 1) // vacía el input de archivo
      toast.success('Certificado actualizado.')
    },
    onError: useErrorFormulario(form),
  })

  return (
    <Seccion titulo="Certificado digital" descripcion={i.cert_vence_at ? `Vence el ${i.cert_vence_at}.` : 'Se envía a la API; no se guarda en este sistema.'}>
      <form onSubmit={form.handleSubmit((v) => m.mutate(v))} noValidate className="grid gap-4">
        <CampoArchivo key={version} control={form.control} name="certificado" label="Archivo .pfx" accept=".pfx,.p12" />
        <CampoTexto control={form.control} name="contrasena_certificado" label="Contraseña" type="password" autoComplete="new-password" />
        <Enviar pendiente={m.isPending}>Subir certificado</Enviar>
      </form>
    </Seccion>
  )
}

const regimenSchema = z
  .object({
    tax_regime: z.enum(['general', 'rer', 'mype', 'rus']),
    nrus_categoria: z.enum(['', '1', '2']),
    igv_rate_override: z
      .string()
      .trim()
      .refine((v) => v === '' || (Number(v) >= 0 && Number(v) <= 18), 'Debe estar entre 0 y 18.'),
  })
  .refine((v) => v.tax_regime !== 'rus' || v.nrus_categoria !== '', { path: ['nrus_categoria'], message: 'Seleccione la categoría.' })

function Regimen({ i }: { i: Integracion }) {
  const aplicar = useAplicar()
  const form = useForm<z.infer<typeof regimenSchema>>({
    resolver: zodResolver(regimenSchema),
    defaultValues: { tax_regime: i.tax_regime, nrus_categoria: i.nrus_categoria ?? '', igv_rate_override: i.igv_rate_override?.toString() ?? '' },
  })
  const esRus = useWatch({ control: form.control, name: 'tax_regime' }) === 'rus'
  const m = useMutation({
    mutationFn: (v: z.infer<typeof regimenSchema>) =>
      empresaApi.regimen({
        tax_regime: v.tax_regime,
        nrus_categoria: v.tax_regime === 'rus' ? v.nrus_categoria : null,
        igv_rate_override: v.tax_regime !== 'rus' && v.igv_rate_override !== '' ? Number(v.igv_rate_override) : null,
      }),
    onSuccess: (r) => {
      aplicar(r)
      toast.success('Régimen actualizado.')
    },
    onError: useErrorFormulario(form),
  })

  return (
    <Seccion
      titulo="Régimen tributario"
      descripcion={i.tasa_igv_vigente === null ? 'Determina el IGV y los comprobantes que puede emitir.' : `Tasa de IGV vigente según la API: ${i.tasa_igv_vigente}%.`}
    >
      <form onSubmit={form.handleSubmit((v) => m.mutate(v))} noValidate className="grid gap-4 sm:grid-cols-2">
        <CampoSelect control={form.control} name="tax_regime" label="Régimen" opciones={REGIMENES} />
        {esRus ? (
          <CampoSelect
            control={form.control}
            name="nrus_categoria"
            label="Categoría"
            opciones={[
              { value: '1', label: 'Categoría 1' },
              { value: '2', label: 'Categoría 2' },
            ]}
          />
        ) : (
          <CampoTexto
            control={form.control}
            name="igv_rate_override"
            label="Tasa de IGV especial (%)"
            inputMode="decimal"
            descripcion="Solo para casos especiales, como la tasa reducida de restaurantes y hoteles. Vacío = tasa del régimen."
          />
        )}
        {esRus && (
          <Alert className="sm:col-span-2">
            <AlertTitle>El Nuevo RUS solo emite boletas</AlertTitle>
            <AlertDescription>No podrá emitir facturas ni notas.</AlertDescription>
          </Alert>
        )}
        <Enviar pendiente={m.isPending}>Guardar régimen</Enviar>
      </form>
    </Seccion>
  )
}

const CONTADORES: Record<string, string> = {
  documents_month: 'Comprobantes del mes',
  sucursales: 'Sucursales',
  team_members: 'Usuarios en la API',
  productos: 'Productos en la API',
}

const ESTADOS_SUSCRIPCION: Record<string, string> = { active: 'Activa', trialing: 'En prueba', canceled: 'Cancelada', past_due: 'Pago pendiente' }

/** Lo que la API cobra a esta empresa. Cambiar de plan o pagar se hace con el proveedor de la API. */
function PlanApi() {
  const q = useQuery({ queryKey: empresaKeys.suscripcion, queryFn: empresaApi.suscripcion, staleTime: 60_000 })
  if (q.isPending) return <Skeleton className="h-48" />
  if (q.error)
    return (
      <Alert variant="destructive">
        <AlertDescription>{mensajeError(q.error)}</AlertDescription>
      </Alert>
    )
  const { suscripcion: s, uso, pagos } = q.data
  const contadores = Object.entries(uso?.usage ?? {}).filter(([k]) => k in CONTADORES)

  return (
    <div className="grid items-start gap-4 lg:grid-cols-2">
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2">
            Plan {s?.plan?.nombre ?? '—'}
            {s?.estado && <Badge variant={s.estado === 'active' ? 'secondary' : 'outline'}>{ESTADOS_SUSCRIPCION[s.estado] ?? s.estado}</Badge>}
          </CardTitle>
          <CardDescription>
            {s?.ciclo_facturacion === 'yearly' ? 'Anual' : 'Mensual'}
            {s?.fin_periodo_actual && ` · periodo hasta el ${formatFecha(s.fin_periodo_actual)}`}
            {s?.fin_prueba && ` · prueba hasta el ${formatFecha(s.fin_prueba)}`}
            {s?.cancelado_en && ` · cancelado el ${formatFecha(s.cancelado_en)}`}
          </CardDescription>
        </CardHeader>
        <CardContent className="grid gap-3 text-sm">
          <dl className="grid grid-cols-[1fr_auto] gap-y-2">
            {contadores.map(([k, c]) => {
              const excedido = !c.unlimited && c.limit !== undefined && c.current !== undefined && c.current >= c.limit
              return (
                <div key={k} className="contents">
                  <dt>{CONTADORES[k]}</dt>
                  <dd className={excedido ? 'text-destructive font-medium tabular-nums' : 'tabular-nums'}>
                    {c.current !== undefined ? `${c.current} de ` : c.unlimited ? '' : 'hasta '}
                    {c.unlimited ? 'ilimitado' : (c.limit ?? '—')}
                  </dd>
                </div>
              )
            })}
          </dl>
          {contadores.some(([, c]) => !c.unlimited && c.current !== undefined && c.limit !== undefined && c.current >= c.limit) && (
            <Alert>
              <AlertDescription>Llegó al límite de su plan en la API. Para ampliarlo, contacte a su proveedor de la API de facturación.</AlertDescription>
            </Alert>
          )}
          {uso?.next_upgrade && (
            <p className="text-muted-foreground">
              Siguiente plan: {uso.next_upgrade.slug} (precio {uso.next_upgrade.price} al mes, en la moneda del proveedor). El cambio de plan y los pagos se gestionan con el proveedor de la API.
            </p>
          )}
        </CardContent>
      </Card>
      <Card>
        <CardHeader>
          <CardTitle>Pagos a la API</CardTitle>
          <CardDescription>Historial que informa la API.</CardDescription>
        </CardHeader>
        <CardContent>
          <Pagos pagos={pagos} />
        </CardContent>
      </Card>
    </div>
  )
}

/** El formato de cada pago no está documentado: se muestran los campos habituales si vienen. */
function Pagos({ pagos }: { pagos: SuscripcionApi['pagos'] }) {
  if (pagos === null) return <p className="text-muted-foreground text-sm">La API no respondió el historial. Intente más tarde.</p>
  if (pagos.length === 0) return <p className="text-muted-foreground text-sm">Sin pagos registrados.</p>
  const campo = (p: Record<string, unknown>, ...claves: string[]) => claves.map((k) => p[k]).find((v) => v !== undefined && v !== null)
  return (
    <Table>
      <TableHeader>
        <TableRow>
          <TableHead>Fecha</TableHead>
          <TableHead>Estado</TableHead>
          <TableHead className="text-right">Monto</TableHead>
        </TableRow>
      </TableHeader>
      <TableBody>
        {pagos.map((p, n) => {
          const fecha = campo(p, 'fecha', 'pagado_en', 'creado_en', 'created_at')
          const monto = campo(p, 'monto', 'importe', 'amount', 'total')
          return (
            <TableRow key={n}>
              <TableCell>{typeof fecha === 'string' ? formatFecha(fecha) : '—'}</TableCell>
              <TableCell>{String(campo(p, 'estado', 'status') ?? '—')}</TableCell>
              <TableCell className="text-right tabular-nums">{typeof monto === 'number' || typeof monto === 'string' ? `${String(campo(p, 'moneda', 'currency') ?? '')} ${Number(monto).toFixed(2)}`.trim() : '—'}</TableCell>
            </TableRow>
          )
        })}
      </TableBody>
    </Table>
  )
}

function CredencialesDialog({ credenciales, onCerrar }: { credenciales: Credenciales | null; onCerrar: () => void }) {
  return (
    <Dialog open={credenciales !== null} onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Guarde sus credenciales</DialogTitle>
          <DialogDescription>Ya quedaron configuradas en el sistema. El secret no se volverá a mostrar: guarde una copia en un lugar seguro.</DialogDescription>
        </DialogHeader>
        <dl className="bg-muted grid gap-3 rounded-lg p-3 text-sm">
          <div>
            <dt className="text-muted-foreground">API key</dt>
            <dd className="font-mono break-all">{credenciales?.api_key}</dd>
          </div>
          <div>
            <dt className="text-muted-foreground">API secret</dt>
            <dd className="font-mono break-all">{credenciales?.api_secret}</dd>
          </div>
        </dl>
        <DialogFooter>
          <Button onClick={onCerrar}>Ya las guardé</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
