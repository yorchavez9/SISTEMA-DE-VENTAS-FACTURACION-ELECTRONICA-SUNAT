import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Loader2Icon } from 'lucide-react'
import { empresaApi, empresaKeys, type Empresa, type EmpresaRespuesta } from './api'
import { TipoCambioCard } from './TipoCambioCard'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoCheck, CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'

const requerido = (max: number) => z.string().trim().min(1, 'Campo obligatorio.').max(max)
const opcional = (max: number) => z.string().trim().max(max)

const schema = z.object({
  razon_social: requerido(200),
  nombre_comercial: opcional(200),
  direccion: requerido(250),
  ubigeo: z.string().regex(/^\d{6}$/, 'Debe tener 6 dígitos.'),
  departamento: requerido(60),
  provincia: requerido(60),
  distrito: requerido(60),
  telefono: opcional(30),
  email: z.union([z.literal(''), z.email('Correo inválido.')]),
  mensaje_agradecimiento: opcional(250),
  es_agente_retencion: z.boolean(),
  es_agente_percepcion: z.boolean(),
  cuenta_detracciones: z.union([z.literal(''), z.string().regex(/^[0-9-]{8,30}$/, 'Número de cuenta inválido.')]),
  boleta_envio_default: z.enum(['individual', 'resumen']),
  envio_diferido: z.boolean(),
})
type FormValues = z.infer<typeof schema>

const aFormulario = (e: Empresa): FormValues => ({
  razon_social: e.razon_social,
  nombre_comercial: e.nombre_comercial ?? '',
  direccion: e.direccion ?? '',
  ubigeo: e.ubigeo ?? '',
  departamento: e.departamento ?? '',
  provincia: e.provincia ?? '',
  distrito: e.distrito ?? '',
  telefono: e.telefono ?? '',
  email: e.email ?? '',
  mensaje_agradecimiento: e.mensaje_agradecimiento ?? '',
  es_agente_retencion: e.es_agente_retencion,
  es_agente_percepcion: e.es_agente_percepcion,
  cuenta_detracciones: e.cuenta_detracciones ?? '',
  boleta_envio_default: e.boleta_envio_default,
  envio_diferido: e.envio_diferido,
})

function avisar(r: EmpresaRespuesta, exito: string) {
  if (r.sincronizacion && !r.sincronizacion.ok) {
    toast.warning(`${exito} No se actualizó en la API de facturación: ${r.sincronizacion.mensaje ?? 'error desconocido'}`)
  } else {
    toast.success(exito)
  }
}

export function EmpresaPage() {
  const { data, isPending, error } = useQuery({ queryKey: empresaKeys.empresa, queryFn: empresaApi.obtener })

  return (
    <>
      <PageHeader titulo="Empresa" descripcion={data ? `RUC ${data.ruc}` : undefined} />
      {error && (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(error)}</AlertDescription>
        </Alert>
      )}
      {isPending && <Skeleton className="h-96" />}
      {data && <Formulario empresa={data} />}
      {data && (
        <div className="mt-6">
          <TipoCambioCard />
        </div>
      )}
    </>
  )
}

