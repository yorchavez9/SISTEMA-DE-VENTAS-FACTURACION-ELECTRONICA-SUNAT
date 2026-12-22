import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Link, Navigate } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ArrowRightIcon, Building2Icon, HashIcon, Loader2Icon, LockIcon, MailIcon, UserIcon } from 'lucide-react'
import { obtenerPlanes } from './api'
import { PublicShell } from './PublicShell'
import { passwordSchema } from './schemas'
import { useSesion } from './sesion-context'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatLimite, formatMoneda } from '@/lib/format'

const schema = z.object({
  name: z.string().trim().min(1, 'Ingrese su nombre.').max(120),
  email: z.email('Correo inválido.').max(150),
  password: passwordSchema,
  ruc: z.string().regex(/^\d{11}$/, 'El RUC tiene 11 dígitos.'),
  razon_social: z.string().trim().min(1, 'Ingrese la razón social.').max(200),
  plan_id: z.string().min(1, 'Seleccione un plan.'),
})
type FormValues = z.infer<typeof schema>

export function RegistroPage() {
  const { sesion, registrar } = useSesion()
  const planes = useQuery({ queryKey: ['saas-planes'], queryFn: obtenerPlanes })
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { name: '', email: '', password: '', ruc: '', razon_social: '', plan_id: '' },
  })
  const { control, watch } = form
  const plan = planes.data?.data.find((p) => String(p.id) === watch('plan_id'))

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
      titulo="Cree su cuenta"
      descripcion={planes.data ? `Pruebe ${planes.data.dias_prueba} días gratis, sin tarjeta.` : 'Pruebe el sistema gratis.'}
      ancho="max-w-xl"
      pie={
        <>
          ¿Ya tiene cuenta?{' '}
          <Link to="/login" className="text-primary font-medium underline-offset-4 hover:underline">
            Inicie sesión
          </Link>
        </>
      }
    >
      <form onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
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
        <CampoTexto control={control} name="ruc" label="RUC de la empresa" inputMode="numeric" maxLength={11} placeholder="11 dígitos" icono={<HashIcon />} />
        <CampoTexto
          control={control}
          name="razon_social"
          label="Razón social"
          autoComplete="organization"
          placeholder="Como figura en SUNAT"
          icono={<Building2Icon />}
        />
        <CampoSelect
          control={control}
          name="plan_id"
          label="Plan"
          className="sm:col-span-2"
          opciones={(planes.data?.data ?? []).map((p) => ({ value: String(p.id), label: `${p.nombre} · ${formatMoneda(p.precio_mensual)} al mes` }))}
          descripcion={
            plan &&
            `Empresas: ${formatLimite(plan.max_empresas)} · Usuarios: ${formatLimite(plan.max_usuarios)} · Sucursales por empresa: ${formatLimite(plan.max_sucursales)} · Comprobantes al mes: ${formatLimite(plan.max_comprobantes_mes)}`
          }
        />
        <Button type="submit" size="lg" className="w-full sm:col-span-2" disabled={form.formState.isSubmitting}>
          {form.formState.isSubmitting && <Loader2Icon className="animate-spin" />}
          Crear cuenta
          {!form.formState.isSubmitting && <ArrowRightIcon />}
        </Button>
      </form>
    </PublicShell>
  )
}
