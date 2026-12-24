import { useEffect, useState, type ReactNode } from 'react'
import { useFieldArray, useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ImageIcon, Loader2Icon, PlusIcon, ReceiptTextIcon, Trash2Icon, UploadIcon } from 'lucide-react'
import { empresaApi, empresaKeys, type Empresa } from './api'
import { avisarSincronizacion, useFormEmpresa } from './formEmpresa'
import { useIconoEmpresa } from './icono'
import { useSesion } from '@/features/auth/sesion-context'
import { BarraCambios, Campos, Carga, ProtegerCambios, Seccion } from '@/features/configuracion/ajustes'
import { CampoOpciones, CampoSelect, CampoSwitch, CampoTexto } from '@/components/shared/Campos'
import { PageHeader } from '@/components/shared/PageHeader'
import { Button } from '@/components/ui/button'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { cn } from '@/lib/utils'
import { CampoUbigeo } from '@/components/shared/CampoUbigeo'

function useEmpresa() {
  return useQuery({ queryKey: empresaKeys.empresa, queryFn: empresaApi.obtener })
}

/* ---------------- Perfil ---------------- */

const CAMPOS_PERFIL = ['razon_social', 'nombre_comercial', 'telefonos', 'emails', 'direccion', 'ubigeo', 'departamento', 'provincia', 'distrito'] as const

export function EmpresaPage() {
  return (
    <>
      <PageHeader titulo="Perfil de la empresa" />
      <Carga q={useEmpresa()}>{(e) => <Perfil empresa={e} />}</Carga>
    </>
  )
}

function Perfil({ empresa }: { empresa: Empresa }) {
  const editable = useSesion().puede('empresa.editar')
  const { form, guardar, enviar, pendientes, descartar } = useFormEmpresa(empresa, CAMPOS_PERFIL, 'Perfil actualizado.')
  const { control, setValue } = form
  const telefonos = useFieldArray({ control, name: 'telefonos' })
  const emails = useFieldArray({ control, name: 'emails' })

  return (
    <form onSubmit={enviar} noValidate>
      <fieldset disabled={!editable} className="grid">
        <Seccion titulo="Identidad">
          <div className="grid gap-8 @md:grid-cols-2">
            <Logo tieneLogo={empresa.tiene_logo} editable={editable} />
            <IconoSistema empresa={empresa} editable={editable} />
          </div>
          <Campos>
            <div className="grid gap-1.5 @md:col-span-2">
              <span className="text-sm font-medium">RUC</span>
              <span className="text-muted-foreground text-sm tabular-nums">{empresa.ruc}</span>
            </div>
            <CampoTexto control={control} name="razon_social" label="Razón social" className="@md:col-span-2" />
            <CampoTexto control={control} name="nombre_comercial" label="Nombre comercial" className="@md:col-span-2" />
          </Campos>
        </Seccion>

        <Seccion titulo="Contacto" descripcion="Hasta 5 teléfonos y 5 correos. El primero es el principal; todos salen en los comprobantes.">
          <div className="grid gap-6 @md:grid-cols-2">
            <ListaContacto
              titulo="Teléfonos"
              filas={telefonos.fields}
              editable={editable}
              agregar={() => telefonos.append({ valor: '' })}
              quitar={telefonos.remove}
              campo={(i) => (
                <CampoTexto control={control} name={`telefonos.${i}.valor`} label={`Teléfono ${i + 1}`} inputMode="tel" autoComplete="tel" maxLength={20} />
              )}
            />
            <ListaContacto
              titulo="Correos"
              filas={emails.fields}
              editable={editable}
              agregar={() => emails.append({ valor: '' })}
              quitar={emails.remove}
              campo={(i) => (
                <CampoTexto control={control} name={`emails.${i}.valor`} label={`Correo ${i + 1}`} type="email" autoComplete="email" maxLength={100} />
              )}
            />
          </div>
        </Seccion>

        <Seccion titulo="Dirección fiscal" descripcion="La registrada en SUNAT.">
          <Campos>
            <CampoTexto control={control} name="direccion" label="Dirección" className="@md:col-span-2" />
            <CampoUbigeo
              control={control}
              name="ubigeo"
              className="@md:col-span-2"
              alElegir={(n) => {
                setValue('departamento', n.departamento, { shouldDirty: true })
                setValue('provincia', n.provincia, { shouldDirty: true })
                setValue('distrito', n.distrito, { shouldDirty: true })
              }}
            />
            <CampoTexto control={control} name="distrito" label="Distrito" />
            <CampoTexto control={control} name="provincia" label="Provincia" />
            <CampoTexto control={control} name="departamento" label="Departamento" />
          </Campos>
        </Seccion>

        {editable && <BarraCambios visible={pendientes} guardando={guardar.isPending} onDescartar={descartar} />}
      </fieldset>
      <ProtegerCambios pendientes={pendientes} />
    </form>
  )
}

