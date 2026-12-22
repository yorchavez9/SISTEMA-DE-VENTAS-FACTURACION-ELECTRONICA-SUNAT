import { useMemo, useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { PencilIcon, PlusIcon, Trash2Icon } from 'lucide-react'
import { catalogoApi, catalogoKeys, type Clasificacion, type Producto, type RecursoClasificacion } from './api'
import { ProductoDialog } from './ProductoDialog'
import { useSesion } from '@/features/auth/sesion-context'
import { BotonImportar } from '@/features/importacion/ImportarDialog'
import { CampoTexto } from '@/components/shared/Campos'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { FormDialog } from '@/components/shared/FormDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { mensajeError } from '@/lib/errors'
import { formatMoneda } from '@/lib/format'
import { FotoProducto } from '@/components/shared/FotoProducto'

/** undefined = cerrado; null = nuevo; T = editar. */
type Edicion<T> = T | null | undefined

const CLASIFICACIONES: { recurso: RecursoClasificacion; titulo: string; nuevo: string }[] = [
  { recurso: 'categorias', titulo: 'Categorías', nuevo: 'Nueva categoría' },
  { recurso: 'marcas', titulo: 'Marcas', nuevo: 'Nueva marca' },
  { recurso: 'listas-precio', titulo: 'Listas de precio', nuevo: 'Nueva lista' },
]

export function ProductosPage() {
  return (
    <>
      <PageHeader titulo="Productos y servicios" descripcion="Catálogo, precios e impuestos de lo que vende." />
      <Tabs defaultValue="productos">
        <TabsList>
          <TabsTrigger value="productos">Productos</TabsTrigger>
          {CLASIFICACIONES.map((c) => (
            <TabsTrigger key={c.recurso} value={c.recurso}>
              {c.titulo}
            </TabsTrigger>
          ))}
        </TabsList>
        <TabsContent value="productos" className="pt-2">
          <Productos />
        </TabsContent>
        {CLASIFICACIONES.map((c) => (
          <TabsContent key={c.recurso} value={c.recurso} className="pt-2">
            <Clasificaciones recurso={c.recurso} nuevo={c.nuevo} />
          </TabsContent>
        ))}
      </Tabs>
    </>
  )
}

function Acciones({ ruta, id, nombre, onEditar }: { ruta: string; id: number; nombre: string; onEditar: () => void }) {
  const { puede } = useSesion()
  const queryClient = useQueryClient()

  return (
    <div className="flex justify-end gap-1">
      {puede('productos.editar') && (
        <Button variant="ghost" size="icon-sm" aria-label={`Editar ${nombre}`} onClick={onEditar}>
          <PencilIcon />
        </Button>
      )}
      {puede('productos.eliminar') && (
        <ConfirmDialog
          trigger={
            <Button variant="ghost" size="icon-sm" aria-label={`Eliminar ${nombre}`}>
              <Trash2Icon />
            </Button>
          }
          titulo={`¿Eliminar "${nombre}"?`}
          descripcion="Esta acción no se puede deshacer."
          textoConfirmar="Eliminar"
          destructivo
          onConfirmar={async () => {
            try {
              await catalogoApi.eliminar(ruta, id)
              toast.success('Eliminado.')
              await queryClient.invalidateQueries({ queryKey: catalogoKeys.todo })
            } catch (e) {
              toast.error(mensajeError(e))
            }
          }}
        />
      )}
    </div>
  )
}

function Productos() {
  const { puede } = useSesion()
  const [edicion, setEdicion] = useState<Edicion<Producto>>()
  const opciones = useQuery({ queryKey: catalogoKeys.opciones, queryFn: catalogoApi.opciones })
  const unidades = opciones.data?.unidades

  const columns = useMemo<DataTableColumn<Producto>[]>(
    () => [
      { id: 'sku', header: 'Código', sortKey: 'sku', cell: ({ row }) => <span className="font-mono text-xs">{row.original.sku}</span> },
      {
        id: 'nombre',
        header: 'Nombre',
        sortKey: 'nombre',
        cell: ({ row: { original: p } }) => (
          <div className="flex items-center gap-3">
            <FotoProducto url={p.imagen_url} nombre={p.nombre} className="size-9 shrink-0 rounded-md" />
            <div className="grid leading-tight">
              <span className="font-medium">{p.nombre}</span>
              <span className="text-muted-foreground text-xs">{[p.categoria?.nombre, p.marca?.nombre].filter(Boolean).join(' · ')}</span>
            </div>
          </div>
        ),
      },
      { id: 'unidad', header: 'Unidad', cell: ({ row }) => unidades?.find((u) => u.value === row.original.unidad)?.label ?? row.original.unidad },
      {
        id: 'precio_venta',
        header: 'Precio',
        sortKey: 'precio_venta',
        cell: ({ row: { original: p } }) => (
          <div className="grid leading-tight tabular-nums">
            {formatMoneda(p.precio_venta)}
            {p.precios.length > 0 && <span className="text-muted-foreground text-xs">+{p.precios.length} por lista</span>}
          </div>
        ),
      },
      {
        id: 'estado',
        header: 'Estado',
        cell: ({ row: { original: p } }) => (
          <div className="flex gap-1">
            <Badge variant={p.activo ? 'default' : 'outline'}>{p.activo ? 'Activo' : 'Inactivo'}</Badge>
            {p.tipo === 'servicio' && <Badge variant="secondary">Servicio</Badge>}
          </div>
        ),
      },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: p } }) => <Acciones ruta="productos" id={p.id} nombre={p.nombre} onEditar={() => setEdicion(p)} />,
      },
    ],
    [unidades],
  )

  return (
    <>
      <DataTable
        queryKey={catalogoKeys.productos}
        fetcher={catalogoApi.productos}
        columns={columns}
        defaultSort="nombre"
        buscador="Buscar por nombre o código…"
        toolbar={
          puede('productos.crear') && (
            <div className="ml-auto flex gap-2">
              <BotonImportar recurso="productos" titulo="Importar productos" queryKey={catalogoKeys.todo} />
              <Button onClick={() => setEdicion(null)} disabled={!opciones.data}>
                <PlusIcon />
                Nuevo
              </Button>
            </div>
          )
        }
      />
      {edicion !== undefined && opciones.data && (
        <ProductoDialog producto={edicion} opciones={opciones.data} onCerrar={() => setEdicion(undefined)} />
      )}
    </>
  )
}

