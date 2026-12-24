import { useMemo, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { PencilIcon, PlusIcon, Trash2Icon } from 'lucide-react'
import { tercerosApi, tercerosKeys, TIPOS_DOC, type Tercero } from './api'
import { TerceroDialog } from './TerceroDialog'
import { useSesion } from '@/features/auth/sesion-context'
import { BotonImportar } from '@/features/importacion/ImportarDialog'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { mensajeError } from '@/lib/errors'

type Rol = 'cliente' | 'proveedor'

export function TercerosPage() {
  const { puede } = useSesion()
  const queryClient = useQueryClient()
  const [rol, setRol] = useState<Rol>('cliente')
  const [edicion, setEdicion] = useState<Tercero | null | undefined>()
  const [aEliminar, setAEliminar] = useState<Tercero | null>(null)
  const editar = puede('terceros.editar')
  const eliminar = puede('terceros.eliminar')

  const columns = useMemo<DataTableColumn<Tercero>[]>(
    () => [
      {
        id: 'documento',
        header: 'Documento',
        sortKey: 'num_doc',
        cell: ({ row: { original: t } }) => (
          <div className="grid leading-tight">
            <span className="tabular-nums">{t.num_doc}</span>
            <span className="text-muted-foreground text-xs">{TIPOS_DOC.find((d) => d.value === t.tipo_doc)?.label}</span>
          </div>
        ),
      },
      {
        id: 'razon_social',
        header: 'Nombre',
        sortKey: 'razon_social',
        // En el teléfono se busca por nombre: es la columna que queda visible.
        movil: 'titulo',
        cell: ({ row: { original: t } }) => (
          <div className="grid leading-tight">
            <span className="font-medium">{t.razon_social}</span>
            {t.nombre_comercial && <span className="text-muted-foreground text-xs">{t.nombre_comercial}</span>}
          </div>
        ),
      },
      { id: 'contacto', header: 'Contacto', cell: ({ row: { original: t } }) => [t.telefono, t.email].filter(Boolean).join(' · ') || '-' },
      {
        id: 'estado',
        header: 'Estado',
        cell: ({ row: { original: t } }) => (
          <div className="flex flex-wrap gap-1">
            <Badge variant={t.activo ? 'default' : 'outline'}>{t.activo ? 'Activo' : 'Inactivo'}</Badge>
            {t.es_cliente && t.es_proveedor && <Badge variant="secondary">Cliente y proveedor</Badge>}
            {t.condicion_ruc && t.condicion_ruc !== 'HABIDO' && <Badge variant="destructive">{t.condicion_ruc}</Badge>}
          </div>
        ),
      },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: t } }) => (
          <div className="flex justify-end gap-1">
            {editar && (
              <Button variant="ghost" size="icon-sm" aria-label={`Editar ${t.razon_social}`} onClick={() => setEdicion(t)}>
                <PencilIcon />
              </Button>
            )}
            {eliminar && (
              <Button variant="ghost" size="icon-sm" aria-label={`Eliminar ${t.razon_social}`} onClick={() => setAEliminar(t)}>
                <Trash2Icon />
              </Button>
            )}
          </div>
        ),
      },
    ],
    [editar, eliminar],
  )

  return (
    <>
      <PageHeader titulo="Clientes y proveedores" descripcion="Personas y empresas con las que opera su negocio." />
      <Tabs value={rol} onValueChange={(v) => setRol(v as Rol)}>
        <TabsList>
          <TabsTrigger value="cliente">Clientes</TabsTrigger>
          <TabsTrigger value="proveedor">Proveedores</TabsTrigger>
        </TabsList>
      </Tabs>
      <DataTable
        key={rol}
        queryKey={tercerosKeys.todo}
        fetcher={tercerosApi.listar}
        filtros={{ rol }}
        columns={columns}
        defaultSort="razon_social"
        buscador="Buscar por nombre o documento…"
        toolbar={
          puede('terceros.crear') && (
            <div className="ml-auto flex gap-2">
              <BotonImportar recurso="terceros" titulo="Importar clientes y proveedores" queryKey={tercerosKeys.todo} />
              <Button onClick={() => setEdicion(null)}>
                <PlusIcon />
                {rol === 'cliente' ? 'Nuevo cliente' : 'Nuevo proveedor'}
              </Button>
            </div>
          )
        }
      />
      {edicion !== undefined && <TerceroDialog tercero={edicion} rol={rol} onCerrar={() => setEdicion(undefined)} />}
      <ConfirmDialog
        abierto={aEliminar !== null}
        onAbiertoChange={(v) => !v && setAEliminar(null)}
        titulo={`¿Eliminar "${aEliminar?.razon_social ?? ''}"?`}
        descripcion={
          aEliminar?.es_cliente && aEliminar.es_proveedor
            ? 'Se eliminará como cliente y como proveedor. Esta acción no se puede deshacer.'
            : 'Esta acción no se puede deshacer.'
        }
        textoConfirmar="Eliminar"
        destructivo
        onConfirmar={async () => {
          if (!aEliminar) return
          try {
            await tercerosApi.eliminar(aEliminar.id)
            toast.success('Eliminado.')
            await queryClient.invalidateQueries({ queryKey: tercerosKeys.todo })
          } catch (e) {
            toast.error(mensajeError(e))
          }
        }}
      />
    </>
  )
}
