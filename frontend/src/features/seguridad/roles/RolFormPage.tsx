import { useEffect } from 'react'
import { Controller, useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Link, useNavigate, useParams } from 'react-router'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ArrowLeftIcon, Loader2Icon } from 'lucide-react'
import { seguridadApi, seguridadKeys, type PermisoGrupo } from '../api'
import { PageHeader } from '@/components/shared/PageHeader'
import { SinAcceso } from '@/components/shared/SinAcceso'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Field, FieldError, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'

const schema = z.object({
  name: z.string().trim().min(1, 'Ingrese el nombre del rol.').max(60),
  permisos: z.array(z.string()),
})
type FormValues = z.infer<typeof schema>

export function RolFormPage() {
  const { id } = useParams()
  const rolId = id ? Number(id) : null
  const navigate = useNavigate()
  const queryClient = useQueryClient()

  const permisos = useQuery({ queryKey: seguridadKeys.permisos, queryFn: seguridadApi.permisos, staleTime: Infinity })
  const rol = useQuery({ queryKey: seguridadKeys.rol(rolId ?? 0), queryFn: () => seguridadApi.rol(rolId!), enabled: rolId !== null })

  const form = useForm<FormValues>({ resolver: zodResolver(schema), defaultValues: { name: '', permisos: [] } })

  useEffect(() => {
    if (rol.data) form.reset({ name: rol.data.name, permisos: rol.data.permisos })
  }, [rol.data, form])

  const guardar = useMutation({
    mutationFn: (v: FormValues) => (rolId ? seguridadApi.actualizarRol(rolId, v) : seguridadApi.crearRol(v)),
    onSuccess: () => {
      toast.success(rolId ? 'Rol actualizado.' : 'Rol creado.')
      queryClient.invalidateQueries({ queryKey: seguridadKeys.roles })
      navigate('/configuracion/roles')
    },
    onError: (e) => {
      if (!aplicarErroresValidacion(e, form.setError)) toast.error(mensajeError(e))
    },
  })

  if (rol.data?.es_administrador) return <SinAcceso mensaje="El rol Administrador no se puede modificar." />

  const cargando = permisos.isPending || (rolId !== null && rol.isPending)
  const error = permisos.error ?? rol.error

  return (
    <form onSubmit={form.handleSubmit((v) => guardar.mutate(v))} noValidate className="flex flex-col gap-4">
      <PageHeader
        titulo={rolId ? 'Editar rol' : 'Nuevo rol'}
        acciones={
          <>
            <Button variant="outline" asChild>
              <Link to="/configuracion/roles">
                <ArrowLeftIcon />
                Volver
              </Link>
            </Button>
            <Button type="submit" disabled={guardar.isPending || cargando}>
              {guardar.isPending && <Loader2Icon className="animate-spin" />}
              Guardar
            </Button>
          </>
        }
      />

      {error && (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(error)}</AlertDescription>
        </Alert>
      )}

      <Field data-invalid={!!form.formState.errors.name} className="max-w-sm">
        <FieldLabel htmlFor="name">Nombre del rol</FieldLabel>
        <Input placeholder="Ej.: Cajero" id="name" {...form.register('name')} />
        <FieldError errors={[form.formState.errors.name]} />
      </Field>

      {cargando ? (
        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
          {Array.from({ length: 6 }).map((_, i) => (
            <Skeleton key={i} className="h-40" />
          ))}
        </div>
      ) : (
        <Controller
          control={form.control}
          name="permisos"
          render={({ field }) => <MatrizPermisos grupos={permisos.data ?? []} valor={field.value} onChange={field.onChange} />}
        />
      )}
    </form>
  )
}

function MatrizPermisos({ grupos, valor, onChange }: { grupos: PermisoGrupo[]; valor: string[]; onChange: (v: string[]) => void }) {
  const seleccion = new Set(valor)

  const alternar = (nombres: string[], marcar: boolean) => {
    const nuevo = new Set(seleccion)
    nombres.forEach((n) => (marcar ? nuevo.add(n) : nuevo.delete(n)))
    onChange([...nuevo])
  }

  return (
    <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
      {grupos.map((g) => {
        const nombres = g.permisos.map((p) => p.name)
        const marcados = nombres.filter((n) => seleccion.has(n)).length
        const estadoGrupo = marcados === 0 ? false : marcados === nombres.length ? true : 'indeterminate'
        return (
          <Card key={g.modulo} size="sm">
            <CardHeader>
              <CardTitle className="flex items-center gap-2">
                <Checkbox
                  id={`grupo-${g.modulo}`}
                  checked={estadoGrupo}
                  onCheckedChange={(v) => alternar(nombres, v === true)}
                  aria-label={`Seleccionar todo ${g.label}`}
                />
                <label htmlFor={`grupo-${g.modulo}`}>{g.label}</label>
              </CardTitle>
            </CardHeader>
            <CardContent className="grid gap-2">
              {g.permisos.map((p) => (
                <Field key={p.name} orientation="horizontal">
                  <Checkbox id={p.name} checked={seleccion.has(p.name)} onCheckedChange={(v) => alternar([p.name], v === true)} />
                  <FieldLabel htmlFor={p.name} className="font-normal">
                    {p.label}
                  </FieldLabel>
                </Field>
              ))}
            </CardContent>
          </Card>
        )
      })}
    </div>
  )
}
