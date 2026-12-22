import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Link, Navigate, useLocation, useNavigate } from 'react-router'
import { Loader2Icon } from 'lucide-react'
import { SegundoPaso } from './SegundoPaso'
import { PublicShell } from './PublicShell'
import { useSesion } from './sesion-context'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Field, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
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
      titulo="Iniciar sesión"
      descripcion="Ingrese con su correo y contraseña"
      pie={
        <>
          ¿No tiene cuenta?{' '}
          <Link to="/registro" className="underline">
            Pruebe gratis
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
          <Field data-invalid={!!form.formState.errors.email}>
            <FieldLabel htmlFor="email">Correo</FieldLabel>
            <Input id="email" type="email" autoComplete="username" autoFocus {...form.register('email')} />
            <FieldError errors={[form.formState.errors.email]} />
          </Field>
          <Field data-invalid={!!form.formState.errors.password}>
            <FieldLabel htmlFor="password">Contraseña</FieldLabel>
            <Input id="password" type="password" autoComplete="current-password" {...form.register('password')} />
            <FieldError errors={[form.formState.errors.password]} />
          </Field>
          <Field orientation="horizontal">
            <Checkbox
              id="remember"
              checked={form.watch('remember')}
              onCheckedChange={(v) => form.setValue('remember', v === true)}
            />
            <FieldLabel htmlFor="remember" className="font-normal">Mantener la sesión iniciada</FieldLabel>
          </Field>
          <Button type="submit" disabled={form.formState.isSubmitting}>
            {form.formState.isSubmitting && <Loader2Icon className="animate-spin" />}
            Ingresar
          </Button>
          <Link to="/olvide" className="text-center text-sm underline">
            ¿Olvidó su contraseña?
          </Link>
        </FieldGroup>
      </form>
    </PublicShell>
  )
}
