import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useQuery } from '@tanstack/react-query'
import { seguridadApi, seguridadKeys } from '../api'
import { CampoSelect } from '@/components/shared/Campos'
import { FormDialog } from '@/components/shared/FormDialog'

const schema = z.object({ usuario_id: z.string().min(1, 'Seleccione un usuario.'), rol_id: z.string().min(1, 'Seleccione un rol.') })

export function DarAccesoDialog({ onCerrar }: { onCerrar: () => void }) {
  const usuarios = useQuery({ queryKey: [...seguridadKeys.usuarios, 'disponibles'], queryFn: seguridadApi.usuariosDisponibles })
  const roles = useQuery({ queryKey: [...seguridadKeys.roles, 'opciones'], queryFn: () => seguridadApi.roles({ per_page: 100, sort: 'name' }) })
  const form = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema), defaultValues: { usuario_id: '', rol_id: '' } })

  return (
    <FormDialog
      form={form}
      queryKey={seguridadKeys.usuarios}
      titulo="Dar acceso a un usuario existente"
      descripcion={
        usuarios.data?.length === 0
          ? 'Todos los usuarios de su cuenta ya tienen acceso a esta empresa.'
          : 'Usuarios de su cuenta que trabajan en otras empresas. Conservan su contraseña.'
      }
      guardar={(v) => seguridadApi.darAcceso(Number(v.usuario_id), Number(v.rol_id))}
      onCerrar={onCerrar}
    >
      <CampoSelect
        control={form.control}
        name="usuario_id"
        label="Usuario"
        opciones={(usuarios.data ?? []).map((u) => ({ value: String(u.id), label: `${u.name} (${u.email})` }))}
        className="sm:col-span-2"
      />
      <CampoSelect
        control={form.control}
        name="rol_id"
        label="Rol en esta empresa"
        opciones={(roles.data?.data ?? []).map((r) => ({ value: String(r.id), label: r.name }))}
        className="sm:col-span-2"
      />
    </FormDialog>
  )
}
