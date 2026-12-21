import { useRef, useState } from 'react'
import { useNavigate, useParams } from 'react-router'
import { useFieldArray, useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { Loader2Icon, Trash2Icon, UserPlusIcon, XIcon } from 'lucide-react'
import { toast } from 'sonner'
import { z } from 'zod'
import { cotizacionesApi, precioDe, ventasKeys, type CotizacionDetalle, type OpcionesVenta } from './api'
import { ResumenTotales } from './ResumenTotales'
import { BuscadorCliente, BuscadorProductoVenta, type ClienteVenta } from './Selectores'
import { useCalculo } from './use-calculo'
import { useSesion } from '@/features/auth/sesion-context'
import { TerceroDialog } from '@/features/terceros/TerceroDialog'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Field, FieldError, FieldLabel } from '@/components/ui/field'
import { Skeleton } from '@/components/ui/skeleton'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatCantidad, formatMoneda, hoyLima } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

const SIN_LISTA = 'normal'
const cantidad = z.string().trim().regex(/^\d{1,9}(\.\d{1,6})?$/, 'Número inválido.').refine((v) => Number(v) > 0, 'Debe ser mayor que cero.')
const importe = z.string().trim().regex(/^\d{1,9}(\.\d{1,2})?$/, 'Use hasta 2 decimales.')
const schema = z.object({
  tercero_id: z.number().nullable(),
  valida_hasta: z.string().refine((v) => v >= hoyLima(), 'Debe ser hoy o una fecha posterior.'),
  lista_precio_id: z.string(),
  condiciones: z.string().trim().max(500),
  descuento_global: z.object({ tipo: z.enum(['porcentaje', 'monto']), valor: z.union([z.literal(''), importe]) }),
  items: z
    .array(
      z.object({
        producto_id: z.number(),
        sku: z.string(),
        nombre: z.string(),
        unidad: z.string(),
        stock: z.string().nullable(),
        precio_venta: z.string(),
        precios: z.array(z.object({ lista_precio_id: z.number(), cantidad_minima: z.string(), precio: z.string() })),
        cantidad,
        precio_unitario: z.union([z.literal(''), cantidad]),
        descuento: z.union([z.literal(''), importe]),
      }),
    )
    .min(1, 'Agregue al menos un producto.')
    .max(200, 'Máximo 200 productos.'),
})
type Valores = z.infer<typeof schema>

function aEntrada(v: Valores) {
  const lista = v.lista_precio_id === SIN_LISTA ? null : Number(v.lista_precio_id)
  return {
    tercero_id: v.tercero_id,
    lista_precio_id: lista,
    descuento_global: Number(v.descuento_global.valor) > 0 ? v.descuento_global : null,
    items: v.items.map((i) => ({
      producto_id: i.producto_id,
      cantidad: i.cantidad,
      precio_unitario: i.precio_unitario || precioDe(i, lista, i.cantidad),
      descuento: i.descuento || null,
    })),
  }
}

function enDias(n: number): string {
  const f = new Date(`${hoyLima()}T00:00:00Z`)
  f.setUTCDate(f.getUTCDate() + n)
  return f.toISOString().slice(0, 10)
}

export function CotizacionFormPage() {
  const id = Number(useParams().id) || null
  const opciones = useQuery({ queryKey: [...ventasKeys.cotizaciones, 'opciones'], queryFn: cotizacionesApi.opciones })
  const q = useQuery({ queryKey: ventasKeys.cotizacion(id ?? 0), queryFn: () => cotizacionesApi.ver(id ?? 0), enabled: id !== null, staleTime: 0 })
  const error = opciones.error ?? q.error
  const cerrada = q.data && (q.data.situacion === 'facturada' || q.data.situacion === 'descartada')

  return (
    <>
      <PageHeader
        titulo={id ? `Editar cotización ${q.data?.numero ?? ''}` : 'Nueva cotización'}
        descripcion={id ? 'Al guardar vuelve a quedar pendiente.' : 'No reserva stock ni se envía a SUNAT.'}
      />
      {error || cerrada ? (
        <Alert variant="destructive">
          <AlertDescription>{error ? mensajeError(error) : 'Esta cotización ya no se puede editar.'}</AlertDescription>
        </Alert>
      ) : !opciones.data || (id !== null && !(q.data && q.isFetchedAfterMount)) ? (
        <Skeleton className="h-64" />
      ) : (
        <Formulario key={id ?? 'nueva'} listas={opciones.data.listas_precio} c={id ? q.data : undefined} />
      )}
    </>
  )
}

