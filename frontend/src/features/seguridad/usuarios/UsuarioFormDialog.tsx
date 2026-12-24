import { useEffect, useRef } from 'react'
import { Controller, useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Loader2Icon } from 'lucide-react'
import { seguridadApi, seguridadKeys, type Usuario } from '../api'
import { almacenesApi, organizacionKeys } from '@/features/organizacion/api'
import { useSesion } from '@/features/auth/sesion-context'
import { Checkbox } from '@/components/ui/checkbox'
import { passwordSchema } from '@/features/auth/schemas'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { nuevaIdempotencyKey } from '@/lib/http'

const base = z.object({
  name: z.string().trim().min(1, 'Ingrese el nombre.').max(120),
  email: z.email('Correo inválido.').max(150),
  rol_id: z.number({ error: 'Seleccione un rol.' }).int().positive('Seleccione un rol.'),
  estado: z.enum(['activo', 'inactivo']),
  almacenes: z.array(z.number()),
})
const schemaCrear = base.extend({ password: passwordSchema })
const schemaEditar = base.extend({ password: z.union([z.literal(''), passwordSchema]), password_actual: z.string().max(255).optional() })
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
  const { puede, sesion } = useSesion()
  const esUnoMismo = editando && usuario.id === sesion?.user.id
  // Sin permiso para ver almacenes, la lista no se muestra ni se envía (queda como estaba).
  const almacenes = useQuery({
    queryKey: [...organizacionKeys.almacenes, 'usuario'],
    queryFn: () => almacenesApi.listar({ per_page: 200, sort: 'nombre' }),
    enabled: abierto && puede('sucursales.ver'),
  })

  const form = useForm<FormValues>({
    resolver: zodResolver(editando ? schemaEditar : schemaCrear),
    defaultValues: { name: '', email: '', password: '', rol_id: 0, estado: 'activo', almacenes: [] },
  })

  useEffect(() => {
    if (!abierto) return
    idempotencyKey.current = nuevaIdempotencyKey()
    form.reset({
      name: usuario?.name ?? '',
      email: usuario?.email ?? '',
      password: '',
      password_actual: '',
      rol_id: usuario?.rol?.id ?? 0,
      estado: usuario?.estado ?? 'activo',
      almacenes: usuario?.almacenes ?? [],
    })
  }, [abierto, usuario, form])

  // El propietario trabaja siempre con todos los almacenes.
  const bloqueado = usuario?.es_propietario
  const guardar = useMutation({
    mutationFn: (v: FormValues) => {
      const { almacenes: elegidos, ...resto } = v
      const input = {
        ...resto,
        password: v.password || undefined,
        password_actual: v.password_actual || undefined,
        ...(almacenes.data && !bloqueado && { almacenes: elegidos }),
      }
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
              <Input placeholder="Nombres y apellidos" id="name" {...form.register('name')} />
              <FieldError errors={[errores.name]} />
            </Field>
            <Field data-invalid={!!errores.email}>
              <FieldLabel htmlFor="email">Correo</FieldLabel>
              <Input placeholder="nombre@empresa.com" id="email" type="email" autoComplete="off" {...form.register('email')} />
              <FieldError errors={[errores.email]} />
            </Field>
            <Field data-invalid={!!errores.password}>
              <FieldLabel htmlFor="password">Contraseña</FieldLabel>
              <Input placeholder="Mínimo 8 caracteres" id="password" type="password" autoComplete="new-password" {...form.register('password')} />
              {editando && <FieldDescription>Déjela vacía para no cambiarla.</FieldDescription>}
              <FieldError errors={[errores.password]} />
            </Field>
            {esUnoMismo && (
              <Field data-invalid={!!errores.password_actual}>
                <FieldLabel htmlFor="password_actual">Contraseña actual</FieldLabel>
                <Input id="password_actual" type="password" autoComplete="current-password" {...form.register('password_actual')} />
                <FieldDescription>Necesaria solo si cambia su correo o su contraseña.</FieldDescription>
                <FieldError errors={[errores.password_actual]} />
              </Field>
            )}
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
            {!bloqueado && (almacenes.data?.data.length ?? 0) > 1 && (
              <Field>
                <FieldLabel>Almacenes</FieldLabel>
                <Controller
                  control={form.control}
                  name="almacenes"
                  render={({ field }) => (
                    <div className="grid max-h-40 gap-2 overflow-y-auto sm:grid-cols-2">
                      {almacenes.data!.data.map((a) => (
                        <label key={a.id} className="flex items-center gap-2 text-sm">
                          <Checkbox
                            checked={field.value.includes(a.id)}
                            onCheckedChange={(c) => field.onChange(c ? [...field.value, a.id] : field.value.filter((x) => x !== a.id))}
                          />
                          <span>
                            {a.nombre} <span className="text-muted-foreground">· {a.sucursal.nombre}</span>
                          </span>
                        </label>
                      ))}
                    </div>
                  )}
                />
                <FieldDescription>Sin marcar ninguno, trabaja con todos. Limita desde dónde vende, compra y mueve stock.</FieldDescription>
              </Field>
            )}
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
