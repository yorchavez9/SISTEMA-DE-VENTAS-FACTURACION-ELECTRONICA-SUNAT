import { useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { useFieldArray, useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useQuery } from '@tanstack/react-query'
import { PlusIcon, PrinterIcon, Trash2Icon } from 'lucide-react'
import { z } from 'zod'
import { comprasApi, comprasKeys, ordenesApi, ordenesKeys, type OrdenCompra, type OrdenCompraDetalle } from './api'
import { useSesion } from '@/features/auth/sesion-context'
import { Buscador, BuscadorCliente, type ClienteVenta } from '@/features/ventas/Selectores'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { DataTable, type DataTableColumn } from '@/components/shared/DataTable'
import { FormDialog } from '@/components/shared/FormDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldError, FieldLabel } from '@/components/ui/field'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { mensajeError } from '@/lib/errors'
import { formatCantidad, formatFecha, formatMoneda, hoyLima } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

const ESTADOS: Record<OrdenCompra['estado'], { label: string; variant: 'secondary' | 'default' | 'destructive' }> = {
  emitida: { label: 'Pendiente', variant: 'secondary' },
  recibida: { label: 'Recibida', variant: 'default' },
  anulada: { label: 'Anulada', variant: 'destructive' },
}

const proveedorDe = (o: OrdenCompra): ClienteVenta => ({
  id: o.tercero_id,
  tipo_doc: o.proveedor_num_doc.length === 11 ? '6' : '1',
  num_doc: o.proveedor_num_doc,
  razon_social: o.proveedor_nombre,
})

export function OrdenesCompraPage() {
  const { puede } = useSesion()
  const [params, setParams] = useSearchParams()
  const ver = Number(params.get('ver')) || null
  const [estado, setEstado] = useState('emitida')
  const [editar, setEditar] = useState<OrdenCompraDetalle | 'nueva' | null>(null)

  const columnas: DataTableColumn<OrdenCompra>[] = [
    { id: 'numero', header: 'Orden', sortKey: 'numero', cell: ({ row }) => <span className="font-mono font-medium">{row.original.codigo}</span> },
    {
      header: 'Proveedor',
      cell: ({ row: { original: o } }) => (
        <div className="grid leading-tight">
          <span>{o.proveedor_nombre}</span>
          <span className="text-muted-foreground text-xs">{o.proveedor_num_doc}</span>
        </div>
      ),
    },
    { id: 'fecha_emision', header: 'Emisión', sortKey: 'fecha_emision', cell: ({ row }) => formatFecha(row.original.fecha_emision) },
    { id: 'entrega', header: 'Entrega', cell: ({ row }) => (row.original.fecha_entrega ? formatFecha(row.original.fecha_entrega) : '—') },
    {
      id: 'total',
      header: 'Total',
      sortKey: 'total',
      cell: ({ row: { original: o } }) => (
        <span className="flex items-center gap-2 tabular-nums">
          {formatMoneda(o.total)}
          <Badge variant={ESTADOS[o.estado].variant}>{ESTADOS[o.estado].label}</Badge>
        </span>
      ),
    },
    {
      id: 'acciones',
      header: '',
      cell: ({ row }) => (
        <Button variant="outline" size="sm" onClick={() => setParams({ ver: String(row.original.id) }, { replace: true })}>
          Ver
        </Button>
      ),
    },
  ]

  return (
    <>
      <PageHeader
        titulo="Órdenes de compra"
        descripcion="Pedidos a proveedores. No mueven stock: la mercadería entra al registrar la compra que atiende la orden."
        acciones={
          <Button onClick={() => setEditar('nueva')}>
            <PlusIcon />
            Nueva orden
          </Button>
        }
      />
      <DataTable
        queryKey={ordenesKeys.todo}
        fetcher={ordenesApi.listar}
        columns={columnas}
        defaultSort="-id"
        buscador="Buscar por número o proveedor…"
        filtros={{ estado: estado === 'todos' ? undefined : estado }}
        vacio="No hay órdenes."
        toolbar={
          <Select value={estado} onValueChange={setEstado}>
            <SelectTrigger className="w-40" aria-label="Estado">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="todos">Todas</SelectItem>
              {Object.entries(ESTADOS).map(([value, e]) => (
                <SelectItem key={value} value={value}>
                  {e.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        }
      />
      {ver && (
        <OrdenDialog
          key={ver}
          id={ver}
          puedeRegistrar={puede('compras.crear')}
          onEditar={(o) => setEditar(o)}
          onCerrar={() => setParams({}, { replace: true })}
        />
      )}
      {editar && <OrdenFormDialog orden={editar === 'nueva' ? null : editar} onCerrar={() => setEditar(null)} />}
    </>
  )
}

function OrdenDialog({ id, puedeRegistrar, onEditar, onCerrar }: { id: number; puedeRegistrar: boolean; onEditar: (o: OrdenCompraDetalle) => void; onCerrar: () => void }) {
  const q = useQuery({ queryKey: ordenesKeys.detalle(id), queryFn: () => ordenesApi.ver(id) })
  const [anular, setAnular] = useState(false)
  const o = q.data
  if (o && anular) return <AnularDialog o={o} onCerrar={() => setAnular(false)} />

  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>Orden de compra {o?.codigo}</DialogTitle>
          <DialogDescription>{o ? `${o.proveedor_nombre} · ${o.proveedor_num_doc}` : 'Cargando…'}</DialogDescription>
        </DialogHeader>
        {q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !o ? (
          <Skeleton className="h-40" />
        ) : (
          <div className="grid gap-4 text-sm">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div className="grid gap-1">
                <p>
                  <Badge variant={ESTADOS[o.estado].variant}>{ESTADOS[o.estado].label}</Badge> Emitida el {formatFecha(o.fecha_emision)}
                  {o.usuario && ` por ${o.usuario.name}`}. Llega a {o.almacen.nombre}
                  {o.fecha_entrega && ` el ${formatFecha(o.fecha_entrega)}`}.
                </p>
                {o.compra && (
                  <p>
                    Atendida con la compra{' '}
                    <Link to={`/compras?ver=${o.compra.id}`} className="font-medium underline">
                      {o.compra.numero}
                    </Link>
                    .
                  </p>
                )}
                {o.condiciones && <p>Condiciones: {o.condiciones}</p>}
                {o.observacion && <p className="text-muted-foreground">{o.observacion}</p>}
                {o.motivo_anulacion && <p className="text-destructive">Anulada: {o.motivo_anulacion}</p>}
              </div>
              <div className="flex flex-wrap gap-2">
                <Button size="sm" variant="outline" asChild>
                  <Link to={`/compras/ordenes/${o.id}/imprimir`} target="_blank">
                    <PrinterIcon />
                    Imprimir
                  </Link>
                </Button>
              {o.estado === 'emitida' && (
                <>
                  <Button size="sm" variant="outline" onClick={() => setAnular(true)}>
                    Anular
                  </Button>
                  <Button size="sm" variant="outline" onClick={() => onEditar(o)}>
                    Modificar
                  </Button>
                  {puedeRegistrar && (
                    <Button size="sm" asChild>
                      <Link to={`/compras/nueva?orden=${o.id}`}>Registrar la compra</Link>
                    </Button>
                  )}
                </>
              )}
              </div>
            </div>
            <div className="min-w-0 rounded-lg border">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Producto</TableHead>
                    <TableHead className="text-right">Cantidad</TableHead>
                    <TableHead className="text-right">Precio</TableHead>
                    <TableHead className="text-right">Total</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {o.items.map((i) => (
                    <TableRow key={i.id}>
                      <TableCell>
                        <div className="grid leading-tight">
                          <span>{i.descripcion}</span>
                          <span className="text-muted-foreground font-mono text-xs">{i.codigo}</span>
                        </div>
                      </TableCell>
                      <TableCell className="text-right tabular-nums">
                        {formatCantidad(i.cantidad)} {i.unidad}
                      </TableCell>
                      <TableCell className="text-right tabular-nums">{formatMoneda(i.precio)}</TableCell>
                      <TableCell className="text-right tabular-nums">{formatMoneda(i.total)}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
            <p className="justify-self-end tabular-nums">
              Total con IGV <strong>{formatMoneda(o.total)}</strong>
            </p>
          </div>
        )}
      </DialogContent>
    </Dialog>
  )
}

const decimal = z.string().trim().regex(/^\d{1,9}(\.\d{1,6})?$/, 'Número inválido.')
const schema = z.object({
  tercero_id: z.number({ error: 'Seleccione un proveedor.' }),
  almacen_id: z.string().min(1, 'Seleccione.'),
  fecha_entrega: z.string(),
  condiciones: z.string().trim().max(500),
  observacion: z.string().trim().max(250),
  items: z
    .array(
      z.object({
        producto_id: z.number(),
        codigo: z.string(),
        descripcion: z.string(),
        unidad: z.string(),
        cantidad: decimal.refine((v) => Number(v) > 0, 'Debe ser mayor que cero.'),
        precio: decimal,
      }),
    )
    .min(1, 'Agregue al menos un producto.')
    .max(200, 'Máximo 200 productos.'),
})
type Valores = z.infer<typeof schema>

function OrdenFormDialog({ orden, onCerrar }: { orden: OrdenCompraDetalle | null; onCerrar: () => void }) {
  const opciones = useQuery({ queryKey: comprasKeys.opciones, queryFn: comprasApi.opciones })
  const clave = useRef(nuevaIdempotencyKey())
  const [proveedor, setProveedor] = useState<ClienteVenta | null>(orden && proveedorDe(orden))
  const form = useForm<Valores>({
    resolver: zodResolver(schema),
    defaultValues: {
      tercero_id: orden?.tercero_id,
      almacen_id: orden ? String(orden.almacen_id) : '',
      fecha_entrega: orden?.fecha_entrega ?? '',
      condiciones: orden?.condiciones ?? '',
      observacion: orden?.observacion ?? '',
      items: (orden?.items ?? []).map(({ producto_id, codigo, descripcion, unidad, cantidad, precio }) => ({
        producto_id,
        codigo,
        descripcion,
        unidad,
        cantidad: String(Number(cantidad)),
        precio: String(Number(precio)),
      })),
    },
  })
  const { control } = form
  const items = useFieldArray({ control, name: 'items' })
  const v = useWatch({ control }) as Valores
  const total = v.items.reduce((s, i) => s + Math.round((Number(i.cantidad) || 0) * (Number(i.precio) || 0) * 100) / 100, 0)
  const almacenes = opciones.data?.almacenes ?? []
  const primero = almacenes[0]?.id
  useEffect(() => {
    if (primero && form.getValues('almacen_id') === '') form.setValue('almacen_id', String(primero))
  }, [primero, form])

  return (
    <FormDialog
      form={form}
      queryKey={ordenesKeys.todo}
      titulo={orden ? `Modificar ${orden.codigo}` : 'Nueva orden de compra'}
      descripcion="Precios acordados con IGV. No mueve stock ni genera deuda."
      className="sm:max-w-2xl"
      onCerrar={onCerrar}
      guardar={async (d) => {
        const input = {
          tercero_id: d.tercero_id,
          almacen_id: Number(d.almacen_id),
          fecha_entrega: d.fecha_entrega || null,
          condiciones: d.condiciones || null,
          observacion: d.observacion || null,
          items: d.items.map(({ producto_id, cantidad, precio }) => ({ producto_id, cantidad, precio })),
        }
        return orden ? ordenesApi.actualizar(orden.id, input) : ordenesApi.crear(input, clave.current)
      }}
    >
      <Field data-invalid={!!form.formState.errors.tercero_id} className="sm:col-span-2">
        <FieldLabel htmlFor="proveedor">Proveedor</FieldLabel>
        <BuscadorCliente
          id="proveedor"
          rol="proveedor"
          cliente={proveedor}
          vacio="Seleccione un proveedor"
          onElegir={(t) => {
            setProveedor(t)
            form.setValue('tercero_id', t.id)
            form.clearErrors('tercero_id')
          }}
        />
        <FieldError errors={[form.formState.errors.tercero_id]} />
      </Field>
      <CampoSelect
        control={control}
        name="almacen_id"
        label="Llega al almacén"
        opciones={almacenes.map((a) => ({ value: String(a.id), label: `${a.nombre} (${a.sucursal.nombre})` }))}
      />
      <CampoTexto control={control} name="fecha_entrega" label="Entrega (opcional)" type="date" min={hoyLima()} />
      <div className="grid gap-2 sm:col-span-2">
        {items.fields.map((f, i) => (
          <div key={f.id} className="grid grid-cols-2 items-start gap-2 rounded-lg border p-2 sm:grid-cols-[1fr_7rem_8rem_auto]">
            <div className="col-span-full grid text-sm leading-tight sm:col-span-1">
              <span className="font-medium">{f.descripcion}</span>
              <span className="text-muted-foreground font-mono text-xs">{f.codigo}</span>
            </div>
            <CampoTexto control={control} name={`items.${i}.cantidad`} label={`Cantidad (${f.unidad})`} inputMode="decimal" autoComplete="off" />
            <CampoTexto control={control} name={`items.${i}.precio`} label="Precio con IGV" inputMode="decimal" autoComplete="off" />
            <Button type="button" variant="ghost" size="icon" className="sm:mt-7" aria-label={`Quitar ${f.descripcion}`} onClick={() => items.remove(i)}>
              <Trash2Icon />
            </Button>
          </div>
        ))}
        <FieldError errors={[form.formState.errors.items?.root ?? (form.formState.errors.items as { message?: string } | undefined)]} />
        <div className="flex items-center justify-between gap-2">
          <Buscador
            trigger={
              <Button type="button" variant="outline">
                <PlusIcon />
                Agregar producto
              </Button>
            }
            placeholder="Nombre, código o código de barras"
            queryKey={comprasKeys.productos}
            buscar={(search) => comprasApi.productos({ search, per_page: 20 })}
            excluir={v.items.map((i) => i.producto_id)}
            onElegir={(p) => {
              items.append({ producto_id: p.id, codigo: p.sku, descripcion: p.nombre, unidad: p.unidad, cantidad: '', precio: '' }, { shouldFocus: false })
              form.clearErrors('items')
            }}
            fila={(p) => (
              <div className="grid min-w-0 leading-tight">
                <span className="truncate">{p.nombre}</span>
                <span className="text-muted-foreground text-xs">{p.sku}</span>
              </div>
            )}
          />
          <span className="text-sm tabular-nums">
            Total <strong>{formatMoneda(total)}</strong>
          </span>
        </div>
      </div>
      <CampoTexto control={control} name="condiciones" label="Condiciones (opcional)" placeholder="Pago a 30 días, entrega en tienda…" maxLength={500} className="sm:col-span-2" />
      <CampoTexto control={control} name="observacion" label="Observación interna (opcional)" maxLength={250} className="sm:col-span-2" />
    </FormDialog>
  )
}

const anularSchema = z.object({ motivo: z.string().trim().min(3, 'Explique el motivo.').max(250) })

function AnularDialog({ o, onCerrar }: { o: OrdenCompraDetalle; onCerrar: () => void }) {
  const form = useForm<z.infer<typeof anularSchema>>({ resolver: zodResolver(anularSchema), defaultValues: { motivo: '' } })
  return (
    <FormDialog
      form={form}
      queryKey={ordenesKeys.todo}
      titulo={`Anular ${o.codigo}`}
      descripcion="La orden deja de estar pendiente. No se puede deshacer."
      onCerrar={onCerrar}
      guardar={({ motivo }) => ordenesApi.anular(o.id, motivo)}
    >
      <CampoTexto control={form.control} name="motivo" label="Motivo" maxLength={250} className="sm:col-span-2" autoFocus />
    </FormDialog>
  )
}
