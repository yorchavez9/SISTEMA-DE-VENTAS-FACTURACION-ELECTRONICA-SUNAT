import { useRef, useState } from 'react'
import { mostrarDocumento } from '@/features/documentos/visor'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { useFieldArray, useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { Trash2Icon, UserPlusIcon, XIcon } from 'lucide-react'
import { toast } from 'sonner'
import { z } from 'zod'
import { BOLETA, cobradoPorMetodo, corregible, cotizacionesApi, FACTURA, NOTA_VENTA, precioDe, TIPOS_COMPROBANTE, ventasApi, ventasKeys, type Comprobante, type CotizacionDetalle, type OpcionesVenta, enMoneda, enSoles } from './api'
import { ResumenTotales } from './ResumenTotales'
import { useCalculo } from './use-calculo'
import { BuscadorCliente, BuscadorProductoVenta, type ClienteVenta } from './Selectores'
import { cajaKeys, type Pago } from '@/features/caja/api'
import { CobroDialog } from '@/features/caja/CobroDialog'
import { useSesion } from '@/features/auth/sesion-context'
import { inventarioKeys } from '@/features/inventario/api'
import { TerceroDialog } from '@/features/terceros/TerceroDialog'
import { CampoCheck, CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { Input } from '@/components/ui/input'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Field, FieldDescription, FieldError, FieldLabel } from '@/components/ui/field'
import { Skeleton } from '@/components/ui/skeleton'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatCantidad, formatFecha, formatMoneda, hoyLima } from '@/lib/format'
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
  moneda: z.enum(['PEN', 'USD']),
  descuento_global: z.object({ tipo: z.enum(['porcentaje', 'monto']), valor: z.union([z.literal(''), importe]) }),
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
  es_anticipo: z.boolean(),
  /** Anticipos del cliente que se descuentan; monto vacío = no se aplica. */
  anticipos: z.array(z.object({ comprobante_id: z.number(), monto: z.string() })),
  /** Guías de remisión emitidas antes, que la factura declara. */
  guias: z.array(z.number()),
})
type FormValues = z.infer<typeof schema>

/** Los precios del catálogo están en soles: en dólares se proponen convertidos, redondeados hacia arriba. */

/** tc: tipo de cambio si la venta es en dólares. */
function aEntrada(v: FormValues, tc: string | null) {
  const lista = v.lista_precio_id === SIN_LISTA ? null : Number(v.lista_precio_id)
  return {
    moneda: v.serie_id === NOTA_VENTA ? 'PEN' : v.moneda,
    serie_id: v.serie_id === NOTA_VENTA ? null : Number(v.serie_id),
    nota_venta: v.serie_id === NOTA_VENTA,
    almacen_id: Number(v.almacen_id),
    lista_precio_id: lista,
    tercero_id: v.tercero_id,
    forma_pago: v.forma_pago,
    descuento_global: Number(v.descuento_global.valor) > 0 ? v.descuento_global : null,
    observacion: v.observacion.trim() || null,
    items: v.items.map((i) => ({
      producto_id: i.producto_id,
      cantidad: i.cantidad,
      precio_unitario: i.precio_unitario || enMoneda(precioDe(i, lista, i.cantidad), tc),
      descuento: i.descuento || null,
    })),
    cuotas: v.forma_pago === 'credito' ? v.cuotas : [],
    ...(v.serie_id !== NOTA_VENTA && {
      // Los anticipos por ahora solo en soles.
      es_anticipo: v.es_anticipo && v.moneda === 'PEN',
      anticipos: v.es_anticipo || v.moneda === 'USD' ? [] : v.anticipos.filter((a) => Number(a.monto) > 0).map(({ comprobante_id, monto }) => ({ comprobante_id, monto })),
    }),
  }
}

/** Fecha de hoy en Lima más n días, AAAA-MM-DD. */
function enDias(n: number): string {
  const f = new Date(`${hoyLima()}T00:00:00Z`)
  f.setUTCDate(f.getUTCDate() + n)
  return f.toISOString().slice(0, 10)
}

export function CorregirVentaPage() {
  const id = Number(useParams().id)
  const q = useQuery({ queryKey: ventasKeys.detalle(id), queryFn: () => ventasApi.ver(id), staleTime: 0 })
  const c = q.data

  if (q.error || (q.isFetchedAfterMount && c && !corregible(c)))
    return (
      <Alert variant="destructive">
        <AlertDescription>{q.error ? mensajeError(q.error) : 'Este comprobante no se puede corregir.'}</AlertDescription>
      </Alert>
    )
  // Espera los datos frescos: el formulario solo los lee al montarse.
  return c && q.isFetchedAfterMount ? <VentaPage correccion={c} /> : <Skeleton className="h-64" />
}

