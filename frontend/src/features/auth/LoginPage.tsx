import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Navigate, useLocation, useNavigate } from 'react-router'
import { Loader2Icon, ReceiptTextIcon } from 'lucide-react'
import { useSesion } from './sesion-context'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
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
  const [error, setError] = useState<string | null>(null)
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { email: '', password: '', remember: false },
  })

  if (sesion) return <Navigate to="/" replace />

  const onSubmit = form.handleSubmit(async (values) => {
    setError(null)
    try {
      await iniciarSesion(values)
      const desde = (location.state as { desde?: string } | null)?.desde
      navigate(desde && desde !== '/login' ? desde : '/', { replace: true })
    } catch (e) {
      if (!aplicarErroresValidacion(e, form.setError)) setError(mensajeError(e))
    }
  })

  return (
    <div className="bg-muted flex min-h-svh items-center justify-center p-6">
      <div className="flex w-full max-w-sm flex-col gap-6">
        <div className="flex items-center gap-2 self-center font-semibold">
          <div className="bg-primary text-primary-foreground flex size-7 items-center justify-center rounded-md">
            <ReceiptTextIcon className="size-4" />
          </div>
          Sistema de Ventas
        </div>
        <Card>
          <CardHeader className="text-center">
            <CardTitle className="text-xl">Iniciar sesión</CardTitle>
            <CardDescription>Ingrese con su correo y contraseña</CardDescription>
          </CardHeader>
          <CardContent>
            <form onSubmit={onSubmit} noValidate>
              <FieldGroup>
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
              </FieldGroup>
            </form>
          </CardContent>
        </Card>
      </div>
    </div>
  )
}
