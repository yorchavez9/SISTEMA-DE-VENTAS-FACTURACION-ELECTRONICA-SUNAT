import { useMemo, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { MoreHorizontalIcon, PencilIcon, PlusIcon, ShieldOffIcon, UserMinusIcon } from 'lucide-react'
import { seguridadApi, seguridadKeys, type Usuario } from '../api'
import { DarAccesoDialog } from './DarAccesoDialog'
import { UsuarioFormDialog } from './UsuarioFormDialog'
import { Can } from '@/features/auth/guards'
import { useSesion } from '@/features/auth/sesion-context'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { ContrasenaConfirmDialog } from '@/components/shared/ContrasenaConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { mensajeError } from '@/lib/errors'
import { formatFechaHora } from '@/lib/format'

export function UsuariosPage() {
  const queryClient = useQueryClient()
  const { sesion, puede } = useSesion()
  const miId = sesion?.user.id
  const [darAcceso, setDarAcceso] = useState(false)
  const [aQuitar, setAQuitar] = useState<Usuario | null>(null)
  const [sinDosPasos, setSinDosPasos] = useState<Usuario | null>(null)
  const [dialogo, setDialogo] = useState<{ abierto: boolean; usuario: Usuario | null }>({ abierto: false, usuario: null })

  const columns = useMemo<DataTableColumn<Usuario>[]>(
    () => [
      {
        id: 'name',
        header: 'Usuario',
        sortKey: 'name',
        cell: ({ row: { original: u } }) => (
          <div className="grid leading-tight">
            <span className="font-medium">
              {u.name} {u.es_propietario && <Badge variant="secondary">Propietario</Badge>}
            </span>
            <span className="text-muted-foreground text-xs">{u.email}</span>
          </div>
        ),
      },
      { id: 'rol', header: 'Rol', cell: ({ row }) => row.original.rol?.name ?? '-' },
      {
        id: 'estado',
        header: 'Estado',
        cell: ({ row }) => (
          <Badge variant={row.original.estado === 'activo' ? 'default' : 'outline'}>{row.original.estado === 'activo' ? 'Activo' : 'Inactivo'}</Badge>
        ),
      },
      { id: 'ultimo_acceso_at', header: 'Último acceso', cell: ({ row }) => formatFechaHora(row.original.ultimo_acceso_at) },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: u } }) => {
          const esYo = u.id === miId
          if (!puede(['usuarios.editar', 'usuarios.eliminar'])) return null
          return (
            <div className="flex justify-end">
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <Button variant="ghost" size="icon-sm" aria-label="Acciones">
                    <MoreHorizontalIcon />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  {puede('usuarios.editar') && (
                    <DropdownMenuItem onSelect={() => setDialogo({ abierto: true, usuario: u })}>
                      <PencilIcon />
                      Editar
                    </DropdownMenuItem>
                  )}
                  {puede('usuarios.editar') && !esYo && u.dos_pasos && (
                    <DropdownMenuItem onSelect={() => setSinDosPasos(u)}>
                      <ShieldOffIcon />
                      Quitar verificación en dos pasos
                    </DropdownMenuItem>
                  )}
                  {puede('usuarios.eliminar') && !esYo && !u.es_propietario && (
                    <DropdownMenuItem variant="destructive" onSelect={() => setAQuitar(u)}>
                      <UserMinusIcon />
                      Quitar acceso
                    </DropdownMenuItem>
                  )}
                </DropdownMenuContent>
              </DropdownMenu>
            </div>
          )
        },
      },
    ],
    [miId, puede],
  )

  return (
    <>
      <PageHeader
        titulo="Usuarios"
        acciones={
          <Can permiso="usuarios.crear">
            <Button variant="outline" onClick={() => setDarAcceso(true)}>
              Dar acceso a existente
            </Button>
            <Button onClick={() => setDialogo({ abierto: true, usuario: null })}>
              <PlusIcon />
              Nuevo usuario
            </Button>
          </Can>
        }
      />
      <DataTable
        queryKey={seguridadKeys.usuarios}
        fetcher={seguridadApi.usuarios}
        columns={columns}
        defaultSort="name"
        buscador="Buscar por nombre o correo…"
      />
      <ConfirmDialog
        abierto={aQuitar !== null}
        onAbiertoChange={(v) => !v && setAQuitar(null)}
        titulo="¿Quitar acceso a la empresa?"
        descripcion={`${aQuitar?.name ?? ''} ya no podrá ingresar a esta empresa. Su usuario se conserva en la cuenta.`}
        textoConfirmar="Quitar acceso"
        destructivo
        onConfirmar={async () => {
          if (!aQuitar) return
          try {
            await seguridadApi.quitarUsuario(aQuitar.id)
            toast.success('Acceso retirado.')
            await queryClient.invalidateQueries({ queryKey: seguridadKeys.usuarios })
          } catch (e) {
            toast.error(mensajeError(e))
          }
        }}
      />
      {sinDosPasos && (
        <ContrasenaConfirmDialog
          titulo="¿Quitar la verificación en dos pasos?"
          descripcion={`Úselo solo si ${sinDosPasos.name} perdió su teléfono y sus códigos de recuperación, y confirmó que es él. Le llegará un aviso a su correo y deberá volver a activarla.`}
          textoConfirmar="Quitar verificación"
          onCerrar={() => setSinDosPasos(null)}
          onConfirmar={async (password) => {
            await seguridadApi.quitarDosPasos(sinDosPasos.id, password)
            toast.success('Se quitó la verificación en dos pasos.')
            await queryClient.invalidateQueries({ queryKey: seguridadKeys.usuarios })
          }}
        />
      )}
      {darAcceso && <DarAccesoDialog onCerrar={() => setDarAcceso(false)} />}
      <UsuarioFormDialog
        abierto={dialogo.abierto}
        usuario={dialogo.usuario}
        onAbiertoChange={(abierto) => setDialogo((d) => ({ ...d, abierto }))}
      />
    </>
  )
}