export function NuevaVentaPage() {
  const [params] = useSearchParams()
  const id = Number(params.get('cotizacion')) || null
  const q = useQuery({ queryKey: ventasKeys.cotizacion(id ?? 0), queryFn: () => cotizacionesApi.ver(id ?? 0), enabled: id !== null, staleTime: 0 })
  if (id === null) return <VentaPage key={params.get('nota') ?? 'nueva'} notaVenta={params.has('nota')} />
  if (q.error)
    return (
      <Alert variant="destructive">
        <AlertDescription>{mensajeError(q.error)}</AlertDescription>
      </Alert>
    )
  return q.data && q.isFetchedAfterMount ? <VentaPage key={id} cotizacion={q.data} /> : <Skeleton className="h-64" />
}

function VentaPage({ correccion: c, cotizacion, notaVenta }: { correccion?: Comprobante; cotizacion?: CotizacionDetalle; notaVenta?: boolean }) {
  const { puede } = useSesion()
  const opciones = useQuery({ queryKey: ventasKeys.opciones, queryFn: ventasApi.opciones, staleTime: 0 })
  // Sin la API conectada no hay series utilizables, pero sí se pueden hacer notas de venta.
  const o = opciones.data && (opciones.data.puede_emitir ? opciones.data : { ...opciones.data, series: [] })
  const conNota = !c && puede('cotizaciones.crear')

  return (
    <>
      {c ? (
        <PageHeader
          titulo={`Corregir ${TIPOS_COMPROBANTE[c.tipo_comprobante].toLowerCase()} ${c.numero}`}
          descripcion="Conserva su número, fecha y almacén. Al guardar se vuelve a enviar a SUNAT."
        />
      ) : (
        <PageHeader
          titulo={cotizacion ? `Facturar cotización ${cotizacion.numero}` : 'Nueva venta'}
          descripcion="Registra la venta y descuenta el stock."
        />
      )}
      {c && (c.envio_error ?? c.sunat_mensaje) && (
        <Alert variant="destructive">
          <AlertDescription>{c.envio_error ?? c.sunat_mensaje}</AlertDescription>
        </Alert>
      )}
      {opciones.error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(opciones.error)}</AlertDescription>
        </Alert>
      ) : !o ? (
        <Skeleton className="h-64" />
      ) : !o.puede_emitir && !conNota ? (
        <Alert>
          <AlertDescription>Conecte la API de facturación en Configuración › Conexión antes de emitir.</AlertDescription>
        </Alert>
      ) : c ? (
        <Formulario opciones={o} correccion={c} />
      ) : (o.series.length === 0 && !conNota) || o.almacenes.length === 0 ? (
        <Alert>
          <AlertDescription>
            Para emitir necesita un almacén activo y una serie de factura o boleta sincronizada con la API.{' '}
            <Link to="/configuracion/sucursales" className="font-medium underline">
              Ir a sucursales y series
            </Link>
          </AlertDescription>
        </Alert>
      ) : (
        <Formulario opciones={o} cotizacion={cotizacion} conNota={conNota} notaVenta={notaVenta} />
      )}
    </>
  )
}

interface FormularioProps {
  opciones: OpcionesVenta
  correccion?: Comprobante
  cotizacion?: CotizacionDetalle
  /** Ofrece "Nota de venta" entre los comprobantes. */
  conNota?: boolean
  /** Empieza con ella elegida. */
  notaVenta?: boolean
}

