import { useForm, type DefaultValues, type Resolver } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { empresaApi, empresaKeys, type Empresa, type EmpresaRespuesta } from './api'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'

const requerido = (max: number) => z.string().trim().min(1, 'Campo obligatorio.').max(max)
const opcional = (max: number) => z.string().trim().max(max)

/** Mismas reglas que PUT /empresa. */
export const esquemaEmpresa = z.object({
  razon_social: requerido(200),
  nombre_comercial: opcional(200),
  direccion: requerido(250),
  ubigeo: z.string().regex(/^\d{6}$/, 'Debe tener 6 dígitos.'),
  departamento: requerido(60),
  provincia: requerido(60),
  distrito: requerido(60),
  // Hasta 5, como la API; el primero es el principal.
  telefonos: z.array(z.object({ valor: requerido(20) })).max(5),
  emails: z.array(z.object({ valor: z.email('Correo inválido.').max(100) })).max(5),
  mensaje_agradecimiento: opcional(250),
  mensaje_promocional: opcional(500),
  es_agente_retencion: z.boolean(),
  es_agente_percepcion: z.boolean(),
  cuenta_detracciones: z.union([z.literal(''), z.string().regex(/^[0-9-]{8,30}$/, 'Número de cuenta inválido.')]),
  boleta_envio_default: z.enum(['individual', 'resumen']),
  envio_diferido: z.boolean(),
})
export type ValoresEmpresa = z.infer<typeof esquemaEmpresa>

export const aFormulario = (e: Empresa): ValoresEmpresa => ({
  razon_social: e.razon_social,
  nombre_comercial: e.nombre_comercial ?? '',
  direccion: e.direccion ?? '',
  ubigeo: e.ubigeo ?? '',
  departamento: e.departamento ?? '',
  provincia: e.provincia ?? '',
  distrito: e.distrito ?? '',
  telefonos: (e.telefonos ?? (e.telefono ? [e.telefono] : [])).map((valor) => ({ valor })),
  emails: (e.emails ?? (e.email ? [e.email] : [])).map((valor) => ({ valor })),
  mensaje_agradecimiento: e.mensaje_agradecimiento ?? '',
  mensaje_promocional: e.mensaje_promocional ?? '',
  es_agente_retencion: e.es_agente_retencion,
  es_agente_percepcion: e.es_agente_percepcion,
  cuenta_detracciones: e.cuenta_detracciones ?? '',
  boleta_envio_default: e.boleta_envio_default,
  envio_diferido: e.envio_diferido,
})

/** Lo que espera PUT /empresa: las listas como textos. */
const aEntrada = (v: ValoresEmpresa) => ({ ...v, telefonos: v.telefonos.map((t) => t.valor), emails: v.emails.map((e) => e.valor) })

/** Si la empresa ya está conectada a la API, los datos también se actualizan allá: se avisa si eso falló. */
export function avisarSincronizacion(r: EmpresaRespuesta, exito: string) {
  if (r.sincronizacion && !r.sincronizacion.ok) {
    toast.warning(`${exito} No se actualizó en la API de facturación: ${r.sincronizacion.mensaje ?? 'error desconocido'}`)
  } else {
    toast.success(exito)
  }
}

/**
 * Formulario de una parte de los datos de la empresa. Valida solo esos campos y, al guardar,
 * envía el resto tal como está guardado (PUT /empresa recibe el registro completo).
 */
export function useFormEmpresa<K extends keyof ValoresEmpresa>(empresa: Empresa, campos: readonly K[], exito: string) {
  type Valores = Pick<ValoresEmpresa, K>
  const queryClient = useQueryClient()
  const recortar = (v: ValoresEmpresa) => Object.fromEntries(campos.map((k) => [k, v[k]])) as Valores
  const esquema = esquemaEmpresa.pick(Object.fromEntries(campos.map((k) => [k, true])) as Record<keyof ValoresEmpresa, true>)
  const form = useForm<Valores>({
    resolver: zodResolver(esquema) as unknown as Resolver<Valores>,
    defaultValues: recortar(aFormulario(empresa)) as DefaultValues<Valores>,
  })

  const guardar = useMutation({
    mutationFn: (v: Valores) => empresaApi.actualizar(aEntrada({ ...aFormulario(empresa), ...v })),
    onSuccess: (r) => {
      queryClient.setQueryData(empresaKeys.empresa, r.data)
      queryClient.invalidateQueries({ queryKey: ['sesion'] })
      form.reset(recortar(aFormulario(r.data)) as DefaultValues<Valores>)
      avisarSincronizacion(r, exito)
    },
    onError: (e) => {
      if (!aplicarErroresValidacion(e, form.setError)) toast.error(mensajeError(e))
    },
  })

  return {
    form,
    guardar,
    enviar: form.handleSubmit((v) => guardar.mutate(v)),
    pendientes: form.formState.isDirty,
    descartar: () => form.reset(),
  }
}
