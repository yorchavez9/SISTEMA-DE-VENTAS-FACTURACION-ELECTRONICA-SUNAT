import { useEffect, useRef } from 'react'
import { Controller, useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Loader2Icon } from 'lucide-react'
import { seguridadApi, seguridadKeys, type Usuario } from '../api'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { nuevaIdempotencyKey } from '@/lib/http'

const password = z
  .string()
  .min(8, 'Mínimo 8 caracteres.')
  .regex(/[A-Za-z]/, 'Debe incluir letras.')
  .regex(/\d/, 'Debe incluir números.')

const base = z.object({
  name: z.string().trim().min(1, 'Ingrese el nombre.').max(120),
  email: z.email('Correo inválido.').max(150),
  rol_id: z.number({ error: 'Seleccione un rol.' }).int().positive('Seleccione un rol.'),
  estado: z.enum(['activo', 'inactivo']),
})
const schemaCrear = base.extend({ password })
const schemaEditar = base.extend({ password: z.union([z.literal(''), password]) })
type FormValues = z.infer<typeof schemaEditar>

interface Props {
  abierto: boolean
  onAbiertoChange: (v: boolean) => void
  usuario: Usuario | null
}

export function UsuarioFormDialog({ abierto, onAbiertoChange, usuario }: Props) {
  const queryClient = useQueryClient()
  const editando = usuario !== null
  const idempotencyKey = useRef(nuevaIdempotencyKey())
  const { data: roles } = useQuery({
    queryKey: [...seguridadKeys.roles, 'opciones'],
    queryFn: () => seguridadApi.roles({ per_page: 100, sort: 'name' }),
    enabled: abierto,
  })

  const form = useForm<FormValues>({
    resolver: zodResolver(editando ? schemaEditar : schemaCrear),
    defaultValues: { name: '', email: '', password: '', rol_id: 0, estado: 'activo' },
  })

  useEffect(() => {
    if (!abierto) return
    idempotencyKey.current = nuevaIdempotencyKey()
    form.reset({
      name: usuario?.name ?? '',
      email: usuario?.email ?? '',
      password: '',
      rol_id: usuario?.rol?.id ?? 0,
      estado: usuario?.estado ?? 'activo',
    })
  }, [abierto, usuario, form])

  const guardar = useMutation({
    mutationFn: (v: FormValues) => {
      const input = { ...v, password: v.password || undefined }
      return editando ? seguridadApi.actualizarUsuario(usuario.id, input) : seguridadApi.crearUsuario(input, idempotencyKey.current)
    },
    onSuccess: () => {
      toast.success(editando ? 'Usuario actualizado.' : 'Usuario creado.')
      queryClient.invalidateQueries({ queryKey: seguridadKeys.usuarios })
      queryClient.invalidateQueries({ queryKey: seguridadKeys.roles })
      onAbiertoChange(false)
    },
    onError: (e) => {
      if (!aplicarErroresValidacion(e, form.setError)) toast.error(mensajeError(e))
    },
  })

  const errores = form.formState.errors
  const bloqueado = usuario?.es_propietario

  return (
    <Dialog open={abierto} onOpenChange={onAbiertoChange}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{editando ? 'Editar usuario' : 'Nuevo usuario'}</DialogTitle>
          <DialogDescription>El usuario tendrá acceso a la empresa activa con el rol seleccionado.</DialogDescription>
        </DialogHeader>
        <form id="usuario-form" onSubmit={form.handleSubmit((v) => guardar.mutate(v))} noValidate>
          <FieldGroup>
            <Field data-invalid={!!errores.name}>
              <FieldLabel htmlFor="name">Nombre</FieldLabel>
              <Input id="name" {...form.register('name')} />
              <FieldError errors={[errores.name]} />
            </Field>
            <Field data-invalid={!!errores.email}>
              <FieldLabel htmlFor="email">Correo</FieldLabel>
              <Input id="email" type="email" autoComplete="off" {...form.register('email')} />
              <FieldError errors={[errores.email]} />
            </Field>
            <Field data-invalid={!!errores.password}>
              <FieldLabel htmlFor="password">Contraseña</FieldLabel>
              <Input id="password" type="password" autoComplete="new-password" {...form.register('password')} />
              {editando && <FieldDescription>Déjela vacía para no cambiarla.</FieldDescription>}
              <FieldError errors={[errores.password]} />
            </Field>
            <div className="grid grid-cols-2 gap-4">
              <Field data-invalid={!!errores.rol_id}>
                <FieldLabel>Rol</FieldLabel>
                <Controller
                  control={form.control}
                  name="rol_id"
                  render={({ field }) => (
                    <Select value={field.value ? String(field.value) : ''} onValueChange={(v) => field.onChange(Number(v))} disabled={bloqueado}>
                      <SelectTrigger className="w-full">
                        <SelectValue placeholder="Seleccione" />
                      </SelectTrigger>
                      <SelectContent>
                        {roles?.data.map((r) => (
                          <SelectItem key={r.id} value={String(r.id)}>
                            {r.name}
                          </SelectItem>
                        ))}
                      </SelectContent>
                    </Select>
                  )}
                />
                <FieldError errors={[errores.rol_id]} />
              </Field>
              <Field>
                <FieldLabel>Estado</FieldLabel>
                <Controller
                  control={form.control}
                  name="estado"
                  render={({ field }) => (
                    <Select value={field.value} onValueChange={field.onChange} disabled={bloqueado}>
                      <SelectTrigger className="w-full">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="activo">Activo</SelectItem>
                        <SelectItem value="inactivo">Inactivo</SelectItem>
                      </SelectContent>
                    </Select>
                  )}
                />
              </Field>
            </div>
          </FieldGroup>
        </form>
        <DialogFooter>
          <Button variant="outline" onClick={() => onAbiertoChange(false)}>
            Cancelar
          </Button>
          <Button type="submit" form="usuario-form" disabled={guardar.isPending}>
            {guardar.isPending && <Loader2Icon className="animate-spin" />}
            Guardar
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
