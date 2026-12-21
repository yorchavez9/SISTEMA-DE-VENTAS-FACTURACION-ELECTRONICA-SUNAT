import { useRef, useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { useFieldArray, useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { Trash2Icon, UserPlusIcon, XIcon } from 'lucide-react'
import { toast } from 'sonner'
import { z } from 'zod'
import { FACTURA, precioDe, TIPOS_COMPROBANTE, ventasApi, ventasKeys, type OpcionesVenta } from './api'
import { ResumenTotales } from './ResumenTotales'
import { BuscadorCliente, BuscadorProductoVenta } from './Selectores'
import { useSesion } from '@/features/auth/sesion-context'
import { inventarioKeys } from '@/features/inventario/api'
import type { Tercero } from '@/features/terceros/api'
import { TerceroDialog } from '@/features/terceros/TerceroDialog'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Field, FieldError, FieldLabel } from '@/components/ui/field'
import { Skeleton } from '@/components/ui/skeleton'
import { useDebounce } from '@/hooks/use-debounce'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatCantidad, formatMoneda, hoyLima } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

const SIN_LISTA = 'normal'
const cantidad = z.string().regex(/^\d{1,9}(\.\d{1,6})?$/, 'Número inválido.').refine((v) => Number(v) > 0, 'Debe ser mayor que cero.')
const importe = z.string().regex(/^\d{1,9}(\.\d{1,2})?$/, 'Use hasta 2 decimales.')

const schema = z.object({
  serie_id: z.string().min(1, 'Seleccione.'),
  almacen_id: z.string().min(1, 'Seleccione.'),
  lista_precio_id: z.string(),
  tercero_id: z.number().nullable(),
  envio_modo: z.enum(['individual', 'resumen']),
  forma_pago: z.enum(['contado', 'credito']),
  observacion: z.string().trim().max(250),
  items: z
    .array(
      z.object({
        producto_id: z.number(),
        sku: z.string(),
        nombre: z.string(),
        unidad: z.string(),
        stock: z.string().nullable(),
        almacen_stock: z.number(),
        precio_venta: z.string(),
        precios: z.array(z.object({ lista_precio_id: z.number(), cantidad_minima: z.string(), precio: z.string() })),
        cantidad,
        precio_unitario: z.union([z.literal(''), cantidad]),
        descuento: z.union([z.literal(''), importe]),
      }),
    )
    .min(1, 'Agregue al menos un producto.')
    .max(200, 'Máximo 200 productos.'),
  cuotas: z.array(z.object({ monto: importe, fecha_pago: z.string().min(1, 'Indique la fecha.') })),
})
type FormValues = z.infer<typeof schema>

function aEntrada(v: FormValues) {
  const lista = v.lista_precio_id === SIN_LISTA ? null : Number(v.lista_precio_id)
  return {
    serie_id: Number(v.serie_id),
    almacen_id: Number(v.almacen_id),
    lista_precio_id: lista,
    tercero_id: v.tercero_id,
    forma_pago: v.forma_pago,
    observacion: v.observacion.trim() || null,
    items: v.items.map((i) => ({
      producto_id: i.producto_id,
      cantidad: i.cantidad,
      precio_unitario: i.precio_unitario || precioDe(i, lista, i.cantidad),
      descuento: i.descuento || null,
    })),
    cuotas: v.forma_pago === 'credito' ? v.cuotas : [],
  }
}

/** Fecha de hoy en Lima más n días, AAAA-MM-DD. */
function enDias(n: number): string {
  const f = new Date(`${hoyLima()}T00:00:00Z`)
  f.setUTCDate(f.getUTCDate() + n)
  return f.toISOString().slice(0, 10)
}

export function NuevaVentaPage() {
  const opciones = useQuery({ queryKey: ventasKeys.opciones, queryFn: ventasApi.opciones, staleTime: 0 })
  const o = opciones.data

  return (
    <>
      <PageHeader titulo="Nueva venta" descripcion="Emite una factura o boleta y descuenta el stock." />
      {opciones.error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(opciones.error)}</AlertDescription>
        </Alert>
      ) : !o ? (
        <Skeleton className="h-64" />
      ) : !o.puede_emitir ? null : o.series.length === 0 || o.almacenes.length === 0 ? (
        <Alert>
          <AlertDescription>
            Para emitir necesita un almacén activo y una serie de factura o boleta sincronizada con la API.{' '}
            <Link to="/configuracion/sucursales" className="font-medium underline">
              Ir a sucursales y series
            </Link>
          </AlertDescription>
        </Alert>
      ) : (
        <Formulario opciones={o} />
      )}
    </>
  )
}

