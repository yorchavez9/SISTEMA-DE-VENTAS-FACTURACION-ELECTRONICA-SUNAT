import { useRef, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { useFieldArray, useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { Loader2Icon, PlusIcon, Trash2Icon, UserPlusIcon } from 'lucide-react'
import { toast } from 'sonner'
import { z } from 'zod'
import { comprasApi, comprasKeys, FACTURA_COMPRA, ordenesApi, ordenesKeys, TIPOS_COMPRA, type OpcionesCompra, type OrdenCompraDetalle } from './api'
import { cajaKeys, METODOS } from '@/features/caja/api'
import { catalogoKeys } from '@/features/catalogo/api'
import { inventarioKeys } from '@/features/inventario/api'
import { useSesion } from '@/features/auth/sesion-context'
import { TerceroDialog } from '@/features/terceros/TerceroDialog'
import type { Tercero } from '@/features/terceros/api'
import { Buscador, BuscadorCliente, type ClienteVenta } from '@/features/ventas/Selectores'
import { CampoCheck, CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Field, FieldError, FieldLabel } from '@/components/ui/field'
import { Skeleton } from '@/components/ui/skeleton'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatMoneda, hoyLima } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

const SIN_PAGO = 'pendiente'
const decimal = z.string().trim().regex(/^\d{1,9}(\.\d{1,6})?$/, 'Número inválido.')
const schema = z
  .object({
    almacen_id: z.string().min(1, 'Seleccione.'),
    tercero_id: z.number({ error: 'Seleccione un proveedor.' }),
    tipo_comprobante: z.string(),
    serie: z.string().trim().regex(/^[A-Za-z0-9]{1,4}$/, 'Hasta 4 letras o números.'),
    correlativo: z.string().trim().regex(/^(?=.{1,10}$)0*[1-9]\d*$/, 'Solo números, hasta 10 cifras.'),
    fecha_emision: z.string().min(1, 'Indique la fecha.').refine((v) => v <= hoyLima(), 'No puede ser una fecha futura.'),
    forma_pago: z.enum(['contado', 'credito']),
    fecha_vencimiento: z.string(),
    credito_fiscal: z.boolean(),
    tasa_igv: z.string(),
    precios_con_igv: z.boolean(),
    pago: z.string(),
    referencia: z.string().trim().max(50),
    observacion: z.string().trim().max(250),
    total_documento: z.string().trim().regex(/^\d{1,9}(\.\d{1,2})?$/, 'Use hasta 2 decimales.'),
    items: z
      .array(
        z.object({
          producto_id: z.number(),
          sku: z.string(),
          nombre: z.string(),
          unidad: z.string(),
          cantidad: decimal.refine((v) => Number(v) > 0, 'Debe ser mayor que cero.'),
          precio: decimal,
          gravado: z.boolean(),
        }),
      )
      .min(1, 'Agregue al menos un producto.')
      .max(200, 'Máximo 200 productos.'),
  })
  .superRefine((v, ctx) => {
    if (v.forma_pago === 'credito' && v.fecha_vencimiento < v.fecha_emision)
      ctx.addIssue({ code: 'custom', path: ['fecha_vencimiento'], message: v.fecha_vencimiento ? 'Es anterior a la emisión.' : 'Indique la fecha.' })
  })
type Valores = z.infer<typeof schema>

const redondear = (n: number) => Math.round((n + Number.EPSILON) * 100) / 100

/** Igual que el servidor, que es quien decide. */
function sumar(v: Pick<Valores, 'items' | 'tasa_igv' | 'precios_con_igv'>) {
  let valor = 0
  let igv = 0
  for (const i of v.items) {
    const importe = redondear((Number(i.cantidad) || 0) * (Number(i.precio) || 0))
    const tasa = i.gravado ? Number(v.tasa_igv) / 100 : 0
    const base = v.precios_con_igv ? redondear(importe / (1 + tasa)) : importe
    valor += base
    igv += v.precios_con_igv ? importe - base : redondear(importe * tasa)
  }
  return { valor: redondear(valor), igv: redondear(igv), total: redondear(valor + igv) }
}

export function NuevaCompraPage() {
  const q = useQuery({ queryKey: comprasKeys.opciones, queryFn: comprasApi.opciones, staleTime: 0, gcTime: 0 })
  const ordenId = Number(useSearchParams()[0].get('orden')) || null
  const orden = useQuery({ queryKey: ordenesKeys.detalle(ordenId ?? 0), queryFn: () => ordenesApi.ver(ordenId!), enabled: ordenId !== null, staleTime: 0 })
  const error = q.error ?? orden.error
  return (
    <>
      <PageHeader titulo="Registrar compra" descripcion="Copie los datos del comprobante del proveedor. Solo en soles." />
      {error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(error)}</AlertDescription>
        </Alert>
      ) : !q.data || (ordenId !== null && !orden.data) ? (
        <Skeleton className="h-64" />
      ) : q.data.almacenes.length === 0 ? (
        <Alert>
          <AlertDescription>
            Necesita un almacén activo.{' '}
            <Link to="/configuracion/sucursales" className="font-medium underline">
              Ir a sucursales
            </Link>
          </AlertDescription>
        </Alert>
      ) : (
        <Formulario o={q.data} orden={orden.data?.estado === 'emitida' ? orden.data : null} />
      )}
    </>
  )
}