/** Lista de hasta 5 valores (teléfonos o correos): agregar y quitar filas. */
function ListaContacto({
  titulo,
  filas,
  editable,
  agregar,
  quitar,
  campo,
}: {
  titulo: string
  filas: { id: string }[]
  editable: boolean
  agregar: () => void
  quitar: (i: number) => void
  campo: (i: number) => ReactNode
}) {
  return (
    <div className="grid content-start gap-3">
      <span className="text-sm font-medium">{titulo}</span>
      {filas.length === 0 && <p className="text-muted-foreground text-sm">Ninguno.</p>}
      {filas.map((f, i) => (
        <div key={f.id} className="flex items-end gap-2">
          <div className="min-w-0 flex-1">{campo(i)}</div>
          {editable && (
            <Button type="button" variant="ghost" size="icon" aria-label={`Quitar ${titulo.toLowerCase()} ${i + 1}`} onClick={() => quitar(i)}>
              <Trash2Icon />
            </Button>
          )}
        </div>
      ))}
      {editable && filas.length < 5 && (
        <Button type="button" variant="outline" size="sm" className="justify-self-start" onClick={agregar}>
          <PlusIcon />
          Agregar
        </Button>
      )}
    </div>
  )
}

/** El logo se sube al elegirlo: no forma parte de los cambios pendientes del formulario. */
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
      avisarSincronizacion(r, 'Logo actualizado.')
    },
    onError: (e) => toast.error(mensajeError(e)),
  })

  return (
    <div className="grid content-start gap-3">
      <div>
        <p className="text-sm font-medium">Logo de los comprobantes</p>
        <p className="text-muted-foreground text-xs">Aparece en los PDF de facturas, boletas y demás comprobantes.</p>
      </div>
      <div className="flex items-center gap-4">
        <div className="panel grid size-20 shrink-0 place-items-center overflow-hidden rounded-xl">
          {tieneLogo && url ? (
            <img src={url} alt="Logo de la empresa" className="size-full object-contain p-1.5" />
          ) : (
            <ImageIcon className="text-muted-foreground size-6" />
          )}
        </div>
        <div className="grid gap-1.5">
          {editable && (
            <Button type="button" variant="outline" size="sm" asChild disabled={subir.isPending} className="w-fit">
              <label className="cursor-pointer">
                {subir.isPending ? <Loader2Icon className="animate-spin" /> : <UploadIcon />}
                {tieneLogo ? 'Cambiar logo' : 'Subir logo'}
                <input
                  type="file"
                  accept="image/png,image/jpeg"
                  className="sr-only"
                  disabled={subir.isPending}
                  onChange={(e) => {
                    const archivo = e.target.files?.[0]
                    if (archivo) subir.mutate(archivo)
                    e.target.value = ''
                  }}
                />
              </label>
            </Button>
          )}
          <p className="text-muted-foreground text-xs">PNG o JPG, máx. 2 MB</p>
        </div>
      </div>
    </div>
  )
}