function Formulario({ opciones: o }: { opciones: OpcionesVenta }) {
  const { puede } = useSesion()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const clave = useRef(nuevaIdempotencyKey())
  const [cliente, setCliente] = useState<Tercero | null>(null)
  const [nuevoCliente, setNuevoCliente] = useState(false)
  const [porConfirmar, setPorConfirmar] = useState<FormValues | null>(null)

  const almacenesDe = (serieId: string) => {
    const sucursal = o.series.find((s) => String(s.id) === serieId)?.sucursal_id
    return o.almacenes.filter((a) => a.sucursal_id === sucursal)
  }
  const serieInicial = String((o.series.find((s) => s.tipo_comprobante !== FACTURA) ?? o.series[0]).id)
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: {
      serie_id: serieInicial,
      almacen_id: String(almacenesDe(serieInicial)[0]?.id ?? ''),
      lista_precio_id: SIN_LISTA,
      tercero_id: null,
      envio_modo: o.boleta_envio,
      forma_pago: 'contado',
      observacion: '',
      items: [],
      cuotas: [],
    },
  })
  const { control, setValue } = form
  const items = useFieldArray({ control, name: 'items' })
  const cuotas = useFieldArray({ control, name: 'cuotas' })
  const v = useWatch({ control }) as FormValues
  const errores = form.formState.errors
  const factura = o.series.find((s) => String(s.id) === v.serie_id)?.tipo_comprobante === FACTURA
  const lista = v.lista_precio_id === SIN_LISTA ? null : Number(v.lista_precio_id)
  const almacenId = Number(v.almacen_id)

  // El servidor calcula los totales: son los mismos que se guardan y se envían.
  const calculable = schema.shape.items.safeParse(v.items).success && v.almacen_id !== ''
  const entrada = JSON.stringify(calculable ? { ...aEntrada(v), tercero_id: null, observacion: null, forma_pago: 'contado', cuotas: [] } : null)
  const consultada = useDebounce(entrada, 300)
  const calculo = useQuery({
    queryKey: [...ventasKeys.todo, 'calculo', consultada],
    queryFn: ({ signal }) => ventasApi.calcular(JSON.parse(consultada), signal),
    enabled: consultada !== 'null',
    placeholderData: keepPreviousData,
    retry: false,
  })
  const alDia = calculable && entrada === consultada && !calculo.isPlaceholderData && !calculo.isFetching && !calculo.error
  const totales = calculable && !calculo.error ? calculo.data : undefined
  const porPagar = totales ? Number(totales.total) - Number(totales.detraccion?.monto ?? 0) : 0
  const sumaCuotas = v.cuotas.reduce((s, c) => s + (Number(c.monto) || 0), 0)

  const elegirCliente = (t: Tercero | null) => {
    setCliente(t)
    setValue('tercero_id', t?.id ?? null)
    form.clearErrors('tercero_id')
  }

  /** Partes iguales; los céntimos que sobran van en la última. */
  const repartir = (n: number) => {
    const centimos = Math.round(porPagar * 100)
    const base = Math.floor(centimos / n)
    const plazo = cliente?.dias_credito || 30
    cuotas.replace(
      Array.from({ length: n }, (_, i) => ({
        monto: ((i === n - 1 ? centimos - base * (n - 1) : base) / 100).toFixed(2),
        fecha_pago: enDias(plazo + 30 * i),
      })),
    )
    form.clearErrors('cuotas')
  }

  const revisar = (datos: FormValues) => {
    if (factura && cliente?.tipo_doc !== '6') return form.setError('tercero_id', { message: 'La factura necesita un cliente con RUC.' })
    if (datos.forma_pago === 'credito' && Math.abs(sumaCuotas - porPagar) >= 0.005)
      return form.setError('cuotas', { message: `Las cuotas deben sumar ${formatMoneda(porPagar)}.` })
    setPorConfirmar(datos)
  }

  const emitir = async () => {
    if (!porConfirmar) return
    try {
      const c = await ventasApi.emitir({ ...aEntrada(porConfirmar), envio_modo: factura ? null : porConfirmar.envio_modo }, clave.current)
      queryClient.invalidateQueries({ queryKey: ventasKeys.todo })
      queryClient.invalidateQueries({ queryKey: inventarioKeys.todo })
      toast.success(`${TIPOS_COMPROBANTE[c.tipo_comprobante]} ${c.numero} registrada.`)
      navigate(`/ventas/comprobantes?ver=${c.id}`)
    } catch (e) {
      // Rechazada: al corregir es otra venta. Sin respuesta (o error 5xx) se conserva la clave, para no vender dos veces.
      if (isAxiosError(e) && e.response && e.response.status < 500 && e.response.status !== 409) clave.current = nuevaIdempotencyKey()
      aplicarErroresValidacion(e, form.setError)
      toast.error(mensajeError(e))
    }
  }

  const errorDe = (e: unknown) => {
    const x = e as { root?: { message?: string }; message?: string } | undefined
    return x?.root ?? x
  }

  return (
    <>
      <form onSubmit={form.handleSubmit(revisar)} noValidate className="grid items-start gap-4 lg:grid-cols-[1fr_20rem]">
        <div className="grid min-w-0 gap-4">
          <Card>
            <CardContent className="grid gap-4 sm:grid-cols-2">
              <CampoSelect
                control={control}
                name="serie_id"
                label="Comprobante"
                opciones={o.series.map((s) => ({
                  value: String(s.id),
                  label: `${TIPOS_COMPROBANTE[s.tipo_comprobante]} ${s.serie} · ${s.sucursal.nombre}`,
                }))}
                alCambiar={(id) => {
                  const disponibles = almacenesDe(id)
                  if (!disponibles.some((a) => String(a.id) === form.getValues('almacen_id'))) setValue('almacen_id', String(disponibles[0]?.id ?? ''))
                  form.clearErrors('tercero_id')
                }}
              />
              <CampoSelect
                control={control}
                name="almacen_id"
                label="Sale del almacén"
                opciones={almacenesDe(v.serie_id).map((a) => ({ value: String(a.id), label: a.nombre }))}
              />
              <Field data-invalid={!!errores.tercero_id} className="sm:col-span-2">
                <FieldLabel htmlFor="cliente">Cliente</FieldLabel>
                <div className="flex gap-2">
                  <BuscadorCliente id="cliente" cliente={cliente} vacio={factura ? 'Seleccione un cliente con RUC' : 'Consumidor final'} onElegir={elegirCliente} />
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
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>Productos</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-3">
              {o.listas_precio.length > 0 && (
                <CampoSelect
                  control={control}
                  name="lista_precio_id"
                  label="Precios"
                  className="sm:w-60"
                  opciones={[{ value: SIN_LISTA, label: 'Precio normal' }, ...o.listas_precio.map((l) => ({ value: String(l.id), label: l.nombre }))]}
                />
              )}
              {items.fields.map((f, i) => {
                const fila = v.items[i]
                return (
                  <div
                    key={f.id}
                    className="grid grid-cols-[1fr_1fr_auto] items-start gap-2 rounded-lg border p-3 xl:grid-cols-[1fr_6rem_7rem_7rem_6rem_auto]"
                  >
                    <div className="col-span-full grid text-sm leading-tight xl:col-span-1">
                      <span className="font-medium">{f.nombre}</span>
                      <span className="text-muted-foreground text-xs">
                        {f.sku}
                        {f.stock !== null && f.almacen_stock === almacenId && ` · Hay ${formatCantidad(f.stock)} ${f.unidad}`}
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
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon"
                      className="mt-7 xl:order-last"
                      aria-label={`Quitar ${f.nombre}`}
                      onClick={() => items.remove(i)}
                    >
                      <Trash2Icon />
                    </Button>
                    {puede('ventas.descuento_extra') ? (
                      <CampoTexto
                        control={control}
                        name={`items.${i}.descuento`}
                        label="Dscto. sin IGV"
                        inputMode="decimal"
                        autoComplete="off"
                        placeholder="0.00"
                      />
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
              <FieldError errors={[errorDe(errores.items)]} />
              <BuscadorProductoVenta
                almacenId={almacenId}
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
                      almacen_stock: almacenId,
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

          <Card>
            <CardContent className="grid gap-4 sm:grid-cols-2">
              <CampoSelect
                control={control}
                name="forma_pago"
                label="Forma de pago"
                opciones={[
                  { value: 'contado', label: 'Contado' },
                  { value: 'credito', label: 'Crédito' },
                ]}
              />
              {!factura && (
                <CampoSelect
                  control={control}
                  name="envio_modo"
                  label="Envío a SUNAT"
                  opciones={[
                    { value: 'individual', label: 'Individual' },
                    { value: 'resumen', label: 'Resumen diario' },
                  ]}
                  descripcion={v.envio_modo === 'resumen' ? 'Se envía esta noche con las demás boletas del día.' : undefined}
                />
              )}
              <CampoTexto control={control} name="observacion" label="Observación interna (opcional)" maxLength={250} />
              {v.forma_pago === 'credito' && (
                <div className="grid gap-3 sm:col-span-2">
                  <div className="flex flex-wrap items-center gap-2 text-sm">
                    <span>Repartir en</span>
                    {[1, 2, 3, 6, 12].map((n) => (
                      <Button key={n} type="button" size="sm" variant="outline" disabled={!alDia || porPagar <= 0} onClick={() => repartir(n)}>
                        {n} {n === 1 ? 'cuota' : 'cuotas'}
                      </Button>
                    ))}
                  </div>
                  {cuotas.fields.map((f, i) => (
                    <div key={f.id} className="grid grid-cols-[1fr_1fr_auto] items-start gap-2">
                      <CampoTexto control={control} name={`cuotas.${i}.monto`} label={`Cuota ${i + 1}`} inputMode="decimal" autoComplete="off" />
                      <CampoTexto control={control} name={`cuotas.${i}.fecha_pago`} label="Vence" type="date" min={enDias(1)} />
                      <Button type="button" variant="ghost" size="icon" className="mt-7" aria-label={`Quitar cuota ${i + 1}`} onClick={() => cuotas.remove(i)}>
                        <Trash2Icon />
                      </Button>
                    </div>
                  ))}
                  {v.cuotas.length > 0 && totales && (
                    <p className="text-muted-foreground text-xs">
                      Suman {formatMoneda(sumaCuotas)} de {formatMoneda(porPagar)}
                      {totales.detraccion && ' (total menos detracción)'}.
                    </p>
                  )}
                  <FieldError errors={[errorDe(errores.cuotas)]} />
                </div>
              )}
            </CardContent>
          </Card>
        </div>

        <Card className="lg:sticky lg:top-18">
          <CardHeader>
            <CardTitle>Resumen</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-4">
            {calculable && calculo.error ? (
              <Alert variant="destructive">
                <AlertDescription>{mensajeError(calculo.error)}</AlertDescription>
              </Alert>
            ) : totales ? (
              <ResumenTotales t={totales} />
            ) : (
              <p className="text-muted-foreground text-sm">Agregue productos para ver el total.</p>
            )}
            <Button type="submit" size="lg" disabled={items.fields.length > 0 && !alDia}>
              Emitir {factura ? 'factura' : 'boleta'}
            </Button>
          </CardContent>
        </Card>
      </form>
      {nuevoCliente && <TerceroDialog tercero={null} rol="cliente" onGuardado={elegirCliente} onCerrar={() => setNuevoCliente(false)} />}
      <ConfirmDialog
        abierto={porConfirmar !== null}
        onAbiertoChange={(x) => !x && setPorConfirmar(null)}
        titulo={`¿Emitir ${factura ? 'factura' : 'boleta'} por ${formatMoneda(totales?.total ?? 0)}?`}
        descripcion={`Cliente: ${cliente?.razon_social ?? 'Consumidor final'}. Se descontará el stock y ${!factura && v.envio_modo === 'resumen' ? 'irá en el resumen diario' : 'se enviará a SUNAT'}; después no se puede editar.`}
        textoConfirmar="Emitir"
        onConfirmar={emitir}
      />
    </>
  )
}
