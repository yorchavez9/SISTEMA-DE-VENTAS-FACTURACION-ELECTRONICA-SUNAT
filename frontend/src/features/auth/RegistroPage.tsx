import { useState } from 'react'
import { useForm, useWatch, Controller, type Control } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Link, Navigate } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ArrowLeftIcon, Building2Icon, CheckIcon, HashIcon, LockIcon, MailIcon, UserIcon } from 'lucide-react'
import { obtenerPlanes } from './api'
import { BotonEnviar, PublicShell } from './PublicShell'
import { passwordSchema } from './schemas'
import { useSesion } from './sesion-context'
import { CampoTexto } from '@/components/shared/Campos'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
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
    <div className="grid gap-2" aria-live="polite">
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
/** Los planes como una lista de opciones: nombre y límites a la izquierda, precio a la derecha. */
function OpcionesPlan({ control, planes }: { control: Control<FormValues>; planes: PlanSaas[] }) {
  return (
    <Controller
      control={control}
      name="plan_id"
      render={({ field, fieldState }) => (
        <div className="grid gap-2">
          <div role="radiogroup" aria-label="Plan" className="grid gap-3">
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
                    'bg-card flex items-start gap-4 rounded-xl border p-4 text-left transition-all duration-200',
                    activo ? 'border-primary ring-primary/20 shadow-sm ring-4' : 'hover:border-foreground/20',
                  )}
                >
                  <span
                    aria-hidden
                    className={cn(
                      'mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full border-2 transition-colors',
                      activo ? 'border-primary' : 'border-muted-foreground/40',
                    )}
                  >
                    <span className={cn('bg-primary size-2.5 rounded-full transition-transform', activo ? 'scale-100' : 'scale-0')} />
                  </span>
                  <span className="grid flex-1 gap-1">
                    <span className="font-semibold">{p.nombre}</span>
                    <span className="text-muted-foreground text-xs leading-relaxed">
                      Empresas: {formatLimite(p.max_empresas)} · Usuarios: {formatLimite(p.max_usuarios)} · Sucursales por empresa:{' '}
                      {formatLimite(p.max_sucursales)} · Comprobantes al mes: {formatLimite(p.max_comprobantes_mes)}
                    </span>
                  </span>
                  <span className="text-right">
                    <span className="block text-lg font-semibold tabular-nums">{formatMoneda(p.precio_mensual)}</span>
                    <span className="text-muted-foreground text-xs">al mes</span>
                  </span>
                </button>
              )
            })}
          </div>
          <FieldError errors={[fieldState.error]} />
        </div>
      )}
    />
  )
}

const PASOS = [
  { titulo: 'Su cuenta', descripcion: 'Con estos datos ingresará al sistema.', campos: ['name', 'email', 'password'] },
  { titulo: 'Su empresa', descripcion: 'La empresa que emitirá los comprobantes.', campos: ['ruc', 'razon_social'] },
  { titulo: 'Su plan', descripcion: 'Si luego necesita otro, soporte se lo cambia.', campos: ['plan_id'] },
] as const satisfies readonly { titulo: string; descripcion: string; campos: readonly (keyof FormValues)[] }[]

/** Progreso del asistente: pasos numerados unidos por una línea que se va completando. */
function Progreso({ paso, irA }: { paso: number; irA: (p: number) => void }) {
  return (
    <ol className="grid grid-cols-3 gap-2">
      {PASOS.map((p, i) => {
        const hecho = i < paso
        const actual = i === paso
        return (
          <li key={p.titulo} className="grid gap-2">
            <div className="bg-muted h-1 overflow-hidden rounded-full">
              <div className={cn('bg-primary h-full rounded-full transition-all duration-500', hecho || actual ? 'w-full' : 'w-0')} />
            </div>
            <button
              type="button"
              disabled={!hecho}
              onClick={() => irA(i)}
              className={cn(
                'flex items-center gap-1.5 text-left text-xs font-medium',
                actual ? 'text-foreground' : hecho ? 'text-primary hover:underline' : 'text-muted-foreground',
              )}
            >
              {hecho ? <CheckIcon className="size-3.5" /> : <span className="tabular-nums">{i + 1}.</span>}
              {p.titulo}
            </button>
          </li>
        )
      })}
    </ol>
  )
}

