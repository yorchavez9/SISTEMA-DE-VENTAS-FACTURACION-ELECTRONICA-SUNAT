import { useRef } from 'react'
import { useFieldArray, useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { isAxiosError } from 'axios'
import { Trash2Icon } from 'lucide-react'
import { inventarioApi, inventarioKeys, stockEn, TIPOS, type Almacen, type TipoOperacion } from './api'
import { BuscadorProducto } from './BuscadorProducto'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { FormDialog } from '@/components/shared/FormDialog'
import { Button } from '@/components/ui/button'
import { FieldError } from '@/components/ui/field'
import { nuevaIdempotencyKey } from '@/lib/http'
import { formatCantidad } from '@/lib/format'

const decimal = z.string().regex(/^\d{1,9}(\.\d{1,6})?$/, 'Número inválido.')
const schema = z
  .object({
    almacen_id: z.string().min(1, 'Seleccione.'),
    almacen_destino_id: z.string(),
    observacion: z.string().trim().max(250),
    tipo: z.enum(['inicial', 'entrada', 'salida', 'conteo', 'transferencia']),
    items: z
      .array(
        z.object({
          producto_id: z.number(),
          sku: z.string(),
          nombre: z.string(),
          unidad: z.string(),
          stocks: z.array(z.object({ almacen_id: z.number(), cantidad: z.string(), costo_promedio: z.string().nullish() })),
          cantidad: decimal,
          costo_unitario: z.union([z.literal(''), decimal]),
        }),
      )
      .min(1, 'Agregue al menos un producto.')
      .max(200, 'Máximo 200 productos.'),
  })
  .superRefine((v, ctx) => {
    const error = (path: (string | number)[], message: string) => ctx.addIssue({ code: 'custom', path, message })
    if ((v.tipo === 'entrada' || v.tipo === 'salida') && !v.observacion) error(['observacion'], 'Explique el motivo.')
    if (v.tipo === 'transferencia' && (!v.almacen_destino_id || v.almacen_destino_id === v.almacen_id)) error(['almacen_destino_id'], 'Elija otro almacén.')
    v.items.forEach((i, n) => {
      const hay = stockEn(i, Number(v.almacen_id))
      if (v.tipo !== 'conteo' && Number(i.cantidad) <= 0) error(['items', n, 'cantidad'], 'Debe ser mayor que cero.')
      if ((v.tipo === 'salida' || v.tipo === 'transferencia') && Number(i.cantidad) > Number(hay)) error(['items', n, 'cantidad'], `Solo hay ${formatCantidad(hay)}.`)
    })
  })
type FormValues = z.infer<typeof schema>

export function OperacionDialog({ tipo, almacenes, onCerrar }: { tipo: TipoOperacion; almacenes: Almacen[]; onCerrar: () => void }) {
  const { puede } = useSesion()
  const opcion = (a: Almacen) => ({ value: String(a.id), label: `${a.nombre} (${a.sucursal.nombre})` })
  // Sale de un almacén del usuario; el destino de una transferencia puede ser cualquiera.
  const opciones = almacenes.filter((a) => a.activo && a.permitido).map(opcion)
  const destinos = almacenes.filter((a) => a.activo).map(opcion)
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { tipo, almacen_id: opciones[0]?.value ?? '', almacen_destino_id: '', observacion: '', items: [] },
  })
  const { control } = form
  const items = useFieldArray({ control, name: 'items' })
  const almacenId = Number(useWatch({ control, name: 'almacen_id' }))
  const clave = useRef(nuevaIdempotencyKey())
  const conCosto = (tipo === 'inicial' || tipo === 'entrada') && puede('productos.ver_costos')

  const guardar = async (v: FormValues) => {
    try {
      return await inventarioApi.registrar(
        {
          tipo,
          almacen_id: Number(v.almacen_id),
          ...(tipo === 'transferencia' && { almacen_destino_id: Number(v.almacen_destino_id) }),
          observacion: v.observacion || null,
          items: v.items.map((i) => ({
            producto_id: i.producto_id,
            cantidad: i.cantidad,
            ...(tipo === 'conteo' && { cantidad_sistema: stockEn(i, Number(v.almacen_id)) }),
            ...(conCosto && { costo_unitario: i.costo_unitario || null }),
          })),
        },
        clave.current,
      )
    } catch (e) {
      // Rechazada: al corregir es otra operación. Sin respuesta se conserva la clave, para no registrar dos veces.
      if (isAxiosError(e) && e.response && e.response.status !== 409) clave.current = nuevaIdempotencyKey()
      throw e
    }
  }

  return (
    <FormDialog
      form={form}
      queryKey={inventarioKeys.todo}
      titulo={TIPOS[tipo].titulo}
      descripcion={`${TIPOS[tipo].ayuda} No se puede editar después: un error se corrige con otra operación.`}
      guardar={guardar}
      onCerrar={onCerrar}
      className="sm:max-w-2xl"
    >
      <CampoSelect control={control} name="almacen_id" label={tipo === 'transferencia' ? 'Desde el almacén' : 'Almacén'} opciones={opciones} />
      {tipo === 'transferencia' && (
        <CampoSelect
          control={control}
          name="almacen_destino_id"
          label="Hacia el almacén"
          opciones={destinos.filter((o) => o.value !== String(almacenId))}
          descripcion={destinos.length < 2 ? 'Necesita dos almacenes activos: créelos en Configuración.' : undefined}
        />
      )}
      <CampoTexto
        control={control}
        name="observacion"
        label={tipo === 'entrada' || tipo === 'salida' ? 'Motivo' : 'Observación (opcional)'}
        maxLength={250}
        className="sm:col-span-2"
      />
      <div className="grid gap-3 sm:col-span-2">
        {items.fields.map((f, i) => (
          <div key={f.id} className="grid grid-cols-[1fr_auto] items-start gap-2 panel rounded-lg p-3 sm:grid-cols-[1fr_7rem_7rem_auto]">
            <div className="col-span-full grid text-sm leading-tight sm:col-span-1">
              <span className="font-medium">{f.nombre}</span>
              <span className="text-muted-foreground text-xs">
                {f.sku} · {tipo === 'conteo' ? 'Sistema' : 'Hay'}: {formatCantidad(stockEn(f, almacenId))} {f.unidad}
              </span>
            </div>
            <CampoTexto
              control={control}
              name={`items.${i}.cantidad`}
              label={tipo === 'conteo' ? 'Contado' : 'Cantidad'}
              inputMode="decimal"
              autoComplete="off"
              className={conCosto ? undefined : 'sm:col-span-2'}
            />
            {conCosto && (
              <CampoTexto
                control={control}
                name={`items.${i}.costo_unitario`}
                label="Costo unit."
                inputMode="decimal"
                autoComplete="off"
                placeholder={f.stocks.find((s) => s.almacen_id === almacenId)?.costo_promedio ? 'Promedio' : undefined}
              />
            )}
            <Button type="button" variant="ghost" size="icon" className="sm:mt-7" aria-label={`Quitar ${f.nombre}`} onClick={() => items.remove(i)}>
              <Trash2Icon />
            </Button>
          </div>
        ))}
        <FieldError errors={[form.formState.errors.items?.root ?? (form.formState.errors.items as { message?: string } | undefined)]} />
        <BuscadorProducto
          almacenId={almacenId}
          excluir={items.fields.map((f) => f.producto_id)}
          onElegir={(p) =>
            items.append(
              { producto_id: p.id, sku: p.sku, nombre: p.nombre, unidad: p.unidad, stocks: p.stocks, cantidad: '', costo_unitario: '' },
              { shouldFocus: false },
            )
          }
        />
        {conCosto && <p className="text-muted-foreground text-xs">Costo en soles, sin IGV si lo usa como crédito fiscal.</p>}
      </div>
    </FormDialog>
  )
}
