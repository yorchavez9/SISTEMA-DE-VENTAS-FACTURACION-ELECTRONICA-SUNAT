import { useForm, useWatch, Controller, type Control } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Link, Navigate } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Building2Icon, CheckIcon, HashIcon, LockIcon, MailIcon, SparklesIcon, UserIcon } from 'lucide-react'
import { obtenerPlanes } from './api'
import { BotonEnviar, PublicShell } from './PublicShell'
import { passwordSchema } from './schemas'
import { useSesion } from './sesion-context'
import { CampoTexto } from '@/components/shared/Campos'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { FieldError } from '@/components/ui/field'
import { Skeleton } from '@/components/ui/skeleton'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatLimite, formatMoneda } from '@/lib/format'
import { cn } from '@/lib/utils'
import type { PlanSaas } from '@/types/api'

const schema = z.object({
  name: z.string().trim().min(1, 'Ingrese su nombre.').max(120),
  email: z.email('Correo inválido.').max(150),
  password: passwordSchema,
  ruc: z.string().regex(/^\d{11}$/, 'El RUC tiene 11 dígitos.'),
  razon_social: z.string().trim().min(1, 'Ingrese la razón social.').max(200),
  plan_id: z.string().min(1, 'Seleccione un plan.'),
})
type FormValues = z.infer<typeof schema>

/** Las mismas reglas de passwordSchema, mostradas mientras se escribe. */
const REGLAS_CLAVE: [string, (v: string) => boolean][] = [
  ['8 caracteres o más', (v) => v.length >= 8],
  ['Letras', (v) => /[A-Za-z]/.test(v)],
  ['Números', (v) => /\d/.test(v)],
]

function MedidorClave({ control }: { control: Control<FormValues> }) {
  const clave = useWatch({ control, name: 'password' }) ?? ''
  const cumplidas = REGLAS_CLAVE.filter(([, ok]) => ok(clave)).length
  const color = ['bg-muted', 'bg-red-500', 'bg-amber-500', 'bg-emerald-500'][cumplidas]
  return (
    <div className="grid gap-2 sm:col-span-2" aria-live="polite">
      <div className="grid grid-cols-3 gap-1.5">
        {REGLAS_CLAVE.map((_, i) => (
          <div key={i} className="bg-muted h-1.5 overflow-hidden rounded-full">
            <div className={cn('h-full rounded-full transition-all duration-500', i < cumplidas ? `${color} w-full` : 'w-0')} />
          </div>
        ))}
      </div>
      <ul className="flex flex-wrap gap-x-4 gap-y-1 text-xs">
        {REGLAS_CLAVE.map(([texto, ok]) => (
          <li
            key={texto}
            className={cn('flex items-center gap-1 transition-colors', ok(clave) ? 'text-emerald-600 dark:text-emerald-400' : 'text-muted-foreground')}
          >
            <CheckIcon className={cn('size-3.5 transition-transform', ok(clave) ? 'scale-100' : 'scale-0')} />
            {texto}
          </li>
        ))}
      </ul>
    </div>
  )
}

function ContadorRuc({ control }: { control: Control<FormValues> }) {
  const ruc = useWatch({ control, name: 'ruc' }) ?? ''
  return <span className={cn('tabular-nums', ruc.length === 11 && 'text-emerald-600 dark:text-emerald-400')}>{ruc.length}/11 dígitos</span>
}

function TarjetasPlan({ control, planes }: { control: Control<FormValues>; planes: PlanSaas[] }) {
  return (
    <Controller
      control={control}
      name="plan_id"
      render={({ field, fieldState }) => (
        <fieldset className="grid gap-3 sm:col-span-2">
          <legend className="mb-3 text-sm font-medium">Elija su plan</legend>
          <div role="radiogroup" className={cn('grid gap-3', planes.length > 1 && 'sm:grid-cols-2', planes.length > 2 && 'xl:grid-cols-3')}>
            {planes.map((p) => {
              const activo = field.value === String(p.id)
              return (
                <button
                  key={p.id}
                  type="button"
                  role="radio"
                  aria-checked={activo}
                  onClick={() => field.onChange(String(p.id))}
                  className={cn(
                    'group bg-card relative grid content-start gap-2 rounded-xl border p-4 text-left transition-all duration-200 hover:-translate-y-0.5 hover:shadow-md',
                    activo ? 'border-primary ring-primary/30 shadow-primary/10 shadow-lg ring-2' : 'hover:border-primary/40',
                  )}
                >
                  <span
                    className={cn(
                      'absolute top-3 right-3 flex size-5 items-center justify-center rounded-full border transition-colors',
                      activo ? 'border-primary bg-primary text-primary-foreground' : 'border-muted-foreground/30',
                    )}
                  >
                    <CheckIcon className={cn('size-3 transition-transform', activo ? 'scale-100' : 'scale-0')} />
                  </span>
                  <span className="pr-6 font-semibold">{p.nombre}</span>
                  <span className="text-2xl font-semibold tracking-tight">
                    {formatMoneda(p.precio_mensual)}
                    <span className="text-muted-foreground text-sm font-normal"> /mes</span>
                  </span>
                  <ul className="text-muted-foreground grid gap-0.5 text-xs">
                    <li>Empresas: {formatLimite(p.max_empresas)}</li>
                    <li>Usuarios: {formatLimite(p.max_usuarios)}</li>
                    <li>Sucursales por empresa: {formatLimite(p.max_sucursales)}</li>
                    <li>Comprobantes al mes: {formatLimite(p.max_comprobantes_mes)}</li>
                  </ul>
                </button>
              )
            })}
          </div>
          <FieldError errors={[fieldState.error]} />
        </fieldset>
      )}
    />
  )
}

