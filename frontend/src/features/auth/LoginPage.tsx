import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Link, Navigate, useLocation, useNavigate } from 'react-router'
import { CircleAlertIcon, CircleCheckIcon, LockIcon, MailIcon, ShieldCheckIcon } from 'lucide-react'
import { useQuery } from '@tanstack/react-query'
import { SegundoPaso } from './SegundoPaso'
import { estadoInstalacion } from './api'
import { BotonEnviar, PublicShell } from './PublicShell'
import { useSesion } from './sesion-context'
import { Checkbox } from '@/components/ui/checkbox'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field'
import { CampoTexto } from '@/components/shared/Campos'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'

const schema = z.object({
  email: z.email('Ingrese un correo válido.'),
  password: z.string().min(1, 'Ingrese su contraseña.'),
  remember: z.boolean(),
})
type FormValues = z.infer<typeof schema>

export function LoginPage() {
  const { sesion, iniciarSesion } = useSesion()
  const navigate = useNavigate()
  const location = useLocation()
  const correoVerificado = new URLSearchParams(location.search).get('correo') === 'verificado'
  const [error, setError] = useState<string | null>(null)
  const [dosPasos, setDosPasos] = useState(false)
  const instalacion = useQuery({ queryKey: ['instalacion'], queryFn: estadoInstalacion, staleTime: Infinity, retry: false })
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { email: '', password: '', remember: false },
  })

  const irAlInicio = () => {
    const desde = (location.state as { desde?: string } | null)?.desde
    navigate(desde && desde !== '/login' ? desde : '/', { replace: true })
  }

  if (sesion) return <Navigate to="/" replace />
  if (instalacion.data?.requiere_superadmin) return <Navigate to="/instalacion" replace />
  if (dosPasos) return <SegundoPaso onListo={irAlInicio} onVolver={() => setDosPasos(false)} />

  const onSubmit = form.handleSubmit(async (values) => {
    setError(null)
    try {
      if ((await iniciarSesion(values)) === 'dos_pasos') return setDosPasos(true)
      irAlInicio()
    } catch (e) {
      if (!aplicarErroresValidacion(e, form.setError)) setError(mensajeError(e))
    }
  })

  return (
    <PublicShell
      pestana="login"
      titulo="Inicie sesión"
      descripcion="Ingrese a su cuenta para seguir vendiendo y facturando."
      pie={
        <>
          ¿Aún no tiene cuenta?{' '}
          <Link to="/registro" className="text-primary font-medium underline-offset-4 hover:underline">
            Cree una gratis
          </Link>
        </>
      }
    >
      <form onSubmit={onSubmit} noValidate>
        <FieldGroup className="gap-5">
          {correoVerificado && (
            <Alert>
              <CircleCheckIcon />
              <AlertDescription>Su correo quedó confirmado. Ya puede ingresar.</AlertDescription>
            </Alert>
          )}
          {error && (
            <Alert variant="destructive">
              <CircleAlertIcon />
              <AlertDescription>{error}</AlertDescription>
            </Alert>
          )}
          <CampoTexto
            control={form.control}
            name="email"
            label="Correo electrónico"
            type="email"
            autoComplete="username"
            autoFocus
            placeholder="nombre@empresa.com"
            icono={<MailIcon />}
          />
          <CampoTexto
            control={form.control}
            name="password"
            label="Contraseña"
            type="password"
            autoComplete="current-password"
            placeholder="Ingrese su contraseña"
            icono={<LockIcon />}
            extra={
              <Link to="/olvide" className="text-primary text-sm font-medium underline-offset-4 hover:underline">
                ¿La olvidó?
              </Link>
            }
          />
          <Field orientation="horizontal">
            <Checkbox id="remember" checked={form.watch('remember')} onCheckedChange={(v) => form.setValue('remember', v === true)} />
            <FieldLabel htmlFor="remember" className="font-normal">
              Mantener la sesión iniciada en este equipo
            </FieldLabel>
          </Field>
          <BotonEnviar cargando={form.formState.isSubmitting}>Ingresar</BotonEnviar>
          <p className="text-muted-foreground flex items-center justify-center gap-1.5 text-xs">
            <ShieldCheckIcon className="size-3.5" />
            Conexión cifrada y protegida.
          </p>
        </FieldGroup>
      </form>
    </PublicShell>
  )
}