/** Icono cuadrado del sistema: menú lateral y pestaña del navegador. Se sube o se quita al momento. */
function IconoSistema({ empresa, editable }: { empresa: Empresa; editable: boolean }) {
  const queryClient = useQueryClient()
  const url = useIconoEmpresa()
  const nombre = empresa.nombre_comercial || empresa.razon_social
  const listo = async (r: Awaited<ReturnType<typeof empresaApi.subirIcono>>, mensaje: string) => {
    queryClient.setQueryData(empresaKeys.empresa, r.data)
    await queryClient.invalidateQueries({ queryKey: ['sesion'] }) // trae la nueva icono_version
    toast.success(mensaje)
  }
  const subir = useMutation({
    mutationFn: empresaApi.subirIcono,
    onSuccess: (r) => listo(r, 'Icono actualizado.'),
    onError: (e) => toast.error(mensajeError(e)),
  })
  const quitar = useMutation({
    mutationFn: empresaApi.eliminarIcono,
    onSuccess: (r) => listo(r, 'Se quitó el icono.'),
    onError: (e) => toast.error(mensajeError(e)),
  })
  const ocupado = subir.isPending || quitar.isPending
  const marca = (clase: string) =>
    url ? (
      <img src={url} alt="" className={cn('shrink-0 object-cover', clase)} />
    ) : (
      <span className={cn('bg-primary-solid text-primary-foreground grid shrink-0 place-items-center', clase)}>
        <ReceiptTextIcon className="size-1/2" />
      </span>
    )

  return (
    <div className="grid content-start gap-3">
      <div>
        <p className="text-sm font-medium">Icono del sistema</p>
        <p className="text-muted-foreground text-xs">Se ve en el menú lateral y en la pestaña del navegador.</p>
      </div>
      <div className="flex flex-wrap items-center gap-4">
        {marca('size-20 rounded-xl')}
        {/* Vista previa: pestaña del navegador y cabecera del menú lateral */}
        <div aria-hidden className="grid gap-2">
          <div className="bg-muted flex w-52 items-center gap-2 rounded-t-lg px-3 py-1.5 text-xs">
            {marca('size-4 rounded-[3px]')}
            <span className="truncate">Sistema de Ventas</span>
          </div>
          <div className="bg-sidebar flex w-52 items-center gap-2 rounded-lg border p-2">
            {marca('size-8 rounded-lg')}
            <span className="grid min-w-0 text-xs leading-tight">
              <span className="truncate font-semibold">Sistema de Ventas</span>
              <span className="text-muted-foreground truncate">{nombre}</span>
            </span>
          </div>
        </div>
      </div>
      {editable && (
        <div className="flex flex-wrap items-center gap-2">
          <Button type="button" variant="outline" size="sm" asChild disabled={ocupado} className="w-fit">
            <label className="cursor-pointer">
              {subir.isPending ? <Loader2Icon className="animate-spin" /> : <UploadIcon />}
              {empresa.tiene_icono ? 'Cambiar icono' : 'Subir icono'}
              <input
                type="file"
                accept="image/png,image/jpeg,image/webp"
                className="sr-only"
                disabled={ocupado}
                onChange={(e) => {
                  const archivo = e.target.files?.[0]
                  if (archivo) subir.mutate(archivo)
                  e.target.value = ''
                }}
              />
            </label>
          </Button>
          {empresa.tiene_icono && (
            <Button type="button" variant="ghost" size="sm" disabled={ocupado} onClick={() => quitar.mutate()}>
              {quitar.isPending ? <Loader2Icon className="animate-spin" /> : <Trash2Icon />}
              Quitar
            </Button>
          )}
        </div>
      )}
      <p className="text-muted-foreground text-xs">Imagen cuadrada PNG, JPG o WEBP, de al menos 32 × 32 píxeles (se recomienda 256 × 256). Máx. 1 MB.</p>
    </div>
  )
}

/* ---------------- Comprobantes ---------------- */

const CAMPOS_COMPROBANTES = ['boleta_envio_default', 'envio_diferido', 'mensaje_agradecimiento', 'mensaje_promocional'] as const

export function ComprobantesAjustesPage() {
  return (
    <>
      <PageHeader titulo="Comprobantes" />
      <Carga q={useEmpresa()}>
        {(e) => (
          <>
            <Comprobantes empresa={e} />
            <DatosPago empresa={e} />
          </>
        )}
      </Carga>
    </>
  )
}

function Comprobantes({ empresa }: { empresa: Empresa }) {
  const editable = useSesion().puede('empresa.editar')
  const { form, guardar, enviar, pendientes, descartar } = useFormEmpresa(empresa, CAMPOS_COMPROBANTES, 'Preferencias de comprobantes guardadas.')
  const { control } = form

  return (
    <form onSubmit={enviar} noValidate>
      <fieldset disabled={!editable} className="grid">
        <Seccion titulo="Envío de boletas" descripcion="Se puede cambiar en cada boleta.">
          <CampoOpciones
            control={control}
            name="boleta_envio_default"
            label="Por defecto"
            disabled={!editable}
            opciones={[
              { value: 'individual', label: 'Una por una', descripcion: 'Se envía al emitirla.' },
              {
                value: 'resumen',
                label: 'En el resumen diario',
                descripcion: 'Se envían juntas desde Resúmenes diarios.',
              },
            ]}
          />
        </Seccion>

        <Seccion titulo="Momento del envío">
          <CampoSwitch
            control={control}
            name="envio_diferido"
            label="Revisar antes de enviar"
            disabled={!editable}
            descripcion="Quedan pendientes hasta que usted los envíe."
          />
        </Seccion>

        <Seccion titulo="Impresión">
          <Campos>
            <CampoTexto control={control} name="mensaje_agradecimiento" label="Mensaje al pie" maxLength={250} placeholder="¡Gracias por su compra!" />
            <CampoTexto
              control={control}
              name="mensaje_promocional"
              label="Mensaje promocional"
              maxLength={500}
              placeholder="10% de descuento en su próxima compra"
            />
          </Campos>
        </Seccion>

        {editable && <BarraCambios visible={pendientes} guardando={guardar.isPending} onDescartar={descartar} />}
      </fieldset>
      <ProtegerCambios pendientes={pendientes} />
    </form>
  )
}