export function RegistroPage() {
  const { sesion, registrar } = useSesion()
  const planes = useQuery({ queryKey: ['saas-planes'], queryFn: obtenerPlanes })
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { name: '', email: '', password: '', ruc: '', razon_social: '', plan_id: '' },
  })
  const { control } = form

  if (sesion) return <Navigate to="/" replace />

  const onSubmit = form.handleSubmit(async (v) => {
    try {
      await registrar({ ...v, plan_id: Number(v.plan_id) })
      toast.success('Cuenta creada. Le enviamos un correo para confirmar su dirección.')
    } catch (e) {
      if (!aplicarErroresValidacion(e, form.setError)) toast.error(mensajeError(e))
    }
  })

  return (
    <PublicShell
      pestana="registro"
      titulo="Cree su cuenta"
      descripcion={planes.data ? `Pruebe ${planes.data.dias_prueba} días gratis, sin tarjeta.` : 'Pruebe el sistema gratis.'}
      ancho="max-w-2xl"
      pie={
        <>
          ¿Ya tiene cuenta?{' '}
          <Link to="/login" className="text-primary font-medium underline-offset-4 hover:underline">
            Inicie sesión
          </Link>
        </>
      }
    >
      {planes.data && (
        <div className="mb-6 inline-flex items-center gap-2 rounded-full border border-emerald-500/30 bg-emerald-500/10 px-3 py-1 text-sm text-emerald-700 dark:text-emerald-300">
          <SparklesIcon className="size-4" />
          {planes.data.dias_prueba} días de prueba gratis en cualquier plan
        </div>
      )}
      <form onSubmit={onSubmit} noValidate className="grid gap-5 sm:grid-cols-2">
        {planes.error && (
          <Alert variant="destructive" className="sm:col-span-2">
            <AlertDescription>{mensajeError(planes.error)}</AlertDescription>
          </Alert>
        )}
        <CampoTexto
          control={control}
          name="name"
          label="Su nombre"
          autoComplete="name"
          placeholder="Nombres y apellidos"
          icono={<UserIcon />}
          className="sm:col-span-2"
        />
        <CampoTexto control={control} name="email" label="Correo" type="email" autoComplete="username" placeholder="nombre@empresa.com" icono={<MailIcon />} />
        <CampoTexto
          control={control}
          name="password"
          label="Contraseña"
          type="password"
          autoComplete="new-password"
          placeholder="Cree una contraseña"
          icono={<LockIcon />}
        />
        <MedidorClave control={control} />
        <CampoTexto
          control={control}
          name="ruc"
          label="RUC de la empresa"
          inputMode="numeric"
          maxLength={11}
          placeholder="20123456789"
          icono={<HashIcon />}
          descripcion={<ContadorRuc control={control} />}
        />
        <CampoTexto
          control={control}
          name="razon_social"
          label="Razón social"
          autoComplete="organization"
          placeholder="Como figura en SUNAT"
          icono={<Building2Icon />}
        />
        {planes.data ? (
          <TarjetasPlan control={control} planes={planes.data.data} />
        ) : (
          !planes.error && (
            <div className="grid gap-3 sm:col-span-2 sm:grid-cols-2">
              <Skeleton className="h-36 rounded-xl" />
              <Skeleton className="h-36 rounded-xl" />
            </div>
          )
        )}
        <BotonEnviar cargando={form.formState.isSubmitting} className="sm:col-span-2">
          Crear cuenta gratis
        </BotonEnviar>
      </form>
    </PublicShell>
  )
}