function Formulario({ listas, c }: { listas: OpcionesVenta['listas_precio']; c?: CotizacionDetalle }) {
  const { puede } = useSesion()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const clave = useRef(nuevaIdempotencyKey())
  const [cliente, setCliente] = useState<ClienteVenta | null>(
    c?.tercero_id ? { id: c.tercero_id, tipo_doc: c.cliente_tipo_doc, num_doc: c.cliente_num_doc, razon_social: c.cliente_nombre } : null,
  )
  const [nuevoCliente, setNuevoCliente] = useState(false)
  const form = useForm<Valores>({
    resolver: zodResolver(schema),
    defaultValues: {
      tercero_id: c?.tercero_id ?? null,
      valida_hasta: c && c.valida_hasta >= hoyLima() ? c.valida_hasta.slice(0, 10) : enDias(15),
      lista_precio_id: SIN_LISTA,
      condiciones: c?.condiciones ?? '',
      descuento_global: { tipo: 'porcentaje', valor: '' },
      items: (c?.items ?? []).map((i) => ({
        producto_id: i.producto_id,
        sku: i.codigo,
        nombre: i.descripcion,
        unidad: i.unidad,
        stock: null,
        precio_venta: i.precio_unitario,
        precios: [],
        cantidad: String(Number(i.cantidad)),
        precio_unitario: String(Number(i.precio_unitario)),
        descuento: Number(i.descuento) > 0 ? i.descuento : '',
      })),
    },
  })
  const { control } = form
  const items = useFieldArray({ control, name: 'items' })
  const v = useWatch({ control }) as Valores
  const errores = form.formState.errors
  const lista = v.lista_precio_id === SIN_LISTA ? null : Number(v.lista_precio_id)
  const calculable = schema.shape.items.safeParse(v.items).success && schema.shape.descuento_global.safeParse(v.descuento_global).success
  const { totales, alDia, error: errorCalculo } = useCalculo(calculable ? { ...aEntrada(v), tercero_id: null } : null, 'cotizacion')

  const elegirCliente = (t: ClienteVenta | null) => {
    setCliente(t)
    form.setValue('tercero_id', t?.id ?? null)
  }

  const m = useMutation({
    mutationFn: (d: Valores) =>
      cotizacionesApi.guardar(c?.id ?? null, { ...aEntrada(d), valida_hasta: d.valida_hasta, condiciones: d.condiciones || null }, clave.current),
    onSuccess: (r) => {
      queryClient.invalidateQueries({ queryKey: ventasKeys.todo })
      toast.success(`Cotización ${r.numero} guardada.`)
      navigate(`/ventas/cotizaciones?ver=${r.id}`)
    },
    onError: (e) => {
      // Rechazada: al corregir es otra. Sin respuesta (o error 5xx) se conserva la clave, para no crear dos.
      if (isAxiosError(e) && e.response && e.response.status < 500 && e.response.status !== 409) clave.current = nuevaIdempotencyKey()
      aplicarErroresValidacion(e, form.setError)
      toast.error(mensajeError(e))
    },
  })

  return (
    <>
      <form onSubmit={form.handleSubmit((d) => m.mutate(d))} noValidate className="grid items-start gap-4 lg:grid-cols-[1fr_20rem]">
        <div className="grid min-w-0 gap-4">
          <Card>
            <CardContent className="grid gap-4 sm:grid-cols-2">
              <Field data-invalid={!!errores.tercero_id} className="sm:col-span-2">
                <FieldLabel htmlFor="cliente">Cliente</FieldLabel>
                <div className="flex gap-2">
                  <BuscadorCliente id="cliente" cliente={cliente} vacio="Sin cliente" onElegir={elegirCliente} />
                  {cliente && (
                    <Button type="button" variant="ghost" size="icon" aria-label="Quitar cliente" onClick={() => elegirCliente(null)}>
                      <XIcon />
                    </Button>
                  )}
                  {puede('terceros.crear') && (
                    <Button type="button" variant="outline" size="icon" aria-label="Nuevo cliente" onClick={() => setNuevoCliente(true)}>
                      <UserPlusIcon />
                    </Button>
                  )}
                </div>
                <FieldError errors={[errores.tercero_id]} />
              </Field>
              <CampoTexto control={control} name="valida_hasta" label="Válida hasta" type="date" min={hoyLima()} />
              {listas.length > 0 && (
                <CampoSelect
                  control={control}
                  name="lista_precio_id"
                  label="Precios"
                  opciones={[{ value: SIN_LISTA, label: 'Precio normal' }, ...listas.map((l) => ({ value: String(l.id), label: l.nombre }))]}
                />
              )}
              <CampoTexto
                control={control}
                name="condiciones"
                label="Condiciones (se imprimen)"
                maxLength={500}
                placeholder="Forma de pago, plazo de entrega, garantía…"
                className="sm:col-span-2"
              />
            </CardContent>
          </Card>
          <Card>
            <CardHeader>
              <CardTitle>Productos</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-3">
              {items.fields.map((f, i) => {
                const fila = v.items[i]
                return (
                  <div key={f.id} className="grid grid-cols-[1fr_1fr_auto] items-start gap-2 rounded-lg border p-3 xl:grid-cols-[1fr_6rem_7rem_7rem_6rem_auto]">
                    <div className="col-span-full grid text-sm leading-tight xl:col-span-1">
                      <span className="font-medium">{f.nombre}</span>
                      <span className="text-muted-foreground text-xs">
                        {f.sku}
                        {f.stock !== null && ` · Hay ${formatCantidad(f.stock)} ${f.unidad}`}
                      </span>
                      <FieldError errors={[errores.items?.[i]?.producto_id]} />
                    </div>
                    <CampoTexto control={control} name={`items.${i}.cantidad`} label="Cantidad" inputMode="decimal" autoComplete="off" />
                    <CampoTexto
                      control={control}
                      name={`items.${i}.precio_unitario`}
                      label="Precio"
                      inputMode="decimal"
                      autoComplete="off"
                      placeholder={fila ? String(Number(precioDe(fila, lista, fila.cantidad))) : undefined}
                    />
                    <Button type="button" variant="ghost" size="icon" className="mt-7 xl:order-last" aria-label={`Quitar ${f.nombre}`} onClick={() => items.remove(i)}>
                      <Trash2Icon />
                    </Button>
                    {puede('ventas.descuento_extra') ? (
                      <CampoTexto control={control} name={`items.${i}.descuento`} label="Dscto. sin IGV" inputMode="decimal" autoComplete="off" placeholder="0.00" />
                    ) : (
                      <span className="hidden xl:block" />
                    )}
                    <div className="grid gap-2 text-right text-sm">
                      <span className="text-muted-foreground">Total</span>
                      <span className="font-medium tabular-nums">{alDia && totales?.lineas[i] ? formatMoneda(totales.lineas[i]) : '…'}</span>
                    </div>
                  </div>
                )
              })}
              <FieldError errors={[errores.items?.root ?? (errores.items as { message?: string } | undefined)]} />
              <BuscadorProductoVenta
                almacenId={null}
                excluir={v.items.map((i) => i.producto_id)}
                onElegir={(p) => {
                  form.clearErrors('items')
                  items.append(
                    {
                      producto_id: p.id,
                      sku: p.sku,
                      nombre: p.nombre,
                      unidad: p.unidad,
                      stock: p.stock,
                      precio_venta: p.precio_venta,
                      precios: p.precios,
                      cantidad: '1',
                      precio_unitario: '',
                      descuento: '',
                    },
                    { shouldFocus: false },
                  )
                }}
              />
              <p className="text-muted-foreground text-xs">Los precios incluyen IGV. Deje el precio vacío para usar el sugerido.</p>
            </CardContent>
          </Card>
        </div>
        <Card className="lg:sticky lg:top-18">
          <CardHeader>
            <CardTitle>Resumen</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-4">
            {errorCalculo ? (
              <Alert variant="destructive">
                <AlertDescription>{mensajeError(errorCalculo)}</AlertDescription>
              </Alert>
            ) : totales ? (
              <ResumenTotales t={totales} />
            ) : (
              <p className="text-muted-foreground text-sm">Agregue productos para ver el total.</p>
            )}
            {puede('ventas.descuento_extra') && (
              <div className="grid grid-cols-[1fr_7rem] items-start gap-2">
                <CampoTexto control={control} name="descuento_global.valor" label="Descuento al total" inputMode="decimal" autoComplete="off" placeholder="0" />
                <CampoSelect
                  control={control}
                  name="descuento_global.tipo"
                  label="En"
                  opciones={[
                    { value: 'porcentaje', label: '%' },
                    { value: 'monto', label: 'S/' },
                  ]}
                />
              </div>
            )}
            <Button type="submit" size="lg" disabled={m.isPending || (items.fields.length > 0 && !alDia)}>
              {m.isPending && <Loader2Icon className="animate-spin" />}
              Guardar cotización
            </Button>
          </CardContent>
        </Card>
      </form>
      {nuevoCliente && <TerceroDialog tercero={null} rol="cliente" onGuardado={elegirCliente} onCerrar={() => setNuevoCliente(false)} />}
    </>
  )
}