/** Con una orden pendiente, parte de su proveedor, almacén y productos, y la cierra al registrarse. */
function Formulario({ o, orden }: { o: OpcionesCompra; orden: OrdenCompraDetalle | null }) {
  const { puede } = useSesion()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const clave = useRef(nuevaIdempotencyKey())
  const [proveedor, setProveedor] = useState<ClienteVenta | null>(
    orden && { id: orden.tercero_id, tipo_doc: orden.proveedor_num_doc.length === 11 ? '6' : '1', num_doc: orden.proveedor_num_doc, razon_social: orden.proveedor_nombre },
  )
  const [nuevo, setNuevo] = useState(false)
  const form = useForm<Valores>({
    resolver: zodResolver(schema),
    defaultValues: {
      tercero_id: orden?.tercero_id,
      almacen_id: String(o.almacenes.find((a) => a.id === orden?.almacen_id)?.id ?? o.almacenes[0].id),
      tipo_comprobante: FACTURA_COMPRA,
      serie: '',
      correlativo: '',
      fecha_emision: hoyLima(),
      forma_pago: 'contado',
      fecha_vencimiento: '',
      credito_fiscal: o.credito_fiscal,
      tasa_igv: '18',
      precios_con_igv: true,
      pago: SIN_PAGO,
      referencia: '',
      observacion: '',
      total_documento: '',
      items: (orden?.items ?? []).map((i) => ({
        producto_id: i.producto_id,
        sku: i.codigo,
        nombre: i.descripcion,
        unidad: i.unidad,
        gravado: i.gravado,
        cantidad: String(Number(i.cantidad)),
        precio: String(Number(i.precio)),
      })),
    },
  })
  const { control } = form
  const items = useFieldArray({ control, name: 'items' })
  const v = useWatch({ control }) as Valores
  const suma = sumar(v)
  const diferencia = redondear((Number(v.total_documento) || 0) - suma.total)
  const conCreditoFiscal = o.credito_fiscal && v.tipo_comprobante === FACTURA_COMPRA
  const errores = form.formState.errors

  const m = useMutation({
    mutationFn: ({ pago, referencia, items, ...d }: Valores) =>
      comprasApi.registrar(
        {
          ...d,
          almacen_id: Number(d.almacen_id),
          credito_fiscal: conCreditoFiscal && d.credito_fiscal,
          fecha_vencimiento: d.forma_pago === 'credito' ? d.fecha_vencimiento : null,
          observacion: d.observacion || null,
          orden_compra_id: orden?.id ?? null,
          pago: d.forma_pago === 'contado' && pago !== SIN_PAGO ? { metodo: pago, referencia: referencia || null } : null,
          items: items.map(({ producto_id, cantidad, precio, gravado }) => ({ producto_id, cantidad, precio, gravado })),
        },
        clave.current,
      ),
    onSuccess: (c) => {
      for (const queryKey of [comprasKeys.todo, inventarioKeys.todo, cajaKeys.todo, catalogoKeys.productos]) queryClient.invalidateQueries({ queryKey })
      toast.success(`Compra ${c.numero} registrada.`)
      navigate(`/compras?ver=${c.id}`)
    },
    onError: (e) => {
      // Rechazada: al corregir es otra compra. Sin respuesta (o error 5xx) se conserva la clave, para no registrar dos veces.
      if (isAxiosError(e) && e.response && e.response.status < 500 && e.response.status !== 409) clave.current = nuevaIdempotencyKey()
      aplicarErroresValidacion(e, form.setError)
      toast.error(mensajeError(e))
    },
  })

  const elegirProveedor = (t: Tercero) => {
    setProveedor(t)
    form.setValue('tercero_id', t.id)
    form.clearErrors('tercero_id')
  }

  return (
    <>
      {orden && (
        <Alert className="mb-4">
          <AlertDescription>
            Atiende la orden {orden.codigo}: revise cantidades y precios contra el comprobante del proveedor. Al registrarla, la orden queda recibida.
          </AlertDescription>
        </Alert>
      )}
      <form onSubmit={form.handleSubmit((d) => m.mutate(d))} noValidate className="grid items-start gap-4 lg:grid-cols-[1fr_20rem]">
        <div className="grid min-w-0 gap-4">
          <Card>
            <CardContent className="grid gap-4 sm:grid-cols-2">
              <Field data-invalid={!!errores.tercero_id} className="sm:col-span-2">
                <FieldLabel htmlFor="proveedor">Proveedor</FieldLabel>
                <div className="flex gap-2">
                  <BuscadorCliente id="proveedor" rol="proveedor" cliente={proveedor} vacio="Seleccione un proveedor" onElegir={elegirProveedor} />
                  {puede('terceros.crear') && (
                    <Button type="button" variant="outline" size="icon" aria-label="Nuevo proveedor" onClick={() => setNuevo(true)}>
                      <UserPlusIcon />
                    </Button>
                  )}
                </div>
                <FieldError errors={[errores.tercero_id]} />
              </Field>
              <CampoSelect
                control={control}
                name="tipo_comprobante"
                label="Comprobante"
                opciones={Object.entries(TIPOS_COMPRA).map(([value, label]) => ({ value, label }))}
              />
              <div className="grid grid-cols-[6rem_1fr] gap-2">
                <CampoTexto control={control} name="serie" label="Serie" placeholder="F001" maxLength={4} autoComplete="off" />
                <CampoTexto control={control} name="correlativo" label="Número" inputMode="numeric" maxLength={10} autoComplete="off" placeholder="Ej.: 123" />
              </div>
              <CampoTexto control={control} name="fecha_emision" label="Fecha de emisión" type="date" max={hoyLima()} />
              <CampoSelect
                control={control}
                name="almacen_id"
                label="Entra al almacén"
                opciones={o.almacenes.map((a) => ({ value: String(a.id), label: `${a.nombre} (${a.sucursal.nombre})` }))}
              />
            </CardContent>
          </Card>
          <Card>
            <CardHeader>
              <CardTitle>Productos</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-3">
              <CampoCheck control={control} name="precios_con_igv" label="Los precios que escribo incluyen IGV" />
              {items.fields.map((f, i) => (
                <div key={f.id} className="grid grid-cols-2 items-start gap-2 panel rounded-lg p-3 sm:grid-cols-[1fr_7rem_8rem_auto]">
                  <div className="col-span-full grid gap-2 text-sm leading-tight sm:col-span-1">
                    <span className="font-medium">{f.nombre}</span>
                    <span className="text-muted-foreground font-mono text-xs">{f.sku}</span>
                    <CampoCheck control={control} name={`items.${i}.gravado`} label="Con IGV" />
                  </div>
                  <CampoTexto control={control} name={`items.${i}.cantidad`} label={`Cantidad (${f.unidad})`} inputMode="decimal" autoComplete="off" />
                  <CampoTexto control={control} name={`items.${i}.precio`} label="Precio unit." inputMode="decimal" autoComplete="off" />
                  <Button type="button" variant="ghost" size="icon" className="sm:mt-7" aria-label={`Quitar ${f.nombre}`} onClick={() => items.remove(i)}>
                    <Trash2Icon />
                  </Button>
                </div>
              ))}
              <FieldError errors={[errores.items?.root ?? (errores.items as { message?: string } | undefined)]} />
              <Buscador
                trigger={
                  <Button type="button" variant="outline" className="justify-self-start">
                    <PlusIcon />
                    Agregar producto
                  </Button>
                }
                placeholder="Nombre, código o código de barras"
                queryKey={comprasKeys.productos}
                buscar={(search) => comprasApi.productos({ search, per_page: 20 })}
                excluir={v.items.map((i) => i.producto_id)}
                onElegir={(p) => {
                  items.append({ producto_id: p.id, sku: p.sku, nombre: p.nombre, unidad: p.unidad, gravado: p.gravado, cantidad: '', precio: '' }, { shouldFocus: false })
                  form.clearErrors('items')
                }}
                fila={(p) => (
                  <div className="grid min-w-0 leading-tight">
                    <span className="truncate">{p.nombre}</span>
                    <span className="text-muted-foreground text-xs">
                      {p.sku} · {p.tipo === 'servicio' ? 'Servicio' : p.unidad}
                    </span>
                  </div>
                )}
              />
            </CardContent>
          </Card>
        </div>
        <Card>
          <CardContent className="grid gap-4">
            <CampoSelect
              control={control}
              name="tasa_igv"
              label="IGV del comprobante"
              opciones={[
                { value: '18', label: '18 %' },
                { value: '10.5', label: '10.5 % (restaurantes y hoteles MYPE)' },
              ]}
            />
            {conCreditoFiscal && (
              <CampoCheck control={control} name="credito_fiscal" label="Usar el IGV como crédito fiscal" descripcion="Si lo usa, el IGV no se suma al costo." />
            )}
            <CampoSelect
              control={control}
              name="forma_pago"
              label="Forma de pago"
              opciones={[
                { value: 'contado', label: 'Al contado' },
                { value: 'credito', label: 'Al crédito' },
              ]}
            />
            {v.forma_pago === 'credito' ? (
              <CampoTexto control={control} name="fecha_vencimiento" label="Vence el" type="date" min={v.fecha_emision} />
            ) : o.puede_pagar ? (
              <>
                <CampoSelect
                  control={control}
                  name="pago"
                  label="Pago"
                  opciones={[{ value: SIN_PAGO, label: 'Lo registro después' }, ...Object.entries(METODOS).map(([value, label]) => ({ value, label: `${label}, de mi caja` }))]}
                />
                {v.pago !== SIN_PAGO && <CampoTexto control={control} name="referencia" label="N.º de operación (opcional)" maxLength={50} />}
              </>
            ) : (
              <p className="text-muted-foreground text-xs">Quedará en Cuentas por pagar. Para pagarla desde aquí necesita un turno de caja abierto y permiso de pagos.</p>
            )}
            <CampoTexto control={control} name="observacion" label="Observación (opcional)" maxLength={250} />
            <dl className="grid grid-cols-2 gap-1 text-sm tabular-nums">
              <dt className="text-muted-foreground">Valor</dt>
              <dd className="text-right">{formatMoneda(suma.valor)}</dd>
              <dt className="text-muted-foreground">IGV</dt>
              <dd className="text-right">{formatMoneda(suma.igv)}</dd>
              <dt className="font-medium">Calculado</dt>
              <dd className="text-right font-medium">{formatMoneda(suma.total)}</dd>
            </dl>
            <CampoTexto
              control={control}
              name="total_documento"
              label="Total del comprobante (S/)"
              inputMode="decimal"
              autoComplete="off"
              descripcion={
                v.total_documento === '' || diferencia === 0
                  ? 'Escríbalo como figura en el papel.'
                  : Math.abs(diferencia) <= 1
                    ? `Se registrará ${formatMoneda(diferencia)} de redondeo.`
                    : `No coincide: hay ${formatMoneda(diferencia)} de diferencia.`
              }
            />
            <Button type="submit" size="lg" disabled={m.isPending}>
              {m.isPending && <Loader2Icon className="animate-spin" />}
              Registrar compra
            </Button>
          </CardContent>
        </Card>
      </form>
      {nuevo && <TerceroDialog tercero={null} rol="proveedor" onGuardado={elegirProveedor} onCerrar={() => setNuevo(false)} />}
    </>
  )
}