export function RegistroPage() {
  const { sesion, registrar } = useSesion()
  const planes = useQuery({ queryKey: ['saas-planes'], queryFn: obtenerPlanes })
  const [paso, setPaso] = useState(0)
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { name: '', email: '', password: '', ruc: '', razon_social: '', plan_id: '' },
  })
  const { control } = form

  if (sesion) return <Navigate to="/" replace />

  const ultimo = paso === PASOS.length - 1

  /** Valida solo los campos del paso actual antes de avanzar. */
  const siguiente = async () => {
    if (await form.trigger([...PASOS[paso].campos])) setPaso(paso + 1)
  }

  const onSubmit = form.handleSubmit(
    async (v) => {
      try {
        await registrar({ ...v, plan_id: Number(v.plan_id) })
        toast.success('Cuenta creada. Le enviamos un correo para confirmar su dirección.')
      } catch (e) {
        if (aplicarErroresValidacion(e, form.setError)) {
          // Vuelve al primer paso que tenga un dato rechazado (p. ej. un correo ya registrado).
          const errores = Object.keys(form.formState.errors)
          const conError = PASOS.findIndex((p) => p.campos.some((c) => errores.includes(c)))
          if (conError >= 0) setPaso(conError)
        } else toast.error(mensajeError(e))
      }
    },
    (errores) => {
      const conError = PASOS.findIndex((p) => p.campos.some((c) => c in errores))
      if (conError >= 0) setPaso(conError)
    },
  )

  return (
    <PublicShell
      pestana="registro"
      titulo="Cree su cuenta"
      descripcion={
        planes.data ? `Pruebe el sistema ${planes.data.dias_prueba} días gratis. No necesita tarjeta.` : 'Pruebe el sistema gratis. No necesita tarjeta.'
      }
      ancho="max-w-lg"
      pie={
        <>
          ¿Ya tiene cuenta?{' '}
          <Link to="/login" className="text-primary font-medium underline-offset-4 hover:underline">
            Inicie sesión
          </Link>
        </>
      }
    >
      <form
        noValidate
        onSubmit={(e) => {
          e.preventDefault()
          if (ultimo) void onSubmit(e)
          else void siguiente()
        }}
        className="grid gap-6"
      >
        <Progreso paso={paso} irA={setPaso} />
        {planes.error && (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(planes.error)}</AlertDescription>
          </Alert>
        )}

        <div key={paso} className="animate-in fade-in slide-in-from-right-4 grid gap-5 duration-300 motion-reduce:animate-none">
          <div className="grid gap-1">
            <h2 className="text-lg font-semibold">{PASOS[paso].titulo}</h2>
            <p className="text-muted-foreground text-sm">{PASOS[paso].descripcion}</p>
          </div>

          {paso === 0 && (
            <>
              <CampoTexto
                control={control}
                name="name"
                label="Nombre completo"
                autoComplete="name"
                autoFocus
                placeholder="Nombres y apellidos"
                icono={<UserIcon />}
              />
              <CampoTexto
                control={control}
                name="email"
                label="Correo electrónico"
                type="email"
                autoComplete="username"
                placeholder="nombre@empresa.com"
                icono={<MailIcon />}
              />
              <div className="grid gap-3">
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
              </div>
            </>
          )}

          {paso === 1 && (
            <>
              <CampoTexto
                control={control}
                name="ruc"
                label="RUC"
                inputMode="numeric"
                maxLength={11}
                autoFocus
                placeholder="20123456789"
                icono={<HashIcon />}
                extra={
                  <span className="text-xs">
                    <ContadorRuc control={control} />
                  </span>
                }
              />
              <CampoTexto
                control={control}
                name="razon_social"
                label="Razón social"
                autoComplete="organization"
                placeholder="Tal como figura en SUNAT"
                icono={<Building2Icon />}
              />
            </>
          )}

          {paso === 2 &&
            (planes.data ? (
              <OpcionesPlan control={control} planes={planes.data.data} />
            ) : (
              !planes.error && (
                <div className="grid gap-3">
                  <Skeleton className="h-20 rounded-xl" />
                  <Skeleton className="h-20 rounded-xl" />
                  <Skeleton className="h-20 rounded-xl" />
                </div>
              )
            ))}
        </div>

        <div className="flex gap-3">
          {paso > 0 && (
            <Button type="button" variant="outline" size="lg" className="h-11 rounded-lg px-5" onClick={() => setPaso(paso - 1)}>
              <ArrowLeftIcon />
              Atrás
            </Button>
          )}
          <BotonEnviar cargando={form.formState.isSubmitting} className="flex-1">
            {ultimo ? 'Crear cuenta' : 'Continuar'}
          </BotonEnviar>
        </div>
      </form>
    </PublicShell>
  )
}