const texto = (max: number) => z.string().trim().max(max)
const datosPagoSchema = z.object({
  cuentas_bancarias: z
    .array(
      z.object({
        banco: texto(50).min(1, 'Campo obligatorio.'),
        tipo_cuenta: texto(30).min(1, 'Campo obligatorio.'),
        moneda: z.enum(['PEN', 'USD']),
        numero: texto(30).min(1, 'Campo obligatorio.'),
        cci: texto(25),
        titular: texto(100),
      }),
    )
    .max(5),
  billeteras_digitales: z
    .array(z.object({ tipo: z.enum(['yape', 'plin', 'tunki', 'otro']), numero: texto(20).min(1, 'Campo obligatorio.'), titular: texto(100) }))
    .max(5),
})
type DatosPagoForm = z.infer<typeof datosPagoSchema>

const aDatosPago = (e: Empresa): DatosPagoForm => ({
  cuentas_bancarias: (e.cuentas_en_comprobantes ?? []).map((c) => ({ ...c, cci: c.cci ?? '', titular: c.titular ?? '' })),
  billeteras_digitales: (e.billeteras_digitales ?? []).map((b) => ({ ...b, titular: b.titular ?? '' })),
})

/** Cuentas y billeteras que la API imprime en los comprobantes para que el cliente pague. */
function DatosPago({ empresa }: { empresa: Empresa }) {
  const editable = useSesion().puede('empresa.editar')
  const queryClient = useQueryClient()
  const form = useForm<DatosPagoForm>({ resolver: zodResolver(datosPagoSchema), defaultValues: aDatosPago(empresa) })
  const { control } = form
  const cuentas = useFieldArray({ control, name: 'cuentas_bancarias' })
  const billeteras = useFieldArray({ control, name: 'billeteras_digitales' })
  const guardar = useMutation({
    mutationFn: (v: DatosPagoForm) => empresaApi.datosPago(v),
    onSuccess: (r) => {
      queryClient.setQueryData(empresaKeys.empresa, r.data)
      form.reset(aDatosPago(r.data))
      avisarSincronizacion(r, 'Datos de pago guardados.')
    },
    onError: (e) => {
      if (!aplicarErroresValidacion(e, form.setError)) toast.error(mensajeError(e))
    },
  })
  const pendientes = form.formState.isDirty

  return (
    <form onSubmit={form.handleSubmit((v) => guardar.mutate(v))} noValidate>
      <fieldset disabled={!editable} className="grid">
        <Seccion titulo="Datos de pago" descripcion="Se imprimen en los comprobantes para que su cliente sepa dónde pagar. Hasta 5 cuentas y 5 billeteras.">
          <div className="grid gap-4">
            <span className="text-sm font-medium">Cuentas bancarias</span>
            {cuentas.fields.length === 0 && <p className="text-muted-foreground text-sm">Ninguna.</p>}
            {cuentas.fields.map((f, i) => (
              <div key={f.id} className="panel grid gap-4 rounded-xl p-4 @xl:grid-cols-3">
                <CampoTexto control={control} name={`cuentas_bancarias.${i}.banco`} label="Banco" placeholder="BCP" />
                <CampoTexto control={control} name={`cuentas_bancarias.${i}.tipo_cuenta`} label="Tipo de cuenta" placeholder="Corriente" />
                <CampoSelect
                  control={control}
                  name={`cuentas_bancarias.${i}.moneda`}
                  label="Moneda"
                  opciones={[
                    { value: 'PEN', label: 'Soles' },
                    { value: 'USD', label: 'Dólares' },
                  ]}
                />
                <CampoTexto control={control} name={`cuentas_bancarias.${i}.numero`} label="Número" inputMode="numeric" placeholder="Ej.: 191-1234567-0-12" />
                <CampoTexto control={control} name={`cuentas_bancarias.${i}.cci`} label="CCI (opcional)" inputMode="numeric" />
                <CampoTexto control={control} name={`cuentas_bancarias.${i}.titular`} label="Titular (opcional)" />
                {editable && (
                  <Button type="button" variant="ghost" size="sm" className="justify-self-start @xl:col-span-3" onClick={() => cuentas.remove(i)}>
                    <Trash2Icon />
                    Quitar cuenta
                  </Button>
                )}
              </div>
            ))}
            {editable && cuentas.fields.length < 5 && (
              <Button
                type="button"
                variant="outline"
                size="sm"
                className="justify-self-start"
                onClick={() => cuentas.append({ banco: '', tipo_cuenta: '', moneda: 'PEN', numero: '', cci: '', titular: empresa.razon_social })}
              >
                <PlusIcon />
                Agregar cuenta
              </Button>
            )}

            <span className="mt-2 text-sm font-medium">Billeteras digitales</span>
            {billeteras.fields.length === 0 && <p className="text-muted-foreground text-sm">Ninguna.</p>}
            {billeteras.fields.map((f, i) => (
              <div key={f.id} className="panel grid gap-4 rounded-xl p-4 @xl:grid-cols-3">
                <CampoSelect
                  control={control}
                  name={`billeteras_digitales.${i}.tipo`}
                  label="Billetera"
                  opciones={[
                    { value: 'yape', label: 'Yape' },
                    { value: 'plin', label: 'Plin' },
                    { value: 'tunki', label: 'Tunki' },
                    { value: 'otro', label: 'Otra' },
                  ]}
                />
                <CampoTexto control={control} name={`billeteras_digitales.${i}.numero`} label="Número" inputMode="tel" placeholder="987 654 321" />
                <CampoTexto control={control} name={`billeteras_digitales.${i}.titular`} label="Titular (opcional)" />
                {editable && (
                  <Button type="button" variant="ghost" size="sm" className="justify-self-start @xl:col-span-3" onClick={() => billeteras.remove(i)}>
                    <Trash2Icon />
                    Quitar billetera
                  </Button>
                )}
              </div>
            ))}
            {editable && billeteras.fields.length < 5 && (
              <Button
                type="button"
                variant="outline"
                size="sm"
                className="justify-self-start"
                onClick={() => billeteras.append({ tipo: 'yape', numero: '', titular: '' })}
              >
                <PlusIcon />
                Agregar billetera
              </Button>
            )}
          </div>
        </Seccion>
        {editable && <BarraCambios visible={pendientes} guardando={guardar.isPending} onDescartar={() => form.reset()} />}
      </fieldset>
      <ProtegerCambios pendientes={pendientes} />
    </form>
  )
}