function Formulario({ opciones: o, correccion: c, cotizacion, conNota = false, notaVenta = false }: FormularioProps) {
  /** De dónde salen los datos iniciales. */
  const base = c ?? cotizacion
  const { puede } = useSesion()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const clave = useRef(nuevaIdempotencyKey())
  const [cliente, setCliente] = useState<ClienteVenta | null>(
    base?.tercero_id ? { id: base.tercero_id, tipo_doc: base.cliente_tipo_doc, num_doc: base.cliente_num_doc, razon_social: base.cliente_nombre } : null,
  )
  const [nuevoCliente, setNuevoCliente] = useState(false)
  const [porConfirmar, setPorConfirmar] = useState<FormValues | null>(null)

  const almacenesDe = (serieId: string) => {
    if (serieId === NOTA_VENTA) return o.almacenes
    const sucursal = o.series.find((s) => String(s.id) === serieId)?.sucursal_id
    return o.almacenes.filter((a) => a.sucursal_id === sucursal)
  }
  const serieInicial = conNota && (notaVenta || o.series.length === 0) ? NOTA_VENTA : String(c?.serie_id ?? (o.series.find((s) => (s.tipo_comprobante === FACTURA) === (cotizacion?.cliente_tipo_doc === '6')) ?? o.series[0]).id)
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: {
      serie_id: serieInicial,
      almacen_id: String(c?.almacen_id ?? almacenesDe(serieInicial)[0]?.id ?? ''),
      lista_precio_id: SIN_LISTA,
      tercero_id: base?.tercero_id ?? null,
      envio_modo: o.boleta_envio,
      moneda: c?.moneda ?? 'PEN',
      descuento_global: { tipo: 'porcentaje', valor: '' },
      forma_pago: c?.forma_pago ?? 'contado',
      observacion: c?.observacion ?? '',
      items: (base?.items ?? []).map((i) => ({
        producto_id: i.producto_id,
        sku: i.codigo,
        nombre: i.descripcion,
        unidad: i.unidad,
        stock: null,
        almacen_stock: 0,
        precio_venta: i.precio_unitario,
        precios: [],
        cantidad: String(Number(i.cantidad)),
        precio_unitario: String(Number(i.precio_unitario)),
        descuento: Number(i.descuento) > 0 ? i.descuento : '',
      })),
      cuotas: (c?.cuotas ?? []).map((q) => ({ monto: q.monto, fecha_pago: q.fecha_pago })),
      es_anticipo: c?.es_anticipo ?? false,
      anticipos: (c?.anticipos_aplicados ?? []).map((a) => ({ comprobante_id: a.anticipo.id, monto: a.monto })),
      guias: [],
    },
  })
  const { control, setValue } = form
  // Al corregir se conserva el tipo de cambio de la emisión.
  const tcDe = (x: FormValues) => (x.moneda === 'USD' && x.serie_id !== NOTA_VENTA ? (c?.tipo_cambio ?? o.tipo_cambio) : null)
  // Solo una factura nueva declara guías.
  const esFactura = (x: FormValues) => o.series.find((s) => String(s.id) === x.serie_id)?.tipo_comprobante === FACTURA
  const entradaDe = (x: FormValues) => ({
    ...aEntrada(x, tcDe(x)),
    ...(cotizacion && { cotizacion_id: cotizacion.id }),
    ...(!c && esFactura(x) && x.guias.length > 0 && { guias: x.guias }),
  })
  const items = useFieldArray({ control, name: 'items' })
  const cuotas = useFieldArray({ control, name: 'cuotas' })
  const v = useWatch({ control }) as FormValues
  const errores = form.formState.errors
  const factura = (c ?? o.series.find((s) => String(s.id) === v.serie_id))?.tipo_comprobante === FACTURA
  const interna = !c && v.serie_id === NOTA_VENTA
  const documento = interna ? 'nota de venta' : factura ? 'factura' : 'boleta'
  const tc = tcDe(v)
  const moneda = tc ? 'USD' : 'PEN'
  const lista = v.lista_precio_id === SIN_LISTA ? null : Number(v.lista_precio_id)
  const almacenId = Number(v.almacen_id)

  const calculable = schema.shape.items.safeParse(v.items).success && schema.shape.descuento_global.safeParse(v.descuento_global).success && v.almacen_id !== ''
  const { totales, alDia, porPagar, error: errorCalculo } = useCalculo(
    // El cliente decide la tasa de percepción (agente o no).
    calculable ? { ...entradaDe(v), observacion: null, forma_pago: 'contado', cuotas: [] } : null,
  )
  // Con turno de caja abierto se indica cómo se cobró. Al corregir, solo si ya se había cobrado en caja o antes era al crédito.
  // En dólares el cobro entra a caja en soles, al tipo de cambio de la venta (en céntimos enteros, como el servidor).
  const aCobrar = enSoles(porPagar, tc)
  const cobrosPrevios = c ? cobradoPorMetodo(c) : []
  const seCobra = v.forma_pago === 'contado' && (c ? cobrosPrevios.length > 0 || (c.forma_pago === 'credito' && o.turno !== null) : o.turno !== null)
  const sumaCuotas = v.cuotas.reduce((s, c) => s + (Number(c.monto) || 0), 0)

  const elegirCliente = (t: ClienteVenta | null) => {
    setCliente(t)
    setValue('tercero_id', t?.id ?? null)
    setValue('guias', [])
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
      return form.setError('cuotas', { message: `Las cuotas deben sumar ${formatMoneda(porPagar, moneda)}.` })
    setPorConfirmar(datos)
  }

  const emitir = async (pagos: Pago[] | null = null) => {
    if (!porConfirmar) return
    try {
      const guardado = c
        ? await ventasApi.corregir(c.id, { ...aEntrada(porConfirmar, tcDe(porConfirmar)), pagos })
        : interna
          ? await ventasApi.notaVenta({ ...entradaDe(porConfirmar), pagos }, clave.current)
          : await ventasApi.emitir({ ...entradaDe(porConfirmar), pagos, envio_modo: factura || porConfirmar.moneda === 'USD' ? null : porConfirmar.envio_modo }, clave.current)
      queryClient.invalidateQueries({ queryKey: ventasKeys.todo })
      queryClient.invalidateQueries({ queryKey: inventarioKeys.todo })
      queryClient.invalidateQueries({ queryKey: cajaKeys.todo })
      toast.success(`${TIPOS_COMPROBANTE[guardado.tipo_comprobante]} ${guardado.numero} ${c ? 'corregida' : 'registrada'}.`)
      if (interna && guardado.nota_venta_api_id == null) navigate(`/ventas/notas-venta?ver=${guardado.id}`) // sin registrar: el detalle dice por qué
      else {
        // Apenas se emite, su representación impresa.
        mostrarDocumento(interna ? { tipo: 'nota_venta', id: guardado.id } : { tipo: 'venta', id: guardado.id })
        navigate(interna ? '/ventas/notas-venta' : '/ventas/comprobantes')
      }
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
              {!c && (
                <>
                  <CampoSelect
                    control={control}
                    name="serie_id"
                    label="Comprobante"
                    opciones={[
                      ...o.series.map((s) => ({
                        value: String(s.id),
                        label: `${TIPOS_COMPROBANTE[s.tipo_comprobante]} ${s.serie} · ${s.sucursal.nombre}`,
                      })),
                      ...(conNota ? [{ value: NOTA_VENTA, label: 'Nota de venta (interna)' }] : []),
                    ]}
                    descripcion={interna ? 'No va a SUNAT ni es un comprobante de pago. Después puede convertirla en boleta o factura.' : undefined}
                    alCambiar={(id) => {
                      const disponibles = almacenesDe(id)
                      if (!disponibles.some((a) => String(a.id) === form.getValues('almacen_id'))) setValue('almacen_id', String(disponibles[0]?.id ?? ''))
                      if (id === NOTA_VENTA) {
                        setValue('forma_pago', 'contado')
                        setValue('moneda', 'PEN')
                      }
                      form.clearErrors('tercero_id')
                    }}
                  />
                  <CampoSelect
                    control={control}
                    name="almacen_id"
                    label="Sale del almacén"
                    opciones={almacenesDe(v.serie_id).map((a) => ({ value: String(a.id), label: a.nombre }))}
                  />
                </>
              )}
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
                {c && <FieldDescription>Al guardar se toman los datos actuales del cliente. Si están mal, corríjalos antes en Clientes.</FieldDescription>}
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
                    className="grid grid-cols-[1fr_1fr_auto] items-start gap-2 panel rounded-lg p-3 xl:grid-cols-[1fr_6rem_7rem_7rem_6rem_auto]"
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
                      placeholder={fila ? String(Number(enMoneda(precioDe(fila, lista, fila.cantidad), tc))) : undefined}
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
                      <span className="font-medium tabular-nums">{alDia && totales?.lineas[i] ? formatMoneda(totales.lineas[i], moneda) : '…'}</span>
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
                  ...(interna || v.es_anticipo ? [] : [{ value: 'credito', label: 'Crédito' }]),
                ]}
              />
              {!interna && !c && (
                <CampoSelect
                  control={control}
                  name="moneda"
                  label="Moneda"
                  opciones={[
                    { value: 'PEN', label: 'Soles (S/)' },
                    ...(o.tipo_cambio && !v.es_anticipo ? [{ value: 'USD', label: 'Dólares (US$)' }] : []),
                  ]}
                  descripcion={
                    o.tipo_cambio
                      ? v.moneda === 'USD'
                        ? `Tipo de cambio de hoy: ${o.tipo_cambio}. Los precios se escriben en dólares; el cobro entra a caja en soles.`
                        : undefined
                      : 'Para vender en dólares registre el tipo de cambio de hoy en Configuración › Tipo de cambio.'
                  }
                />
              )}
              {c?.moneda === 'USD' && <p className="text-muted-foreground text-sm sm:col-span-2">En dólares, al tipo de cambio {c.tipo_cambio} de su emisión.</p>}
              {!interna && !c && v.moneda === 'PEN' && (
                <CampoCheck
                  control={control}
                  name="es_anticipo"
                  label="Comprobante de anticipo"
                  descripcion="Por un pago adelantado: lleva el servicio o concepto, al contado, y se descuenta después en la venta final."
                  className="sm:col-span-2"
                />
              )}
              {!interna && !v.es_anticipo && v.moneda === 'PEN' && v.tercero_id !== null && (
                <AnticiposCliente
                  terceroId={v.tercero_id}
                  tipo={factura ? FACTURA : BOLETA}
                  propios={c?.anticipos_aplicados ?? []}
                  valores={v.anticipos}
                  onChange={(a) => setValue('anticipos', a)}
                />
              )}
              {factura && !c && v.tercero_id !== null && (
                <GuiasCliente terceroId={v.tercero_id} valores={v.guias} onChange={(g) => setValue('guias', g)} />
              )}
              {!factura && !interna && !c && v.moneda === 'PEN' && (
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
                      Suman {formatMoneda(sumaCuotas, moneda)} de {formatMoneda(porPagar, moneda)}
                      {totales.detraccion && ' (total menos detracción)'}
                      {totales.percepcion && !totales.percepcion.en_cobro && ' (total más percepción)'}.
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
            {errorCalculo ? (
              <Alert variant="destructive">
                <AlertDescription>{mensajeError(errorCalculo)}</AlertDescription>
              </Alert>
            ) : totales ? (
              <ResumenTotales t={totales} moneda={moneda} />
            ) : (
              <p className="text-muted-foreground text-sm">Agregue productos para ver el total.</p>
            )}
            {puede('ventas.descuento_extra') && (
              <div className="grid grid-cols-[1fr_7rem] items-start gap-2">
                <CampoTexto
                  control={control}
                  name="descuento_global.valor"
                  label="Descuento al total"
                  inputMode="decimal"
                  autoComplete="off"
                  placeholder="0"
                  descripcion={v.descuento_global.valor ? 'Se reparte entre los productos; el total puede variar un céntimo.' : undefined}
                />
                <CampoSelect
                  control={control}
                  name="descuento_global.tipo"
                  label="En"
                  opciones={[
                    { value: 'porcentaje', label: '%' },
                    { value: 'monto', label: moneda === 'USD' ? 'US$' : 'S/' },
                  ]}
                />
              </div>
            )}
            <Button type="submit" size="lg" disabled={items.fields.length > 0 && !alDia}>
              {c ? 'Corregir y reenviar' : interna ? 'Registrar nota de venta' : `Emitir ${documento}`}
            </Button>
          </CardContent>
        </Card>
      </form>
      {nuevoCliente && <TerceroDialog tercero={null} rol="cliente" onGuardado={elegirCliente} onCerrar={() => setNuevoCliente(false)} />}
      {porConfirmar && seCobra && (
        <CobroDialog
          titulo={`${c ? 'Corregir' : 'Cobrar'} ${documento}`}
          descripcion={`Cliente: ${cliente?.razon_social ?? 'Consumidor final'}.${tc ? ` ${formatMoneda(porPagar, 'USD')} al tipo de cambio ${tc}: se cobra en soles.` : ''}${cobrosPrevios.length > 0 ? ' En su caja solo se registrará la diferencia con lo ya cobrado.' : ''}`}
          total={aCobrar}
          iniciales={cobrosPrevios}
          textoConfirmar={c ? 'Corregir y reenviar' : interna ? 'Cobrar' : 'Cobrar y emitir'}
          onConfirmar={(pagos) => emitir(pagos)}
          onCerrar={() => setPorConfirmar(null)}
        />
      )}
      <ConfirmDialog
        abierto={porConfirmar !== null && !seCobra}
        onAbiertoChange={(x) => !x && setPorConfirmar(null)}
        titulo={`¿${c ? 'Corregir' : interna ? 'Registrar' : 'Emitir'} ${documento} por ${formatMoneda(totales?.total ?? 0, moneda)}?`}
        descripcion={`Cliente: ${cliente?.razon_social ?? 'Consumidor final'}. ${c ? 'Se ajustará el stock' : 'Se descontará el stock'} ${interna ? 'y no se enviará a SUNAT' : !factura && !c && v.moneda === 'PEN' && v.envio_modo === 'resumen' ? 'e irá en el resumen diario' : 'y se enviará a SUNAT'}; después no se puede editar.${v.forma_pago === 'contado' && !c ? ' No tiene un turno de caja abierto: el cobro no se registrará en caja.' : ''}`}
        textoConfirmar={c ? 'Corregir' : interna ? 'Registrar' : 'Emitir'}
        onConfirmar={() => emitir()}
      />
    </>
  )
}

