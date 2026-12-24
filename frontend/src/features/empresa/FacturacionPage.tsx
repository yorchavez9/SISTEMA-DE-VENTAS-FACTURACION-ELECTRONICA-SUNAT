import { useEffect, useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { useForm, useWatch, type FieldValues, type UseFormReturn } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import {
  CheckCircle2Icon,
  CheckIcon,
  ChevronDownIcon,
  CircleIcon,
  CopyIcon,
  DownloadIcon,
  KeyRoundIcon,
  Loader2Icon,
  PlugZapIcon,
  RefreshCwIcon,
} from 'lucide-react'
import { empresaApi, empresaKeys, type Credenciales, type Empresa, type Integracion, type IntegracionRespuesta, type SuscripcionApi } from './api'
import { Carga, Estado, Requisito, Seccion } from '@/features/configuracion/ajustes'
import { CampoUbigeo } from '@/components/shared/CampoUbigeo'
import { CampoArchivo, CampoOpciones, CampoSecreto, CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatFecha, formatFechaHora } from '@/lib/format'
import { useSesion } from '@/features/auth/sesion-context'
import { guardarArchivo } from '@/features/ventas/api'

/** URL de la colección de la API; cada cliente puede cambiarla. */
const URL_API = 'https://sunat.kodevo.es/api/v1'

const requerido = z.string().trim().min(1, 'Campo obligatorio.')
const certificado = z.custom<File>((v) => v instanceof File, 'Seleccione el certificado.')
const gre = { client_id: z.string().trim(), client_secret: z.string().trim() }
const parGre = (v: { client_id: string; client_secret: string }) => !!v.client_id === !!v.client_secret
const errorGre = { path: ['client_secret'], message: 'Ingrese el ID y el secreto juntos.' }

const REGIMENES = [
  { value: 'general', label: 'Régimen General' },
  { value: 'mype', label: 'Régimen MYPE Tributario' },
  { value: 'rer', label: 'Régimen Especial (RER)' },
  { value: 'rus', label: 'Nuevo RUS' },
]
const ENTORNOS = [
  { value: 'beta', label: 'Pruebas (beta)', descripcion: 'Sin valor tributario.' },
  { value: 'production', label: 'Producción', descripcion: 'Con validez ante SUNAT.' },
]

/* ---------------- Datos compartidos ---------------- */

function useIntegracion() {
  return useQuery({ queryKey: empresaKeys.integracion, queryFn: empresaApi.integracion })
}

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

function Enviar({ pendiente, children }: { pendiente: boolean; children: ReactNode }) {
  return (
    <div className="flex justify-end @md:col-span-2">
      <Button type="submit" disabled={pendiente}>
        {pendiente && <Loader2Icon className="animate-spin" />}
        {children}
      </Button>
    </div>
  )
}

/** Subtítulo dentro de un formulario largo. */
function Grupo({ titulo, descripcion, children }: { titulo: string; descripcion?: string; children: ReactNode }) {
  return (
    <fieldset className="grid gap-4 @md:col-span-2 @md:grid-cols-2">
      <legend className="mb-1 grid gap-0.5 @md:col-span-2">
        <span className="text-muted-foreground text-xs font-medium tracking-wide uppercase">{titulo}</span>
        {descripcion && <span className="text-muted-foreground text-xs">{descripcion}</span>}
      </legend>
      {children}
    </fieldset>
  )
}

/** La URL de la API casi nunca cambia: queda plegada como opción avanzada. */
function Avanzado({ children }: { children: ReactNode }) {
  return (
    <Collapsible className="@md:col-span-2">
      <CollapsibleTrigger className="focus-ring text-muted-foreground hover:text-foreground group flex items-center gap-1 rounded-md text-xs font-medium transition-colors">
        <ChevronDownIcon className="size-3.5 transition-transform group-data-[state=open]:rotate-180" />
        Opciones avanzadas
      </CollapsibleTrigger>
      <CollapsibleContent className="data-[state=open]:animate-collapsible-down data-[state=closed]:animate-collapsible-up overflow-hidden">
        <div className="pt-3">{children}</div>
      </CollapsibleContent>
    </Collapsible>
  )
}

/** Secciones que necesitan la API conectada. */
function RequiereConexion({ i, children }: { i: Integracion; children: ReactNode }) {
  if (i.estado === 'verificada') return <>{children}</>
  return (
    <Requisito
      icono={PlugZapIcon}
      titulo="Primero conecte la API de facturación"
      descripcion="Se habilita al verificar la conexión."
      enlace={{ texto: 'Ir a Conexión', ruta: '/configuracion/facturacion' }}
    />
  )
}

/* ---------------- Conexión ---------------- */

export function FacturacionPage() {
  const integracion = useIntegracion()
  const empresa = useQuery({ queryKey: empresaKeys.empresa, queryFn: empresaApi.obtener })
  const [credenciales, setCredenciales] = useState<Credenciales | null>(null)
  const datos = integracion.data && empresa.data ? { i: integracion.data, e: empresa.data } : undefined

  return (
    <>
      <PageHeader titulo="Conexión" />
      <Carga q={{ data: datos, error: integracion.error ?? empresa.error, isPending: integracion.isPending || empresa.isPending }}>
        {({ i, e }) => (
          <>
            <EstadoConexion i={i} onCredenciales={setCredenciales} />
            <Seccion
              titulo={i.estado === 'verificada' ? 'Credenciales' : 'Conectar'}
              descripcion={i.estado === 'verificada' ? 'Para reemplazar las actuales.' : undefined}
            >
              {i.estado === 'verificada' ? <Conectar i={i} /> : <Metodos i={i} empresa={e} onCredenciales={setCredenciales} />}
            </Seccion>
            {i.estado === 'verificada' && <Webhook />}
          </>
        )}
      </Carga>
      <CredencialesDialog credenciales={credenciales} onCerrar={() => setCredenciales(null)} />
    </>
  )
}

function EstadoConexion({ i, onCredenciales }: { i: Integracion; onCredenciales: (c: Credenciales) => void }) {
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
    {
      ok: i.estado === 'verificada',
      texto: 'API conectada',
      detalle: i.verificada_at ? `Verificada el ${formatFechaHora(i.verificada_at)}` : 'Aún sin verificar',
    },
    {
      ok: i.certificado_configurado,
      texto: 'Certificado digital',
      detalle: i.cert_vence_at ? `Vence el ${i.cert_vence_at}` : 'Se carga en SUNAT y certificado',
    },
    { ok: i.gre_configurado, texto: 'Credenciales de guías de remisión', detalle: 'Opcional, solo si emite guías' },
  ]

  return (
    <Seccion
      titulo="Estado"
      acciones={
        i.api_key && (
          <>
            <Button variant="outline" size="sm" onClick={() => probar.mutate()} disabled={probar.isPending}>
              {probar.isPending ? <Loader2Icon className="animate-spin" /> : <PlugZapIcon />}
              Probar conexión
            </Button>
            {i.estado === 'verificada' && (
              <Button variant="ghost" size="sm" onClick={() => setConfirmar(true)}>
                <RefreshCwIcon />
                Regenerar credenciales
              </Button>
            )}
          </>
        )
      }
    >
      <div className="panel grid gap-4 rounded-xl p-4">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <Estado activo={i.estado === 'verificada'} si="Conectada" no={i.estado === 'error' ? 'Con error' : 'Sin configurar'} />
          <Badge variant={i.entorno === 'production' ? 'default' : 'secondary'}>{i.entorno === 'production' ? 'Producción' : 'Pruebas (beta)'}</Badge>
        </div>
        <ul className="grid gap-3">
          {pasos.map((p) => (
            <li key={p.texto} className="flex items-start gap-3">
              {p.ok ? (
                <CheckCircle2Icon className="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
              ) : (
                <CircleIcon className="text-muted-foreground mt-0.5 size-4 shrink-0" />
              )}
              <span className="grid">
                <span className="text-sm font-medium">{p.texto}</span>
                <span className="text-muted-foreground text-xs">{p.detalle}</span>
              </span>
            </li>
          ))}
        </ul>
        {i.estado === 'verificada' && (
          <Link to="/configuracion/sucursales" className="text-primary w-fit text-sm underline-offset-4 hover:underline">
            Revisar sucursales y series
          </Link>
        )}
      </div>
      {i.ultimo_error && (
        <Alert variant="destructive">
          <AlertTitle>Último error</AlertTitle>
          <AlertDescription>{i.ultimo_error}</AlertDescription>
        </Alert>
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
    </Seccion>
  )
}

function Metodos({ i, empresa, onCredenciales }: { i: Integracion; empresa: Empresa; onCredenciales: (c: Credenciales) => void }) {
  return (
    <Tabs defaultValue="existentes" className="gap-4">
      <TabsList className="h-auto max-w-full flex-wrap justify-start">
        <TabsTrigger value="existentes">Ya tengo credenciales</TabsTrigger>
        <TabsTrigger value="registro">Registrar mi empresa</TabsTrigger>
        <TabsTrigger value="recuperar">Recuperar credenciales</TabsTrigger>
      </TabsList>
      <TabsContent value="existentes">
        <Conectar i={i} />
      </TabsContent>
      <TabsContent value="registro">
        <Registrar i={i} empresa={empresa} onCredenciales={onCredenciales} />
      </TabsContent>
      <TabsContent value="recuperar">
        <Recuperar i={i} onCredenciales={onCredenciales} />
      </TabsContent>
    </Tabs>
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
    <form onSubmit={form.handleSubmit((v) => m.mutate(v))} noValidate className="grid gap-4 @md:grid-cols-2">
      <CampoTexto control={form.control} name="api_key" label="API key" autoComplete="off" spellCheck={false} placeholder={i.api_key ?? undefined} />
      <CampoSecreto control={form.control} name="api_secret" label="API secret" />
      <p className="text-muted-foreground text-xs @md:col-span-2">Deben pertenecer al RUC de esta empresa. Se guardan cifradas.</p>
      <Avanzado>
        <CampoTexto control={form.control} name="api_base_url" label="URL de la API" />
      </Avanzado>
      <Enviar pendiente={m.isPending}>Verificar y guardar</Enviar>
    </form>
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
    <form onSubmit={form.handleSubmit((v) => m.mutate(v))} noValidate className="grid gap-7 @md:grid-cols-2">
      <p className="text-muted-foreground text-sm @md:col-span-2">La clave SOL y el certificado no se guardan en este sistema.</p>
      <Grupo titulo="Dirección fiscal">
        <CampoTexto control={control} name="direccion" label="Dirección" className="@md:col-span-2" />
        <CampoUbigeo
          control={control}
          name="ubigeo"
          className="@md:col-span-2"
          alElegir={(n) => {
            form.setValue('departamento', n.departamento, { shouldDirty: true })
            form.setValue('provincia', n.provincia, { shouldDirty: true })
            form.setValue('distrito', n.distrito, { shouldDirty: true })
          }}
        />
        <CampoTexto control={control} name="distrito" label="Distrito" />
        <CampoTexto control={control} name="provincia" label="Provincia" />
        <CampoTexto control={control} name="departamento" label="Departamento" />
      </Grupo>
      <Grupo titulo="Acceso a SUNAT" descripcion="Usuario secundario.">
        <CampoTexto control={control} name="sol_user" label="Usuario SOL" autoComplete="off" spellCheck={false} />
        <CampoSecreto control={control} name="sol_pass" label="Clave SOL" />
      </Grupo>
      <Grupo titulo="Certificado digital">
        <CampoArchivo control={control} name="certificado" label="Archivo (.pfx o .p12)" accept=".pfx,.p12" />
        <CampoSecreto control={control} name="contrasena_certificado" label="Contraseña del certificado" />
      </Grupo>
      <Grupo titulo="Emisión">
        <CampoSelect control={control} name="tax_regime" label="Régimen tributario" opciones={REGIMENES} />
        <CampoSelect control={control} name="entorno" label="Entorno" opciones={ENTORNOS} />
        <CampoSelect
          control={control}
          name="plan"
          label="Plan de la API"
          className="@md:col-span-2"
          opciones={[
            { value: 'free', label: 'Gratis' },
            { value: 'pro', label: 'Profesional' },
            { value: 'business', label: 'Empresarial' },
          ]}
        />
      </Grupo>
      <Grupo titulo="Guías de remisión (opcional)">
        <CampoTexto control={control} name="client_id" label="ID de cliente (client_id)" autoComplete="off" spellCheck={false} />
        <CampoSecreto control={control} name="client_secret" label="Secreto (client_secret)" />
      </Grupo>
      <Avanzado>
        <CampoTexto control={control} name="api_base_url" label="URL de la API" />
      </Avanzado>
      <Enviar pendiente={m.isPending}>Registrar empresa</Enviar>
    </form>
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
    <form onSubmit={form.handleSubmit((v) => verificar.mutate(v))} noValidate className="grid gap-5">
      <ol className="grid gap-5">
        <li className="grid gap-2">
          <span className="text-sm font-medium">1. Pida un código</span>
          <span className="text-muted-foreground text-xs">Llega al correo de registro.</span>
          <Button
            type="button"
            variant="outline"
            className="w-fit"
            disabled={solicitar.isPending}
            onClick={async () => {
              if (await form.trigger('api_base_url')) solicitar.mutate(form.getValues('api_base_url'))
            }}
          >
            {solicitar.isPending ? <Loader2Icon className="animate-spin" /> : <KeyRoundIcon />}
            Enviar código al correo
          </Button>
        </li>
        <li className="grid gap-2">
          <span className="text-sm font-medium">2. Ingréselo aquí</span>
          <CampoTexto control={form.control} name="token" label="Código recibido" autoComplete="one-time-code" spellCheck={false} />
        </li>
      </ol>
      <Avanzado>
        <CampoTexto control={form.control} name="api_base_url" label="URL de la API" />
      </Avanzado>
      <Enviar pendiente={verificar.isPending}>Verificar código</Enviar>
    </form>
  )
}

function CredencialesDialog({ credenciales, onCerrar }: { credenciales: Credenciales | null; onCerrar: () => void }) {
  const { sesion } = useSesion()
  const empresa = sesion?.empresa_activa
  const [copiado, setCopiado] = useState<string | null>(null)

  const copiar = async (que: string, texto: string) => {
    try {
      await navigator.clipboard.writeText(texto)
      setCopiado(que)
      setTimeout(() => setCopiado((c) => (c === que ? null : c)), 2000)
    } catch {
      toast.error('No se pudo copiar: seleccione el texto y cópielo a mano.')
    }
  }
  // Se arma al descargar: lleva la hora de la descarga.
  const descargar = () => {
    if (!credenciales) return
    const texto = [
      'Credenciales de la API de facturación',
      ...(empresa ? [`Empresa: ${empresa.razon_social} (RUC ${empresa.ruc})`] : []),
      `Descargado: ${formatFechaHora(new Date().toISOString())}`,
      '',
      `API key: ${credenciales.api_key}`,
      `API secret: ${credenciales.api_secret}`,
      '',
      'El secret no se vuelve a mostrar. Guarde este archivo en un lugar seguro y no lo comparta.',
      '',
    ].join('\r\n')
    guardarArchivo(new Blob([texto], { type: 'text/plain;charset=utf-8' }), `credenciales-api${empresa ? `-${empresa.ruc}` : ''}.txt`)
  }

  const fila = (que: string, etiqueta: string, valor: string | undefined) => (
    <div className="grid gap-1">
      <dt className="text-muted-foreground">{etiqueta}</dt>
      <dd className="flex items-start gap-2">
        <span className="min-w-0 flex-1 font-mono break-all">{valor}</span>
        <Button type="button" variant="ghost" size="icon-sm" aria-label={`Copiar ${etiqueta}`} onClick={() => valor && copiar(que, valor)}>
          {copiado === que ? <CheckIcon className="text-primary" /> : <CopyIcon />}
        </Button>
      </dd>
    </div>
  )

  return (
    <Dialog open={credenciales !== null} onOpenChange={(v) => !v && onCerrar()}>
      {/* El secret no se vuelve a mostrar: no se cierra por un clic fuera. */}
      <DialogContent onInteractOutside={(e) => e.preventDefault()}>
        <DialogHeader>
          <DialogTitle>Guarde sus credenciales</DialogTitle>
          <DialogDescription>Ya quedaron configuradas en el sistema. El secret no se volverá a mostrar: guarde una copia en un lugar seguro.</DialogDescription>
        </DialogHeader>
        <dl className="panel grid gap-3 rounded-lg p-3 text-sm">
          {fila('key', 'API key', credenciales?.api_key)}
          {fila('secret', 'API secret', credenciales?.api_secret)}
        </dl>
        <DialogFooter className="gap-2">
          <Button variant="outline" onClick={() => credenciales && copiar('ambas', `API key: ${credenciales.api_key}\nAPI secret: ${credenciales.api_secret}`)}>
            {copiado === 'ambas' ? <CheckIcon /> : <CopyIcon />}
            Copiar ambas
          </Button>
          <Button variant="outline" onClick={descargar}>
            <DownloadIcon />
            Descargar .txt
          </Button>
          <Button onClick={onCerrar}>Ya las guardé</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/* ---------------- SUNAT y certificado ---------------- */

export function SunatPage() {
  return (
    <>
      <PageHeader titulo="SUNAT y certificado" />
      <Carga q={useIntegracion()}>
        {(i) => (
          <RequiereConexion i={i}>
            <Entorno i={i} />
            <UsuarioSol i={i} />
            <Certificado i={i} />
            <Guias i={i} />
          </RequiereConexion>
        )}
      </Carga>
    </>
  )
}

const entornoSchema = z.object({ entorno: z.enum(['beta', 'production']) })

function Entorno({ i }: { i: Integracion }) {
  const aplicar = useAplicar()
  const [porConfirmar, setPorConfirmar] = useState(false)
  const form = useForm<z.infer<typeof entornoSchema>>({ resolver: zodResolver(entornoSchema), defaultValues: { entorno: i.entorno } })
  const m = useMutation({
    mutationFn: (entorno: 'beta' | 'production') => empresaApi.sunat({ entorno, client_id: '', client_secret: '' }),
    onSuccess: (r) => {
      aplicar(r)
      form.reset({ entorno: r.data.entorno })
      toast.success(r.data.entorno === 'production' ? 'Ahora emite en producción.' : 'Ahora emite en pruebas.')
    },
    onError: (e) => {
      form.reset({ entorno: i.entorno })
      toast.error(mensajeError(e))
    },
  })

  return (
    <Seccion titulo="Entorno de emisión">
      <CampoOpciones
        control={form.control}
        name="entorno"
        label="Emitir en"
        disabled={m.isPending}
        opciones={ENTORNOS}
        alElegir={(v) => {
          if (v === i.entorno) return
          if (v === 'production') setPorConfirmar(true)
          else m.mutate('beta')
          return false
        }}
      />
      <ConfirmDialog
        abierto={porConfirmar}
        onAbiertoChange={setPorConfirmar}
        titulo="¿Pasar a producción?"
        descripcion="Los comprobantes que emita desde ahora tendrán validez tributaria ante SUNAT."
        textoConfirmar="Pasar a producción"
        onConfirmar={async () => {
          await m.mutateAsync('production').catch(() => undefined)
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
    <Seccion titulo="Certificado digital" descripcion="No se guarda en este sistema.">
      <div className="panel flex flex-wrap items-center justify-between gap-2 rounded-xl px-4 py-3">
        <span className="text-sm">{i.cert_vence_at ? `Vence el ${i.cert_vence_at}` : 'Sin certificado cargado desde aquí'}</span>
        <Estado activo={i.certificado_configurado} si="Cargado" no="Pendiente" />
      </div>
      <form onSubmit={form.handleSubmit((v) => m.mutate(v))} noValidate className="grid gap-4 @md:grid-cols-2">
        <CampoArchivo
          key={version}
          control={form.control}
          name="certificado"
          label={i.certificado_configurado ? 'Reemplazar por (.pfx o .p12)' : 'Archivo (.pfx o .p12)'}
          accept=".pfx,.p12"
        />
        <CampoSecreto control={form.control} name="contrasena_certificado" label="Contraseña del certificado" />
        <Enviar pendiente={m.isPending}>Subir certificado</Enviar>
      </form>
    </Seccion>
  )
}

/** Lo que la API tiene hoy (usuario SOL, webhook): el sistema no lo guarda. */
function usePerfilApi() {
  return useQuery({ queryKey: empresaKeys.perfilApi, queryFn: empresaApi.perfilApi, staleTime: 30_000, retry: false })
}

const solSchema = z.object({ sol_user: requerido.max(50), sol_pass: z.string().max(50) })

/** Usuario secundario SOL con el que la API envía a SUNAT. Usuario y clave van solo a la API. */
function UsuarioSol({ i }: { i: Integracion }) {
  const aplicar = useAplicar()
  const queryClient = useQueryClient()
  const perfil = usePerfilApi()
  const form = useForm<z.infer<typeof solSchema>>({ resolver: zodResolver(solSchema), defaultValues: { sol_user: '', sol_pass: '' } })
  const actual = perfil.data?.sol_user ?? null
  useEffect(() => {
    if (actual && !form.formState.isDirty) form.reset({ sol_user: actual, sol_pass: '' })
  }, [actual, form])
  const m = useMutation({
    mutationFn: (v: z.infer<typeof solSchema>) => empresaApi.sol({ sol_user: v.sol_user, sol_pass: v.sol_pass || null }),
    onSuccess: (r, v) => {
      aplicar(r)
      queryClient.invalidateQueries({ queryKey: empresaKeys.perfilApi })
      form.reset({ sol_user: v.sol_user, sol_pass: '' })
      toast.success('Usuario secundario SOL actualizado.')
    },
    onError: useErrorFormulario(form),
  })
  const conClave = perfil.data?.tiene_sol_pass ?? i.sol_configurado

  return (
    <Seccion
      titulo="Usuario secundario SOL"
      descripcion="El que creó en SUNAT Operaciones en Línea para emitir. La API lo usa para enviar a SUNAT; aquí no se guarda."
    >
      <div className="panel flex flex-wrap items-center justify-between gap-2 rounded-xl px-4 py-3">
        <span className="text-sm">
          {perfil.isPending
            ? 'Consultando la API…'
            : perfil.error
              ? 'No se pudo leer el usuario actual de la API.'
              : actual
                ? `Usuario actual: ${actual}`
                : 'Sin usuario'}
        </span>
        <Estado activo={conClave} si="Clave cargada" no="Sin clave" />
      </div>
      <form onSubmit={form.handleSubmit((v) => m.mutate(v))} noValidate className="grid gap-4 @md:grid-cols-2">
        <CampoTexto
          control={form.control}
          name="sol_user"
          label="Usuario SOL"
          autoComplete="off"
          spellCheck={false}
          descripcion="Solo el usuario, sin el RUC delante."
        />
        <CampoSecreto control={form.control} name="sol_pass" label="Clave SOL" placeholder={conClave ? 'Déjela vacía para conservar la actual' : undefined} />
        <Enviar pendiente={m.isPending}>Guardar en la API</Enviar>
      </form>
    </Seccion>
  )
}

const webhookSchema = z.object({ url_webhook: z.url({ protocol: /^https?$/, error: 'Ingrese una URL válida (https://…).' }).max(500) })

/** URL a la que la API avisa cada cambio de estado de los comprobantes. */
function Webhook() {
  const aplicar = useAplicar()
  const queryClient = useQueryClient()
  const perfil = usePerfilApi()
  const form = useForm<z.infer<typeof webhookSchema>>({ resolver: zodResolver(webhookSchema), defaultValues: { url_webhook: '' } })
  const actual = perfil.data?.webhook_url ?? null
  useEffect(() => {
    if (actual && !form.formState.isDirty) form.reset({ url_webhook: actual })
  }, [actual, form])
  const m = useMutation({
    mutationFn: (v: z.infer<typeof webhookSchema>) => empresaApi.webhook(v.url_webhook),
    onSuccess: (r, v) => {
      aplicar(r)
      queryClient.invalidateQueries({ queryKey: empresaKeys.perfilApi })
      form.reset(v)
      toast.success('Webhook actualizado en la API.')
    },
    onError: useErrorFormulario(form),
  })

  return (
    <Seccion titulo="Webhook" descripcion="Opcional. La API avisa a esta URL cada vez que cambia el estado de un comprobante en SUNAT.">
      <div className="panel flex flex-wrap items-center justify-between gap-2 rounded-xl px-4 py-3">
        <span className="min-w-0 truncate text-sm">{perfil.isPending ? 'Consultando la API…' : (actual ?? 'Sin webhook')}</span>
        <Estado activo={!!actual} si="Configurado" no="Sin configurar" />
      </div>
      <form onSubmit={form.handleSubmit((v) => m.mutate(v))} noValidate className="grid gap-4">
        <CampoTexto control={form.control} name="url_webhook" label="URL" type="url" inputMode="url" placeholder="https://su-sistema.pe/webhook-sunat" />
        <Enviar pendiente={m.isPending}>Guardar en la API</Enviar>
      </form>
    </Seccion>
  )
}

const guiasSchema = z
  .object(gre)
  .refine(parGre, errorGre)
  .refine((v) => !!v.client_id, { path: ['client_id'], message: 'Ingrese el ID de cliente.' })

function Guias({ i }: { i: Integracion }) {
  const aplicar = useAplicar()
  const form = useForm<z.infer<typeof guiasSchema>>({ resolver: zodResolver(guiasSchema), defaultValues: { client_id: '', client_secret: '' } })
  const m = useMutation({
    mutationFn: (v: z.infer<typeof guiasSchema>) => empresaApi.sunat({ entorno: i.entorno, ...v }),
    onSuccess: (r) => {
      aplicar(r)
      form.reset({ client_id: '', client_secret: '' })
      toast.success('Credenciales de guías actualizadas.')
    },
    onError: useErrorFormulario(form),
  })

  return (
    <Seccion titulo="Guías de remisión" descripcion="Solo si emite guías.">
      <div className="panel flex flex-wrap items-center justify-between gap-2 rounded-xl px-4 py-3">
        <span className="text-sm">Credenciales GRE</span>
        <Estado activo={i.gre_configurado} si="Configuradas" no="Sin configurar" />
      </div>
      <form onSubmit={form.handleSubmit((v) => m.mutate(v))} noValidate className="grid gap-4 @md:grid-cols-2">
        <CampoTexto
          control={form.control}
          name="client_id"
          label="ID de cliente (client_id)"
          autoComplete="off"
          spellCheck={false}
          placeholder={i.gre_configurado ? 'Configurado · escriba uno nuevo para cambiarlo' : undefined}
        />
        <CampoSecreto control={form.control} name="client_secret" label="Secreto (client_secret)" />
        <Enviar pendiente={m.isPending}>{i.gre_configurado ? 'Reemplazar' : 'Guardar'}</Enviar>
      </form>
    </Seccion>
  )
}

/* ---------------- Régimen tributario ---------------- */

export function RegimenPage() {
  return (
    <>
      <PageHeader titulo="Régimen tributario" />
      <Carga q={useIntegracion()}>
        {(i) => (
          <RequiereConexion i={i}>
            <Regimen key={`${i.tax_regime}-${i.nrus_categoria}-${i.igv_rate_override}`} i={i} />
          </RequiereConexion>
        )}
      </Carga>
    </>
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
    <form onSubmit={form.handleSubmit((v) => m.mutate(v))} noValidate>
      <Seccion titulo="Régimen" descripcion={i.tasa_igv_vigente === null ? undefined : `IGV vigente: ${i.tasa_igv_vigente}%`}>
        <div className="grid gap-4 @md:grid-cols-2">
          <CampoSelect control={form.control} name="tax_regime" label="Régimen" opciones={REGIMENES} />
          {esRus && (
            <CampoSelect
              control={form.control}
              name="nrus_categoria"
              label="Categoría"
              opciones={[
                { value: '1', label: 'Categoría 1' },
                { value: '2', label: 'Categoría 2' },
              ]}
            />
          )}
        </div>
        {esRus && (
          <Alert>
            <AlertTitle>El Nuevo RUS solo emite boletas</AlertTitle>
            <AlertDescription>No podrá emitir facturas ni notas.</AlertDescription>
          </Alert>
        )}
      </Seccion>
      {!esRus && (
        <Seccion titulo="Tasa especial de IGV" descripcion="Vacía: usa la del régimen.">
          <CampoTexto control={form.control} name="igv_rate_override" label="Tasa de IGV (%)" inputMode="decimal" placeholder="Tasa del régimen" />
        </Seccion>
      )}
      <div className="flex justify-end pt-2">
        <Button type="submit" disabled={m.isPending || !form.formState.isDirty}>
          {m.isPending && <Loader2Icon className="animate-spin" />}
          Guardar régimen
        </Button>
      </div>
    </form>
  )
}

/* ---------------- Plan de la API ---------------- */

const CONTADORES: Record<string, string> = {
  documents_month: 'Comprobantes del mes',
  sucursales: 'Sucursales',
  team_members: 'Usuarios en la API',
  productos: 'Productos en la API',
}

const ESTADOS_SUSCRIPCION: Record<string, string> = { active: 'Activa', trialing: 'En prueba', canceled: 'Cancelada', past_due: 'Pago pendiente' }

export function PlanApiPage() {
  return (
    <>
      <PageHeader titulo="Plan de la API" />
      <Carga q={useIntegracion()}>
        {(i) => (
          <RequiereConexion i={i}>
            <PlanApi />
          </RequiereConexion>
        )}
      </Carga>
    </>
  )
}

function PlanApi() {
  const q = useQuery({ queryKey: empresaKeys.suscripcion, queryFn: empresaApi.suscripcion, staleTime: 60_000 })

  return (
    <Carga q={q}>
      {({ suscripcion: s, uso, pagos }) => {
        const contadores = Object.entries(uso?.usage ?? {}).filter(([k]) => k in CONTADORES)
        const lleno = contadores.some(([, c]) => !c.unlimited && c.current !== undefined && c.limit !== undefined && c.current >= c.limit)
        return (
          <>
            <Seccion
              titulo={`Plan ${s?.plan?.nombre ?? '-'}`}
              descripcion={[
                s?.ciclo_facturacion === 'yearly' ? 'Anual' : 'Mensual',
                s?.fin_periodo_actual && `periodo hasta el ${formatFecha(s.fin_periodo_actual)}`,
                s?.fin_prueba && `prueba hasta el ${formatFecha(s.fin_prueba)}`,
                s?.cancelado_en && `cancelado el ${formatFecha(s.cancelado_en)}`,
              ]
                .filter(Boolean)
                .join(' · ')}
              acciones={s?.estado && <Badge variant={s.estado === 'active' ? 'secondary' : 'outline'}>{ESTADOS_SUSCRIPCION[s.estado] ?? s.estado}</Badge>}
            >
              <div className="grid gap-3 @md:grid-cols-2">
                {contadores.map(([k, c]) => {
                  const excedido = !c.unlimited && c.limit !== undefined && c.current !== undefined && c.current >= c.limit
                  const pct = !c.unlimited && c.limit && c.current !== undefined ? Math.min((c.current / c.limit) * 100, 100) : null
                  return (
                    <div key={k} className="panel grid gap-2 rounded-xl p-4">
                      <span className="text-muted-foreground text-xs">{CONTADORES[k]}</span>
                      <span className={excedido ? 'text-destructive text-lg font-semibold tabular-nums' : 'text-lg font-semibold tabular-nums'}>
                        {c.current !== undefined ? `${c.current} de ` : c.unlimited ? '' : 'hasta '}
                        {c.unlimited ? 'ilimitado' : (c.limit ?? '-')}
                      </span>
                      {pct !== null && (
                        <div className="bg-muted h-1.5 overflow-hidden rounded-full">
                          <div className={excedido ? 'bg-destructive h-full rounded-full' : 'bg-primary h-full rounded-full'} style={{ width: `${pct}%` }} />
                        </div>
                      )}
                    </div>
                  )
                })}
              </div>
              {lleno && (
                <Alert>
                  <AlertDescription>Llegó al límite de su plan. Contacte a su proveedor de la API.</AlertDescription>
                </Alert>
              )}
              {uso?.next_upgrade && (
                <p className="text-muted-foreground text-sm">
                  Siguiente plan: {uso.next_upgrade.slug} (precio {uso.next_upgrade.price} al mes, en la moneda del proveedor).
                </p>
              )}
            </Seccion>
            <Seccion titulo="Pagos a la API">
              <Pagos pagos={pagos} />
            </Seccion>
          </>
        )
      }}
    </Carga>
  )
}

/** El formato de cada pago no está documentado: se muestran los campos habituales si vienen. */
function Pagos({ pagos }: { pagos: SuscripcionApi['pagos'] }) {
  if (pagos === null) return <p className="text-muted-foreground text-sm">La API no respondió el historial. Intente más tarde.</p>
  if (pagos.length === 0) return <p className="text-muted-foreground text-sm">Sin pagos registrados.</p>
  const campo = (p: Record<string, unknown>, ...claves: string[]) => claves.map((k) => p[k]).find((v) => v !== undefined && v !== null)
  const columnas: DataTableColumn<Record<string, unknown>>[] = [
    {
      id: 'fecha',
      header: 'Fecha',
      cell: ({ row }) => {
        const fecha = campo(row.original, 'fecha', 'pagado_en', 'creado_en', 'created_at')
        return typeof fecha === 'string' ? formatFecha(fecha) : '-'
      },
    },
    { id: 'estado', header: 'Estado', cell: ({ row }) => String(campo(row.original, 'estado', 'status') ?? '-') },
    {
      id: 'monto',
      header: 'Monto',
      alinear: 'derecha',
      cell: ({ row }) => {
        const monto = campo(row.original, 'monto', 'importe', 'amount', 'total')
        return (
          <span className="tabular-nums">
            {typeof monto === 'number' || typeof monto === 'string'
              ? `${String(campo(row.original, 'moneda', 'currency') ?? '')} ${Number(monto).toFixed(2)}`.trim()
              : '-'}
          </span>
        )
      },
    },
  ]
  return <DataTable datos={pagos} columns={columnas} />
}