function Clasificaciones({ recurso, nuevo }: { recurso: RecursoClasificacion; nuevo: string }) {
  const { puede } = useSesion()
  const [edicion, setEdicion] = useState<Edicion<Clasificacion>>()
  const columns = useMemo<DataTableColumn<Clasificacion>[]>(
    () => [
      { id: 'nombre', header: 'Nombre', sortKey: 'nombre', cell: ({ row }) => <span className="font-medium">{row.original.nombre}</span> },
      { id: 'productos', header: 'Productos', cell: ({ row }) => row.original.productos_count },
      {
        id: 'acciones',
        header: '',
        cell: ({ row: { original: c } }) => <Acciones ruta={recurso} id={c.id} nombre={c.nombre} onEditar={() => setEdicion(c)} />,
      },
    ],
    [recurso],
  )

  return (
    <>
      <DataTable
        queryKey={catalogoKeys.clasificacion(recurso)}
        fetcher={catalogoApi.clasificacion(recurso)}
        columns={columns}
        defaultSort="nombre"
        toolbar={
          puede('productos.crear') && (
            <Button className="ml-auto" onClick={() => setEdicion(null)}>
              <PlusIcon />
              {nuevo}
            </Button>
          )
        }
      />
      {edicion !== undefined && (
        <ClasificacionDialog recurso={recurso} titulo={edicion ? `Editar ${edicion.nombre}` : nuevo} item={edicion} onCerrar={() => setEdicion(undefined)} />
      )}
    </>
  )
}

const schema = z.object({ nombre: z.string().trim().min(1, 'Campo obligatorio.').max(100) })

function ClasificacionDialog({
  recurso,
  titulo,
  item,
  onCerrar,
}: {
  recurso: RecursoClasificacion
  titulo: string
  item: Clasificacion | null
  onCerrar: () => void
}) {
  const form = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema), defaultValues: { nombre: item?.nombre ?? '' } })

  return (
    <FormDialog
      form={form}
      queryKey={catalogoKeys.todo}
      titulo={titulo}
      descripcion="Se usa al registrar productos."
      guardar={(v) => catalogoApi.guardar(recurso, item?.id ?? null, v)}
      onCerrar={onCerrar}
    >
      <CampoTexto control={form.control} name="nombre" label="Nombre" className="sm:col-span-2" />
    </FormDialog>
  )
}