/** Guías de remisión ya emitidas para el cliente, sin venta: la factura las declara (guias[] en la API). */
function GuiasCliente(p: { terceroId: number; valores: number[]; onChange: (g: number[]) => void }) {
  const q = useQuery({ queryKey: [...ventasKeys.todo, 'guias', p.terceroId], queryFn: () => ventasApi.guiasDisponibles(p.terceroId) })
  if (!q.data?.length) return null
  return (
    <Field className="sm:col-span-2">
      <FieldLabel>Guías de remisión ya emitidas</FieldLabel>
      <div className="flex flex-wrap gap-2">
        {q.data.map((g) => {
          const activa = p.valores.includes(g.id)
          return (
            <Button
              key={g.id}
              type="button"
              size="sm"
              variant={activa ? 'default' : 'outline'}
              aria-pressed={activa}
              onClick={() => p.onChange(activa ? p.valores.filter((x) => x !== g.id) : [...p.valores, g.id])}
            >
              <span className="font-mono">{g.numero}</span>
              <span className="opacity-70">{formatFecha(g.fecha_traslado)}</span>
            </Button>
          )
        })}
      </div>
      <FieldDescription>Las elegidas se declaran en la factura.</FieldDescription>
    </Field>
  )
}

/**
 * Anticipos del cliente con saldo, para descontarlos de esta venta. Al corregir, lo que esta misma venta ya
 * aplicaba vuelve a estar disponible para ella.
 */
