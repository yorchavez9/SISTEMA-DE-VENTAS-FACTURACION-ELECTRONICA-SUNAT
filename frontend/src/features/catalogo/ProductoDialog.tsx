import type { ReactNode } from 'react'
import { useFieldArray, useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { PlusIcon, Trash2Icon } from 'lucide-react'
import { catalogoApi, catalogoKeys, type Nombrado, type OpcionesProducto, type Producto } from './api'
import { CampoProductoSunat } from './CampoProductoSunat'
import { FotoEditable } from './FotoEditable'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoCheck, CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { FormDialog } from '@/components/shared/FormDialog'
import { Button } from '@/components/ui/button'

/** El Select no admite valor vacío: "0" representa "ninguno". */
const NINGUNO = '0'
const conNinguno = (texto: string, items: Nombrado[]) => [
  { value: NINGUNO, label: texto },
  ...items.map((i) => ({ value: String(i.id), label: i.nombre })),
]
const idONull = (v: string) => (v === NINGUNO ? null : Number(v))
/** "118.000000" → "118" */
const numero = (v: string | null | undefined) => (v == null ? '' : String(Number(v)))

const decimal = z.string().regex(/^\d{1,9}(\.\d{1,6})?$/, 'Número inválido.')
const decimalOpcional = z.union([z.literal(''), decimal])
const schema = z
  .object({
    tipo: z.enum(['bien', 'servicio']),
    sku: z.string().trim().max(30),
    codigo_barras: z.string().trim().max(50),
    nombre: z.string().trim().min(1, 'Campo obligatorio.').max(250),
    categoria_id: z.string(),
    marca_id: z.string(),
    unidad: z.string().min(1, 'Seleccione la unidad.'),
    cod_producto_sunat: z.string().regex(/^(\d{8})?$/, 'Debe tener 8 dígitos.'),
    tip_afe_igv: z.string(),
    tip_sis_isc: z.string(),
    porcentaje_isc: decimalOpcional,
    afecto_icbper: z.boolean(),
    detraccion_tasa_id: z.string(),
    sujeto_percepcion: z.boolean(),
    precio_venta: decimal,
    precio_compra: decimalOpcional,
    stock_minimo: decimalOpcional,
    activo: z.boolean(),
    precios: z.array(z.object({ lista_precio_id: z.string().min(1, 'Seleccione.'), cantidad_minima: decimal, precio: decimal })),
  })
  .refine((v) => v.tip_sis_isc === NINGUNO || Number(v.porcentaje_isc) > 0, { path: ['porcentaje_isc'], message: 'Indique el porcentaje.' })
type FormValues = z.infer<typeof schema>

function Titulo({ children }: { children: ReactNode }) {
  return <h3 className="text-muted-foreground pt-3 text-xs font-medium tracking-wide uppercase sm:col-span-2">{children}</h3>
}

export function ProductoDialog({ producto: p, opciones: o, onCerrar }: { producto: Producto | null; opciones: OpcionesProducto; onCerrar: () => void }) {
  const { puede } = useSesion()
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: {
      tipo: p?.tipo ?? 'bien',
      sku: p?.sku ?? '',
      codigo_barras: p?.codigo_barras ?? '',
      nombre: p?.nombre ?? '',
      categoria_id: String(p?.categoria_id ?? NINGUNO),
      marca_id: String(p?.marca_id ?? NINGUNO),
      unidad: p?.unidad ?? 'NIU',
      cod_producto_sunat: p?.cod_producto_sunat ?? '',
      tip_afe_igv: p?.tip_afe_igv ?? '10',
      tip_sis_isc: p?.tip_sis_isc ?? NINGUNO,
      porcentaje_isc: numero(p?.porcentaje_isc),
      afecto_icbper: p?.afecto_icbper ?? false,
      detraccion_tasa_id: String(p?.detraccion_tasa_id ?? NINGUNO),
      sujeto_percepcion: p?.sujeto_percepcion ?? false,
      precio_venta: numero(p?.precio_venta),
      precio_compra: numero(p?.precio_compra),
      stock_minimo: p ? numero(p.stock_minimo) : '0',
      activo: p?.activo ?? true,
      precios:
        p?.precios.map((x) => ({ lista_precio_id: String(x.lista_precio_id), cantidad_minima: numero(x.cantidad_minima), precio: numero(x.precio) })) ?? [],
    },
  })
  const { control } = form
  const [tipo, isc, tipAfe] = useWatch({ control, name: ['tipo', 'tip_sis_isc', 'tip_afe_igv'] })
  const precios = useFieldArray({ control, name: 'precios' })
  const detracciones = o.detracciones.filter((d) => d.activo || d.id === p?.detraccion_tasa_id)

  return (
    <FormDialog
      form={form}
      queryKey={catalogoKeys.todo}
      titulo={p ? 'Editar producto' : 'Nuevo producto o servicio'}
      descripcion="Los precios incluyen impuestos."
      guardar={(v) =>
        catalogoApi.guardar('productos', p?.id ?? null, {
          ...v,
          categoria_id: idONull(v.categoria_id),
          marca_id: idONull(v.marca_id),
          detraccion_tasa_id: idONull(v.detraccion_tasa_id),
          tip_sis_isc: v.tip_sis_isc === NINGUNO ? null : v.tip_sis_isc,
          precios: v.precios.map((x) => ({ ...x, lista_precio_id: Number(x.lista_precio_id) })),
        })
      }
      onCerrar={onCerrar}
    >
      {p && puede('productos.editar') && <FotoEditable producto={p} />}
      <CampoSelect
        control={control}
        name="tipo"
        label="Tipo"
        opciones={[
          { value: 'bien', label: 'Producto (con stock)' },
          { value: 'servicio', label: 'Servicio' },
        ]}
        alCambiar={(v) => form.setValue('unidad', v === 'servicio' ? 'ZZ' : 'NIU')}
      />
      <CampoSelect control={control} name="unidad" label="Unidad" opciones={o.unidades} />
      <CampoTexto control={control} name="nombre" label="Nombre" className="sm:col-span-2" />
      <CampoTexto control={control} name="sku" label="Código interno" placeholder="Automático" autoComplete="off" />
      <CampoTexto control={control} name="codigo_barras" label="Código de barras" autoComplete="off" />
      <CampoSelect control={control} name="categoria_id" label="Categoría" opciones={conNinguno('Sin categoría', o.categorias)} />
      <CampoSelect control={control} name="marca_id" label="Marca" opciones={conNinguno('Sin marca', o.marcas)} />

      <Titulo>Precios</Titulo>
      <CampoTexto control={control} name="precio_venta" label="Precio de venta (S/)" inputMode="decimal" />
      {puede('productos.ver_costos') && <CampoTexto control={control} name="precio_compra" label="Precio de compra (S/)" inputMode="decimal" />}
      {tipo === 'bien' && <CampoTexto control={control} name="stock_minimo" label="Stock mínimo" inputMode="decimal" />}
      <div className="grid gap-3 sm:col-span-2">
        {precios.fields.map((f, i) => (
          <div key={f.id} className="grid grid-cols-[1fr_6rem_6rem_auto] items-start gap-2">
            <CampoSelect
              control={control}
              name={`precios.${i}.lista_precio_id`}
              label="Lista"
              opciones={o.listas_precio.map((l) => ({ value: String(l.id), label: l.nombre }))}
            />
            <CampoTexto control={control} name={`precios.${i}.cantidad_minima`} label="Desde cant." inputMode="decimal" />
            <CampoTexto control={control} name={`precios.${i}.precio`} label="Precio" inputMode="decimal" />
            <Button type="button" variant="ghost" size="icon" className="mt-7" aria-label={`Quitar precio ${i + 1}`} onClick={() => precios.remove(i)}>
              <Trash2Icon />
            </Button>
          </div>
        ))}
        {o.listas_precio.length > 0 ? (
          <Button
            type="button"
            variant="outline"
            size="sm"
            className="justify-self-start"
            disabled={precios.fields.length >= 50}
            onClick={() => precios.append({ lista_precio_id: '', cantidad_minima: '1', precio: '' })}
          >
            <PlusIcon />
            Precio por lista
          </Button>
        ) : (
          <p className="text-muted-foreground text-sm">Para precios especiales, cree antes una lista en la pestaña «Listas de precio».</p>
        )}
      </div>

      <Titulo>Impuestos y SUNAT</Titulo>
      <CampoProductoSunat control={control} name="cod_producto_sunat" className="sm:col-span-2" />
      <CampoSelect
        control={control}
        name="tip_afe_igv"
        label="Afectación al IGV"
        opciones={o.afectaciones}
        descripcion={tipAfe === '40' ? 'Solo se vende con factura de exportación, a un cliente del exterior y sin mezclar con otros productos.' : undefined}
      />
      <CampoSelect control={control} name="tip_sis_isc" label="ISC" opciones={[{ value: NINGUNO, label: 'No afecto' }, ...o.sistemas_isc]} />
      {isc !== NINGUNO && <CampoTexto control={control} name="porcentaje_isc" label="Porcentaje de ISC" inputMode="decimal" />}
      <CampoSelect
        control={control}
        name="detraccion_tasa_id"
        label="Detracción"
        className="sm:col-span-2"
        opciones={[
          { value: NINGUNO, label: 'No sujeto a detracción' },
          ...detracciones.map((d) => ({ value: String(d.id), label: `${d.codigo} · ${d.descripcion} (${Number(d.porcentaje)}%)` })),
        ]}
      />
      <CampoCheck control={control} name="sujeto_percepcion" label="Sujeto a percepción" />
      <CampoCheck control={control} name="afecto_icbper" label="Bolsa plástica (ICBPER)" />
      <CampoCheck control={control} name="activo" label="Activo" />
    </FormDialog>
  )
}
