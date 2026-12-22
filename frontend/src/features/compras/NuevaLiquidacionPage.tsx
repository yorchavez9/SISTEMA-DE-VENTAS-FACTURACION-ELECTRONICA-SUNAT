import { useRef, useState } from 'react'
import { mostrarDocumento } from '@/features/documentos/visor'
import { Link, useNavigate } from 'react-router'
import { useFieldArray, useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { Loader2Icon, PlusIcon, Trash2Icon, UserPlusIcon } from 'lucide-react'
import { toast } from 'sonner'
import { z } from 'zod'
import { comprasApi, comprasKeys } from './api'
import { liquidacionesApi, liquidacionesKeys, type OpcionesLiquidacion } from './liquidacionesApi'
import { inventarioKeys } from '@/features/inventario/api'
import { useSesion } from '@/features/auth/sesion-context'
import { TerceroDialog } from '@/features/terceros/TerceroDialog'
import type { Tercero } from '@/features/terceros/api'
import { Buscador, BuscadorCliente } from '@/features/ventas/Selectores'
import { CampoUbigeo } from '@/components/shared/CampoUbigeo'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Field, FieldDescription, FieldError, FieldLabel } from '@/components/ui/field'
import { Skeleton } from '@/components/ui/skeleton'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatMoneda } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

const decimal = z
  .string()
  .trim()
  .regex(/^\d{1,9}(\.\d{1,6})?$/, 'Número inválido.')
  .refine((v) => Number(v) > 0, 'Debe ser mayor que cero.')
const schema = z.object({
  serie_id: z.string().min(1, 'Seleccione.'),
  almacen_id: z.string().min(1, 'Seleccione.'),
  tercero_id: z.number({ error: 'Seleccione al vendedor.' }),
  lugar_direccion: z.string().trim().min(3, 'Indique la dirección.').max(200),
  lugar_ubigeo: z.string().regex(/^\d{6}$/, 'Elija el distrito.'),
  observacion: z.string().max(250),
  items: z
    .array(z.object({ producto_id: z.number(), nombre: z.string(), unidad: z.string(), cantidad: decimal, valor_unitario: decimal }))
    .min(1, 'Agregue al menos un producto.')
    .max(200, 'Máximo 200 productos.'),
})
type Valores = z.infer<typeof schema>

const SIN_RUC = ['1', '4'] // DNI o carné de extranjería

export function NuevaLiquidacionPage() {
  const o = useQuery({ queryKey: liquidacionesKeys.opciones, queryFn: liquidacionesApi.opciones })
  return (
    <>
      <PageHeader
        titulo="Nueva liquidación de compra"
        descripcion="Para comprar a una persona sin RUC. La API calcula la retención de renta y el neto a pagar."
      />
      {o.error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(o.error)}</AlertDescription>
        </Alert>
      ) : !o.data ? (
        <Skeleton className="h-96" />
      ) : !o.data.puede_emitir ? (
        <Alert>
          <AlertDescription>Para emitir liquidaciones de compra conecte la API de facturación. Una empresa del Nuevo RUS no las emite.</AlertDescription>
        </Alert>
      ) : o.data.series.length === 0 ? (
        <Alert>
          <AlertDescription>
            Cree y sincronice una serie de liquidación de compra (L001) en{' '}
            <Link to="/configuracion/sucursales" className="underline">
              Sucursales y series
            </Link>
            .
          </AlertDescription>
        </Alert>
      ) : (
        <Formulario o={o.data} />
      )}
    </>
  )
}

