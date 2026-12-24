import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Loader2Icon, SearchIcon } from 'lucide-react'
import { tercerosApi, tercerosKeys, TIPOS_DOC, type Tercero } from './api'
import { CampoUbigeo } from '@/components/shared/CampoUbigeo'
import { CampoCheck, CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { FormDialog } from '@/components/shared/FormDialog'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'

const FORMATO_DOC: Record<string, [RegExp, string]> = {
  '6': [/^\d{11}$/, 'El RUC tiene 11 dígitos.'],
  '1': [/^\d{8}$/, 'El DNI tiene 8 dígitos.'],
  '4': [/^[A-Za-z0-9]{1,12}$/, 'Hasta 12 letras o números.'],
  '7': [/^[A-Za-z0-9]{1,12}$/, 'Hasta 12 letras o números.'],
  '0': [/^[A-Za-z0-9-]{1,15}$/, 'Hasta 15 letras, números o guiones.'],
}

const opcional = (max: number) => z.string().trim().max(max, `Máximo ${max} caracteres.`)
const schema = z
  .object({
    tipo_doc: z.string(),
    num_doc: z.string().trim(),
    razon_social: z.string().trim().min(1, 'Campo obligatorio.').max(200),
    nombre_comercial: opcional(200),
    direccion: opcional(250),
    ubigeo: z.string().regex(/^(\d{6})?$/, 'Debe tener 6 dígitos.'),
    departamento: opcional(60),
    provincia: opcional(60),
    distrito: opcional(60),
    email: z.union([z.literal(''), z.email('Correo inválido.')]),
    telefono: opcional(30),
    es_cliente: z.boolean(),
    es_proveedor: z.boolean(),
    es_agente_retencion: z.boolean(),
    es_agente_percepcion: z.boolean(),
    es_buen_contribuyente: z.boolean(),
    limite_credito: z.string().regex(/^(\d{1,9}(\.\d{1,2})?)?$/, 'Monto inválido.'),
    dias_credito: z.string().regex(/^\d{1,3}$/, 'Entre 0 y 365.'),
    estado_ruc: z.string(),
    condicion_ruc: z.string(),
    activo: z.boolean(),
  })
  .superRefine((v, ctx) => {
    const [formato, message] = FORMATO_DOC[v.tipo_doc]
    if (!formato.test(v.num_doc)) ctx.addIssue({ code: 'custom', path: ['num_doc'], message })
    if (!v.es_cliente && !v.es_proveedor) ctx.addIssue({ code: 'custom', path: ['es_proveedor'], message: 'Marque cliente, proveedor o ambos.' })
  })
type FormValues = z.infer<typeof schema>

const CONSULTADOS = [
  'razon_social',
  'nombre_comercial',
  'direccion',
  'ubigeo',
  'departamento',
  'provincia',
  'distrito',
  'estado_ruc',
  'condicion_ruc',
] as const

interface Props {
  tercero: Tercero | null
  rol: 'cliente' | 'proveedor'
  onGuardado?: (t: Tercero) => void
  onCerrar: () => void
}

export function TerceroDialog({ tercero: t, rol, onGuardado, onCerrar }: Props) {
  const form = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: {
      tipo_doc: t?.tipo_doc ?? '6',
      num_doc: t?.num_doc ?? '',
      razon_social: t?.razon_social ?? '',
      nombre_comercial: t?.nombre_comercial ?? '',
      direccion: t?.direccion ?? '',
      ubigeo: t?.ubigeo ?? '',
      departamento: t?.departamento ?? '',
      provincia: t?.provincia ?? '',
      distrito: t?.distrito ?? '',
      email: t?.email ?? '',
      telefono: t?.telefono ?? '',
      es_cliente: t?.es_cliente ?? rol === 'cliente',
      es_proveedor: t?.es_proveedor ?? rol === 'proveedor',
      es_agente_retencion: t?.es_agente_retencion ?? false,
      es_agente_percepcion: t?.es_agente_percepcion ?? false,
      es_buen_contribuyente: t?.es_buen_contribuyente ?? false,
      limite_credito: t?.limite_credito ?? '',
      dias_credito: String(t?.dias_credito ?? 0),
      estado_ruc: t?.estado_ruc ?? '',
      condicion_ruc: t?.condicion_ruc ?? '',
      activo: t?.activo ?? true,
    },
  })
  const { control } = form
  const [tipo, numero, estado, condicion] = useWatch({ control, name: ['tipo_doc', 'num_doc', 'estado_ruc', 'condicion_ruc'] })
  const consultable = tipo === '6' || tipo === '1'

  const consulta = useMutation({
    mutationFn: (d: { tipo: string; numero: string }) => tercerosApi.consultar(d.tipo, d.numero),
    onSuccess: (datos, d) => {
      // El usuario pudo cambiar el documento mientras respondía.
      if (form.getValues('tipo_doc') !== d.tipo || form.getValues('num_doc').trim() !== d.numero) return
      form.clearErrors()
      for (const campo of CONSULTADOS) {
        const valor = datos[campo]
        if (valor) form.setValue(campo, valor, { shouldDirty: true })
      }
    },
    onError: (e) => {
      if (!aplicarErroresValidacion(e, form.setError)) toast.error(mensajeError(e))
    },
  })

  return (
    <FormDialog
      form={form}
      queryKey={tercerosKeys.todo}
      titulo={t ? 'Editar registro' : rol === 'cliente' ? 'Nuevo cliente' : 'Nuevo proveedor'}
      descripcion="Con RUC o DNI puede traer los datos automáticamente."
      guardar={async (v) => {
        const guardado = await tercerosApi.guardar(t?.id ?? null, {
          ...v,
          // El estado del contribuyente solo corresponde a un RUC.
          estado_ruc: v.tipo_doc === '6' ? v.estado_ruc : '',
          condicion_ruc: v.tipo_doc === '6' ? v.condicion_ruc : '',
          dias_credito: Number(v.dias_credito),
        })
        onGuardado?.(guardado)
        return guardado
      }}
      onCerrar={onCerrar}
    >
      <CampoSelect control={control} name="tipo_doc" label="Tipo de documento" opciones={TIPOS_DOC} />
      <CampoTexto
        control={control}
        name="num_doc"
        label="Número"
        autoComplete="off"
        maxLength={15}
        placeholder={tipo === '6' ? '20123456789' : tipo === '1' ? '12345678' : 'Número de documento'}
      />
      {consultable && (
        <div className="flex flex-wrap items-center gap-2 sm:col-span-2">
          <Button
            type="button"
            variant="secondary"
            disabled={consulta.isPending || !FORMATO_DOC[tipo][0].test(numero.trim())}
            onClick={() => consulta.mutate({ tipo, numero: numero.trim() })}
          >
            {consulta.isPending ? <Loader2Icon className="animate-spin" /> : <SearchIcon />}
            {tipo === '6' ? 'Buscar RUC' : 'Buscar DNI'}
          </Button>
          {tipo === '6' && estado && <Badge variant={estado === 'ACTIVO' ? 'secondary' : 'destructive'}>{estado}</Badge>}
          {tipo === '6' && condicion && <Badge variant={condicion === 'HABIDO' ? 'secondary' : 'destructive'}>{condicion}</Badge>}
        </div>
      )}
      <CampoTexto control={control} name="razon_social" label="Razón social o nombre" className="sm:col-span-2" />
      <CampoTexto control={control} name="nombre_comercial" label="Nombre comercial" className="sm:col-span-2" />
      <CampoTexto control={control} name="direccion" label="Dirección" className="sm:col-span-2" />
      <CampoUbigeo
        control={control}
        name="ubigeo"
        className="sm:col-span-2"
        alElegir={(n) => {
          form.setValue('departamento', n.departamento, { shouldDirty: true })
          form.setValue('provincia', n.provincia, { shouldDirty: true })
          form.setValue('distrito', n.distrito, { shouldDirty: true })
        }}
      />
      <CampoTexto control={control} name="departamento" label="Departamento" />
      <CampoTexto control={control} name="provincia" label="Provincia" />
      <CampoTexto control={control} name="distrito" label="Distrito" />
      <CampoTexto control={control} name="email" label="Correo" type="email" />
      <CampoTexto control={control} name="telefono" label="Teléfono" type="tel" />
      <CampoTexto control={control} name="limite_credito" label="Límite de crédito (S/)" inputMode="decimal" placeholder="Sin límite definido" />
      <CampoTexto control={control} name="dias_credito" label="Días de crédito" inputMode="numeric" />
      <CampoCheck control={control} name="es_cliente" label="Es cliente" />
      <CampoCheck control={control} name="es_proveedor" label="Es proveedor" />
      <CampoCheck control={control} name="es_agente_retencion" label="Agente de retención" />
      <CampoCheck control={control} name="es_agente_percepcion" label="Agente de percepción" />
      <CampoCheck control={control} name="es_buen_contribuyente" label="Buen contribuyente (no se le retiene)" />
      <CampoCheck control={control} name="activo" label="Activo" />
    </FormDialog>
  )
}