function AnticiposCliente(p: {
  terceroId: number
  tipo: string
  propios: NonNullable<Comprobante['anticipos_aplicados']>
  valores: { comprobante_id: number; monto: string }[]
  onChange: (a: { comprobante_id: number; monto: string }[]) => void
}) {
  const q = useQuery({ queryKey: [...ventasKeys.todo, 'anticipos', p.terceroId, p.tipo], queryFn: () => ventasApi.anticipos(p.terceroId, p.tipo) })
  const filas = (q.data ?? []).map((a) => ({ ...a, disponible: Number(a.disponible) + Number(p.propios.find((x) => x.anticipo.id === a.id)?.monto ?? 0) }))
  for (const x of p.propios) if (!filas.some((a) => a.id === x.anticipo.id)) filas.push({ id: x.anticipo.id, numero: x.anticipo.numero, fecha_emision: '', total: x.monto, disponible: Number(x.monto) })
  if (filas.length === 0) return null
  const cambiar = (id: number, monto: string) =>
    p.onChange([...p.valores.filter((x) => x.comprobante_id !== id), ...(monto === '' ? [] : [{ comprobante_id: id, monto }])])

  return (
    <Field className="sm:col-span-2">
      <FieldLabel>Descontar anticipos del cliente</FieldLabel>
      <div className="grid gap-2">
        {filas.map((a) => (
          <div key={a.id} className="grid grid-cols-[1fr_8rem] items-center gap-3 panel rounded-lg p-2 text-sm">
            <span>
              <span className="font-mono font-medium">{a.numero}</span>
              <span className="text-muted-foreground"> · quedan {formatMoneda(a.disponible)}</span>
            </span>
            <Input
              inputMode="decimal"
              autoComplete="off"
              placeholder="0.00"
              aria-label={`Monto a descontar de ${a.numero}`}
              value={p.valores.find((x) => x.comprobante_id === a.id)?.monto ?? ''}
              onChange={(e) => cambiar(a.id, e.target.value.trim())}
            />
          </div>
        ))}
      </div>
      <FieldDescription>Importe con IGV. Se resta del total; solo en ventas gravadas con IGV.</FieldDescription>
    </Field>
  )
}
