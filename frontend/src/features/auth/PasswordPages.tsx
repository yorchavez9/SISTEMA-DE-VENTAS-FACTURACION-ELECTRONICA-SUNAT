import { useState, useEffect } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { toast } from 'sonner'
import { Loader2Icon } from 'lucide-react'
import { olvidePassword, restablecerPassword } from './api'
import { PublicShell } from './PublicShell'
import { passwordSchema } from './schemas'
import { CampoTexto } from '@/components/shared/Campos'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'

const volver = (
  <Link to="/login" className="text-primary font-medium underline-offset-4 hover:underline">
    Volver al inicio de sesión
  </Link>
)

const olvideSchema = z.object({ email: z.email('Correo inválido.') })

export function OlvidePage() {
  const [enviado, setEnviado] = useState<string | null>(null)
  const form = useForm<z.infer<typeof olvideSchema>>({ resolver: zodResolver(olvideSchema), defaultValues: { email: '' } })
  const onSubmit = form.handleSubmit(async ({ email }) => {
    try {
      setEnviado(await olvidePassword(email))
    } catch (e) {
      toast.error(mensajeError(e))
    }
  })

  return (
    <PublicShell titulo="Recuperar contraseña" descripcion="Le enviaremos un enlace para cambiarla." pie={volver}>
      {enviado ? (
        <Alert>
          <AlertDescription>{enviado}</AlertDescription>
        </Alert>
      ) : (
        <form onSubmit={onSubmit} noValidate className="grid gap-4">
          <CampoTexto control={form.control} name="email" label="Correo" type="email" autoComplete="username" placeholder="nombre@empresa.com" />
          <Button type="submit" disabled={form.formState.isSubmitting}>
            {form.formState.isSubmitting && <Loader2Icon className="animate-spin" />}
            Enviar enlace
          </Button>
        </form>
      )}
    </PublicShell>
  )
}

const restablecerSchema = z
  .object({ password: passwordSchema, confirmacion: z.string() })
  .refine((v) => v.password === v.confirmacion, { path: ['confirmacion'], message: 'Las contraseñas no coinciden.' })

export function RestablecerPage() {
  const [params] = useSearchParams()
  const navigate = useNavigate()
  // Se leen una vez y se quitan de la barra de direcciones: el token no queda en el historial ni se comparte con la URL.
  const [{ token, email }] = useState(() => ({ token: params.get('token') ?? '', email: params.get('email') ?? '' }))
  useEffect(() => {
    if (window.location.search) window.history.replaceState(window.history.state, '', window.location.pathname)
  }, [])
  const form = useForm<z.infer<typeof restablecerSchema>>({
    resolver: zodResolver(restablecerSchema),
    defaultValues: { password: '', confirmacion: '' },
  })
  const onSubmit = form.handleSubmit(async ({ password }) => {
    try {
      toast.success(await restablecerPassword({ token, email, password }))
      navigate('/login', { replace: true })
    } catch (e) {
      form.setError('password', { message: mensajeError(e) })
    }
  })

  return (
    <PublicShell titulo="Nueva contraseña" descripcion={email} pie={volver}>
      {token && email ? (
        <form onSubmit={onSubmit} noValidate className="grid gap-4">
          <CampoTexto
            control={form.control}
            name="password"
            label="Contraseña nueva"
            type="password"
            autoComplete="new-password"
            placeholder="Cree una contraseña"
          />
          <CampoTexto
            control={form.control}
            name="confirmacion"
            label="Repita la contraseña"
            type="password"
            autoComplete="new-password"
            placeholder="Escríbala otra vez"
          />
          <Button type="submit" disabled={form.formState.isSubmitting}>
            {form.formState.isSubmitting && <Loader2Icon className="animate-spin" />}
            Cambiar contraseña
          </Button>
        </form>
      ) : (
        <Alert variant="destructive">
          <AlertDescription>El enlace está incompleto. Solicite uno nuevo.</AlertDescription>
        </Alert>
      )}
    </PublicShell>
  )
}