/* ---------------- Tributos ---------------- */

const CAMPOS_TRIBUTOS = ['es_agente_retencion', 'es_agente_percepcion', 'cuenta_detracciones'] as const

export function TributosPage() {
  return (
    <>
      <PageHeader titulo="Tributos" />
      <Carga q={useEmpresa()}>{(e) => <Tributos empresa={e} />}</Carga>
    </>
  )
}

function Tributos({ empresa }: { empresa: Empresa }) {
  const editable = useSesion().puede('empresa.editar')
  const { form, guardar, enviar, pendientes, descartar } = useFormEmpresa(empresa, CAMPOS_TRIBUTOS, 'Datos tributarios guardados.')
  const { control } = form

  return (
    <form onSubmit={enviar} noValidate>
      <fieldset disabled={!editable} className="grid">
        <Seccion titulo="Designaciones de SUNAT" descripcion="Solo si SUNAT lo designó.">
          <div className="grid gap-5">
            <CampoSwitch
              control={control}
              name="es_agente_retencion"
              label="Agente de retención"
              disabled={!editable}
              descripcion="Emite comprobantes de retención."
            />
            <CampoSwitch
              control={control}
              name="es_agente_percepcion"
              label="Agente de percepción"
              disabled={!editable}
              descripcion="Emite comprobantes de percepción."
            />
          </div>
        </Seccion>

        <Seccion titulo="Detracciones">
          <CampoTexto control={control} name="cuenta_detracciones" label="Cuenta en el Banco de la Nación" inputMode="numeric" placeholder="00-000-000000" />
        </Seccion>

        {editable && <BarraCambios visible={pendientes} guardando={guardar.isPending} onDescartar={descartar} />}
      </fieldset>
      <ProtegerCambios pendientes={pendientes} />
    </form>
  )
}