function Formulario({ o }: { o: OpcionesLiquidacion }) {
  const { puede } = useSesion()
  const navigate = useNavigate()
  const qc = useQueryClient()
  const clave = useRef(nuevaIdempotencyKey())
  const [vendedor, setVendedor] = useState<Tercero | null>(null)
  const [nuevo, setNuevo] = useState(false)
  const almacen = o.almacenes[0]
  const form = useForm<Valores>({
    resolver: zodResolver(schema),
    defaultValues: {
      serie_id: String((o.series.find((s) => s.sucursal_id === almacen?.sucursal_id) ?? o.series[0]).id),
      almacen_id: almacen ? String(almacen.id) : '',
      lugar_direccion: almacen?.direccion ?? '',
      lugar_ubigeo: almacen?.ubigeo ?? '',
      observacion: '',
      items: [],
    },
  })
  const { control } = form
  const items = useFieldArray({ control, name: 'items' })
  const v = useWatch({ control }) as Valores
  const errores = form.formState.errors
  const valor = v.items.reduce((s, i) => s + Math.round((Number(i.cantidad) || 0) * (Number(i.valor_unitario) || 0) * 100) / 100, 0)
  const igv = Math.round(valor * 18) / 100

  const m = useMutation({
    mutationFn: ({ items, ...d }: Valores) =>
      liquidacionesApi.crear(
        {
          ...d,
          serie_id: Number(d.serie_id),
          almacen_id: Number(d.almacen_id),
          observacion: d.observacion || null,
          items: items.map(({ producto_id, cantidad, valor_unitario }) => ({ producto_id, cantidad, valor_unitario })),
        },
        clave.current,
      ),
    onSuccess: (l) => {
      for (const queryKey of [liquidacionesKeys.todo, inventarioKeys.todo]) void qc.invalidateQueries({ queryKey })
      toast.success(`Liquidación ${l.numero} registrada.`)
      mostrarDocumento({ tipo: 'liquidacion', id: l.id })
      navigate('/compras/liquidaciones')
    },
    onError: (e) => {
      // Rechazada: al corregir es otra. Sin respuesta (o error 5xx) se conserva la clave, para no registrar dos veces.
      if (isAxiosError(e) && e.response && e.response.status < 500 && e.response.status !== 409) clave.current = nuevaIdempotencyKey()
      aplicarErroresValidacion(e, form.setError)
      toast.error(mensajeError(e))
    },
  })

  const elegirVendedor = (t: Tercero) => {
    setVendedor(t)
    form.setValue('tercero_id', t.id)
    if (SIN_RUC.includes(t.tipo_doc)) form.clearErrors('tercero_id')
    else form.setError('tercero_id', { message: 'El vendedor debe identificarse con DNI o carné de extranjería (sin RUC).' })
  }
  const elegirAlmacen = (id: string) => {
    const a = o.almacenes.find((x) => String(x.id) === id)
    if (!a) return
    form.setValue('lugar_direccion', a.direccion ?? '')
    form.setValue('lugar_ubigeo', a.ubigeo ?? '')
    const serie = o.series.find((s) => s.sucursal_id === a.sucursal_id)
    if (serie) form.setValue('serie_id', String(serie.id))
  }

  return (
    <form onSubmit={form.handleSubmit((d) => m.mutate(d))} noValidate className="grid items-start gap-4 lg:grid-cols-[1fr_20rem]">
      <div className="grid min-w-0 gap-4">
        <Card>
          <CardContent className="grid gap-4 sm:grid-cols-2">
            <Field data-invalid={!!errores.tercero_id} className="sm:col-span-2">
              <FieldLabel htmlFor="vendedor">Vendedor</FieldLabel>
              <div className="flex gap-2">
                <BuscadorCliente id="vendedor" rol="proveedor" cliente={vendedor} vacio="Seleccione al vendedor" onElegir={elegirVendedor} />
                {puede('terceros.crear') && (
                  <Button type="button" variant="outline" size="icon" aria-label="Nuevo vendedor" onClick={() => setNuevo(true)}>
                    <UserPlusIcon />
                  </Button>
                )}
              </div>
              <FieldDescription>Persona sin RUC, con DNI o carné de extranjería. Su ficha debe tener dirección y ubigeo.</FieldDescription>
              <FieldError errors={[errores.tercero_id]} />
            </Field>
            <CampoSelect
              control={control}
              name="almacen_id"
              label="Entra al almacén"
              opciones={o.almacenes.map((a) => ({ value: String(a.id), label: a.nombre }))}
              alCambiar={elegirAlmacen}
            />
            <CampoSelect control={control} name="serie_id" label="Serie" opciones={o.series.map((s) => ({ value: String(s.id), label: s.serie }))} />
            <CampoTexto control={control} name="lugar_direccion" label="Lugar de la operación" className="sm:col-span-2" autoComplete="off" />
            <CampoUbigeo control={control} name="lugar_ubigeo" label="Ubigeo del lugar" className="sm:col-span-2" />
          </CardContent>
        </Card>
        <Card>
          <CardHeader>
            <CardTitle>Productos</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-3">
            {items.fields.map((f, i) => (
              <div key={f.id} className="grid grid-cols-2 items-start gap-2 panel rounded-lg p-3 sm:grid-cols-[1fr_7rem_8rem_auto]">
                <span className="col-span-full text-sm font-medium sm:col-span-1 sm:mt-7">{f.nombre}</span>
                <CampoTexto control={control} name={`items.${i}.cantidad`} label={`Cantidad (${f.unidad})`} inputMode="decimal" autoComplete="off" />
                <CampoTexto control={control} name={`items.${i}.valor_unitario`} label="Valor unit. sin IGV" inputMode="decimal" autoComplete="off" />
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
                if (!p.gravado) return toast.error(`${p.nombre} no está gravado con IGV: no va en una liquidación de compra.`)
                items.append({ producto_id: p.id, nombre: p.nombre, unidad: p.unidad, cantidad: '', valor_unitario: '' }, { shouldFocus: false })
                form.clearErrors('items')
              }}
              fila={(p) => (
                <div className="grid min-w-0 leading-tight">
                  <span className="truncate">{p.nombre}</span>
                  <span className="text-muted-foreground text-xs">
                    {p.sku} · {p.unidad}
                    {!p.gravado && ' · sin IGV'}
                  </span>
                </div>
              )}
            />
          </CardContent>
        </Card>
      </div>
      <Card>
        <CardContent className="grid gap-4">
          <dl className="grid gap-1 text-sm tabular-nums">
            <div className="flex justify-between">
              <dt className="text-muted-foreground">Valor de compra</dt>
              <dd>{formatMoneda(valor)}</dd>
            </div>
            <div className="flex justify-between">
              <dt className="text-muted-foreground">IGV 18 % (lo retiene usted)</dt>
              <dd>{formatMoneda(igv)}</dd>
            </div>
            <div className="flex justify-between font-medium">
              <dt>Total</dt>
              <dd>{formatMoneda(valor + igv)}</dd>
            </div>
          </dl>
          <p className="text-muted-foreground text-xs">
            Al vendedor se le paga el valor menos la renta retenida. La API calcula esa retención al emitirla y el detalle muestra el neto exacto.
          </p>
          <CampoTexto control={control} name="observacion" label="Observación (opcional)" maxLength={250} autoComplete="off" />
          <Button type="submit" disabled={m.isPending}>
            {m.isPending && <Loader2Icon className="animate-spin" />}
            Emitir liquidación
          </Button>
        </CardContent>
      </Card>
      {nuevo && <TerceroDialog tercero={null} rol="proveedor" onGuardado={elegirVendedor} onCerrar={() => setNuevo(false)} />}
    </form>
  )
}
