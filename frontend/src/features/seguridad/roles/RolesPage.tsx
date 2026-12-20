import { useMemo, useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { LockIcon, PencilIcon, PlusIcon, Trash2Icon } from 'lucide-react'
import { seguridadApi, seguridadKeys, type Rol } from '../api'
import { Can } from '@/features/auth/guards'
import { useSesion } from '@/features/auth/sesion-context'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'

export function RolesPage() {
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const { puede } = useSesion()
  const [aEliminar, setAEliminar] = useState<Rol | null>(null)

  const columns = useMemo<DataTableColumn<Rol>[]>(
    () => [
      {
        id: 'name',
        header: 'Rol',
        sortKey: 'name',
        cell: ({ row: { original: r } }) => (
          <span className="flex items-center gap-2 font-medium">
            {r.es_administrador && <LockIcon className="text-muted-foreground size-3.5" />}
            {r.name}
          </span>
        ),
      },
      {
        id: 'permisos',
        header: 'Permisos',
        cell: ({ row: { original: r } }) =>
          r.es_administrador ? <Badge>Acceso total</Badge> : <Badge variant="secondary">{r.permisos.length} permisos</Badge>,
      },
      { id: 'usuarios', header: 'Usuarios', cell: ({ row }) => row.original.usuarios_count },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: r } }) =>
          r.es_administrador ? null : (
            <div className="flex justify-end gap-1">
              {puede('roles.editar') && (
                <Button variant="ghost" size="icon-sm" aria-label="Editar" onClick={() => navigate(`/configuracion/roles/${r.id}`)}>
                  <PencilIcon />
                </Button>
              )}
              {puede('roles.eliminar') && (
                <Button
                  variant="ghost"
                  size="icon-sm"
                  aria-label="Eliminar"
                  disabled={r.usuarios_count > 0}
                  title={r.usuarios_count > 0 ? 'Tiene usuarios asignados' : undefined}
                  onClick={() => setAEliminar(r)}
                >
                  <Trash2Icon />
                </Button>
              )}
            </div>
          ),
      },
    ],
    [navigate, puede],
  )

  return (
    <>
      <PageHeader
        titulo="Roles y permisos"
        descripcion="Defina qué puede hacer cada rol en esta empresa. El rol Administrador tiene acceso total."
        acciones={
          <Can permiso="roles.crear">
            <Button asChild>
              <Link to="/configuracion/roles/nuevo">
                <PlusIcon />
                Nuevo rol
              </Link>
            </Button>
          </Can>
        }
      />
      <DataTable queryKey={seguridadKeys.roles} fetcher={seguridadApi.roles} columns={columns} defaultSort="name" buscador="Buscar rol…" />
      <ConfirmDialog
        abierto={aEliminar !== null}
        onAbiertoChange={(v) => !v && setAEliminar(null)}
        titulo="¿Eliminar rol?"
        descripcion={`Se eliminará el rol "${aEliminar?.name ?? ''}".`}
        textoConfirmar="Eliminar"
        destructivo
        onConfirmar={async () => {
          if (!aEliminar) return
          try {
            await seguridadApi.eliminarRol(aEliminar.id)
            toast.success('Rol eliminado.')
            await queryClient.invalidateQueries({ queryKey: seguridadKeys.roles })
          } catch (e) {
            toast.error(mensajeError(e))
          }
        }}
      />
    </>
  )
}
