import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Link, Navigate, useLocation, useNavigate } from 'react-router'
import { ArrowRightIcon, Loader2Icon, LockIcon, MailIcon } from 'lucide-react'
import { SegundoPaso } from './SegundoPaso'
import { PublicShell } from './PublicShell'
import { useSesion } from './sesion-context'
import { Button } from '@/components/ui/button'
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
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { email: '', password: '', remember: false },
  })

  const irAlInicio = () => {
    const desde = (location.state as { desde?: string } | null)?.desde
    navigate(desde && desde !== '/login' ? desde : '/', { replace: true })
  }

  if (sesion) return <Navigate to="/" replace />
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
      titulo="Bienvenido de nuevo"
      descripcion="Ingrese con su correo y contraseña para continuar."
      pie={
        <>
          ¿Aún no tiene cuenta?{' '}
          <Link to="/registro" className="text-primary font-medium underline-offset-4 hover:underline">
            Pruébelo gratis
          </Link>
        </>
      }
    >
      <form onSubmit={onSubmit} noValidate>
        <FieldGroup>
          {correoVerificado && (
            <Alert>
              <AlertDescription>Su correo quedó confirmado.</AlertDescription>
            </Alert>
          )}
          {error && (
            <Alert variant="destructive">
              <AlertDescription>{error}</AlertDescription>
            </Alert>
          )}
          <CampoTexto
            control={form.control}
            name="email"
            label="Correo"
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
            placeholder="Su contraseña"
            icono={<LockIcon />}
          />
          <div className="flex flex-wrap items-center justify-between gap-3">
            <Field orientation="horizontal" className="w-auto">
              <Checkbox id="remember" checked={form.watch('remember')} onCheckedChange={(v) => form.setValue('remember', v === true)} />
              <FieldLabel htmlFor="remember" className="font-normal">
                Mantener la sesión iniciada
              </FieldLabel>
            </Field>
            <Link to="/olvide" className="text-primary text-sm font-medium underline-offset-4 hover:underline">
              ¿Olvidó su contraseña?
            </Link>
          </div>
          <Button type="submit" size="lg" className="w-full" disabled={form.formState.isSubmitting}>
            {form.formState.isSubmitting ? <Loader2Icon className="animate-spin" /> : null}
            Ingresar
            {!form.formState.isSubmitting && <ArrowRightIcon />}
          </Button>
        </FieldGroup>
      </form>
    </PublicShell>
  )
}
