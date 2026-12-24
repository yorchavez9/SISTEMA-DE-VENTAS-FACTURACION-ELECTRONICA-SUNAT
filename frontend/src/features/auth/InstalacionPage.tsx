import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Navigate, useNavigate } from 'react-router'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { CircleAlertIcon, KeyRoundIcon, LockIcon, MailIcon, UserIcon } from 'lucide-react'
import { BotonEnviar, PublicShell } from './PublicShell'
import { estadoInstalacion } from './api'
import { useSesion } from './sesion-context'
import { CampoTexto } from '@/components/shared/Campos'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { FieldGroup } from '@/components/ui/field'
import { Skeleton } from '@/components/ui/skeleton'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'

/** Misma regla que el backend para el superadmin: más estricta que la de los usuarios. */
const schema = z
  .object({
    name: z.string().trim().min(1, 'Ingrese su nombre.').max(120),
    email: z.email('Ingrese un correo válido.').max(150),
    password: z
      .string()
      .min(12, 'Mínimo 12 caracteres.')
      .regex(/[a-z]/, 'Debe incluir minúsculas.')
      .regex(/[A-Z]/, 'Debe incluir mayúsculas.')
      .regex(/\d/, 'Debe incluir números.'),
    password_confirmation: z.string(),
    token: z.string().trim().max(255),
  })
  .refine((v) => v.password === v.password_confirmation, { path: ['password_confirmation'], message: 'Las contraseñas no coinciden.' })
type FormValues = z.infer<typeof schema>

/**
 * Primer arranque: crea el superadmin de la plataforma. Solo existe mientras no haya ninguno; después lleva al
 * inicio de sesión. Al terminar entra con él y pide activar la verificación en dos pasos.
 */
export function InstalacionPage() {
  const { sesion, instalar } = useSesion()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const estado = useQuery({ queryKey: ['instalacion'], queryFn: estadoInstalacion, staleTime: Infinity, retry: false })
  const [error, setError] = useState<string | null>(null)
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { name: '', email: '', password: '', password_confirmation: '', token: '' },
  })

  if (sesion) return <Navigate to="/" replace />
  if (estado.data && !estado.data.requiere_superadmin) return <Navigate to="/login" replace />

  const onSubmit = form.handleSubmit(async ({ token, ...v }) => {
    setError(null)
    try {
      await instalar({ ...v, ...(token && { token }) })
      queryClient.setQueryData(['instalacion'], { requiere_superadmin: false, requiere_token: false })
      navigate('/seguridad', { replace: true })
    } catch (e) {
      if (!aplicarErroresValidacion(e, form.setError)) setError(mensajeError(e))
    }
  })

  return (
    <PublicShell titulo="Bienvenido" descripcion="Es la primera vez que se abre el sistema. Cree la cuenta del administrador de la plataforma.">
      {estado.isPending ? (
        <Skeleton className="h-72" />
      ) : estado.error ? (
        <Alert variant="destructive">
          <CircleAlertIcon />
          <AlertDescription>{mensajeError(estado.error)}</AlertDescription>
        </Alert>
      ) : (
        <form onSubmit={onSubmit} noValidate>
          <FieldGroup className="gap-5">
            {error && (
              <Alert variant="destructive">
                <CircleAlertIcon />
                <AlertDescription>{error}</AlertDescription>
              </Alert>
            )}
            <CampoTexto control={form.control} name="name" label="Nombre" autoComplete="name" autoFocus icono={<UserIcon />} />
            <CampoTexto control={form.control} name="email" label="Correo electrónico" type="email" autoComplete="username" icono={<MailIcon />} />
            <CampoTexto
              control={form.control}
              name="password"
              label="Contraseña"
              type="password"
              autoComplete="new-password"
              placeholder="Mínimo 12, con mayúsculas, minúsculas y números"
              icono={<LockIcon />}
            />
            <CampoTexto
              control={form.control}
              name="password_confirmation"
              label="Repita la contraseña"
              type="password"
              autoComplete="new-password"
              icono={<LockIcon />}
            />
            {estado.data?.requiere_token && (
              <CampoTexto
                control={form.control}
                name="token"
                label="Token de instalación"
                autoComplete="off"
                descripcion="El valor de INSTALACION_TOKEN en el .env del servidor."
                icono={<KeyRoundIcon />}
              />
            )}
            <BotonEnviar cargando={form.formState.isSubmitting}>Crear administrador</BotonEnviar>
            <p className="text-muted-foreground text-center text-xs">Después se le pedirá activar la verificación en dos pasos.</p>
          </FieldGroup>
        </form>
      )}
    </PublicShell>
  )
}