function Formulario({ empresa }: { empresa: Empresa }) {
  const queryClient = useQueryClient()
  const editable = useSesion().puede('empresa.editar')
  const form = useForm<FormValues>({ resolver: zodResolver(schema), defaultValues: aFormulario(empresa) })
  const { control } = form

  const guardar = useMutation({
    mutationFn: (v: FormValues) => empresaApi.actualizar(v),
    onSuccess: (r) => {
      queryClient.setQueryData(empresaKeys.empresa, r.data)
      queryClient.invalidateQueries({ queryKey: ['sesion'] })
      form.reset(aFormulario(r.data))
      avisar(r, 'Datos guardados.')
    },
    onError: (e) => {
      if (!aplicarErroresValidacion(e, form.setError)) toast.error(mensajeError(e))
    },
  })

  return (
    <form onSubmit={form.handleSubmit((v) => guardar.mutate(v))} noValidate>
      <fieldset disabled={!editable} className="grid gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader>
            <CardTitle>Datos fiscales</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-4 sm:grid-cols-2">
            <CampoTexto control={control} name="razon_social" label="Razón social" className="sm:col-span-2" />
            <CampoTexto control={control} name="nombre_comercial" label="Nombre comercial" className="sm:col-span-2" />
            <CampoTexto control={control} name="direccion" label="Dirección fiscal" className="sm:col-span-2" />
            <CampoTexto control={control} name="ubigeo" label="Ubigeo" inputMode="numeric" maxLength={6} />
            <CampoTexto control={control} name="departamento" label="Departamento" />
            <CampoTexto control={control} name="provincia" label="Provincia" />
            <CampoTexto control={control} name="distrito" label="Distrito" />
          </CardContent>
        </Card>
        <div className="grid content-start gap-4">
          <Card>
            <CardHeader>
              <CardTitle>Impresión</CardTitle>
              <CardDescription>Aparece en los comprobantes en PDF.</CardDescription>
            </CardHeader>
            <CardContent className="grid gap-4 sm:grid-cols-2">
              <Logo tieneLogo={empresa.tiene_logo} editable={editable} />
              <CampoTexto control={control} name="telefono" label="Teléfono" />
              <CampoTexto control={control} name="email" label="Correo" type="email" />
              <CampoTexto control={control} name="mensaje_agradecimiento" label="Mensaje de agradecimiento" className="sm:col-span-2" />
            </CardContent>
          </Card>
          <Card>
            <CardHeader>
              <CardTitle>Emisión y tributos</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4">
              <CampoSelect
                control={control}
                name="boleta_envio_default"
                label="Envío de boletas por defecto"
                descripcion="Se puede cambiar en cada boleta antes de emitirla."
                disabled={!editable}
                opciones={[
                  { value: 'individual', label: 'Individual' },
                  { value: 'resumen', label: 'Resumen diario' },
                ]}
              />
              <CampoCheck control={control} name="envio_diferido" label="Envío diferido" descripcion="Los comprobantes quedan pendientes hasta que los envíe." />
              <CampoCheck control={control} name="es_agente_retencion" label="Agente de retención" />
              <CampoCheck control={control} name="es_agente_percepcion" label="Agente de percepción" />
              <CampoTexto control={control} name="cuenta_detracciones" label="Cuenta de detracciones (Banco de la Nación)" />
            </CardContent>
          </Card>
        </div>
        {editable && (
          <div className="flex justify-end lg:col-span-2">
            <Button type="submit" disabled={guardar.isPending || !form.formState.isDirty}>
              {guardar.isPending && <Loader2Icon className="animate-spin" />}
              Guardar
            </Button>
          </div>
        )}
      </fieldset>
    </form>
  )
}

function Logo({ tieneLogo, editable }: { tieneLogo: boolean; editable: boolean }) {
  const queryClient = useQueryClient()
  const { data: blob } = useQuery({ queryKey: [...empresaKeys.empresa, 'logo'], queryFn: empresaApi.logo, enabled: tieneLogo })
  const [url, setUrl] = useState<string>()

  useEffect(() => {
    if (!blob) return
    const nueva = URL.createObjectURL(blob)
    setUrl(nueva)
    return () => URL.revokeObjectURL(nueva)
  }, [blob])

  const subir = useMutation({
    mutationFn: empresaApi.subirLogo,
    onSuccess: async (r) => {
      queryClient.setQueryData(empresaKeys.empresa, r.data)
      await queryClient.invalidateQueries({ queryKey: [...empresaKeys.empresa, 'logo'] })
      avisar(r, 'Logo actualizado.')
    },
    onError: (e) => toast.error(mensajeError(e)),
  })

  return (
    <div className="flex items-center gap-4 sm:col-span-2">
      <div className="bg-muted flex size-20 shrink-0 items-center justify-center overflow-hidden rounded-lg border">
        {tieneLogo && url ? <img src={url} alt="Logo de la empresa" className="size-full object-contain" /> : <span className="text-muted-foreground text-xs">Sin logo</span>}
      </div>
      {editable && (
        <Input
          type="file"
          accept="image/png,image/jpeg"
          aria-label="Subir logo (PNG o JPG, máximo 2 MB)"
          disabled={subir.isPending}
          onChange={(e) => {
            const archivo = e.target.files?.[0]
            if (archivo) subir.mutate(archivo)
            e.target.value = ''
          }}
        />
      )}
    </div>
  )
}
