import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ImageIcon, Loader2Icon, UploadIcon } from 'lucide-react'
import { empresaApi, empresaKeys, type Empresa } from './api'
import { avisarSincronizacion, useFormEmpresa } from './formEmpresa'
import { useSesion } from '@/features/auth/sesion-context'
import { BarraCambios, Campos, Carga, ProtegerCambios, Seccion } from '@/features/configuracion/ajustes'
import { CampoOpciones, CampoSwitch, CampoTexto } from '@/components/shared/Campos'
import { PageHeader } from '@/components/shared/PageHeader'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'

function useEmpresa() {
  return useQuery({ queryKey: empresaKeys.empresa, queryFn: empresaApi.obtener })
}

/* ---------------- Perfil ---------------- */

const CAMPOS_PERFIL = ['razon_social', 'nombre_comercial', 'telefono', 'email', 'direccion', 'ubigeo', 'departamento', 'provincia', 'distrito'] as const

export function EmpresaPage() {
  return (
    <>
      <PageHeader titulo="Perfil de la empresa" descripcion="Cómo se identifica su empresa en comprobantes y documentos." />
      <Carga q={useEmpresa()}>{(e) => <Perfil empresa={e} />}</Carga>
    </>
  )
}

function Perfil({ empresa }: { empresa: Empresa }) {
  const editable = useSesion().puede('empresa.editar')
  const { form, guardar, enviar, pendientes, descartar } = useFormEmpresa(empresa, CAMPOS_PERFIL, 'Perfil actualizado.')
  const { control } = form

  return (
    <form onSubmit={enviar} noValidate>
      <fieldset disabled={!editable} className="grid">
        <Seccion titulo="Identidad" descripcion="El logo y los nombres aparecen en el encabezado de cada comprobante.">
          <Logo tieneLogo={empresa.tiene_logo} editable={editable} />
          <Campos>
            <div className="grid gap-1.5 md:col-span-2">
              <span className="text-sm font-medium">RUC</span>
              <span className="text-muted-foreground text-sm tabular-nums">{empresa.ruc} · no se puede cambiar</span>
            </div>
            <CampoTexto control={control} name="razon_social" label="Razón social" className="md:col-span-2" />
            <CampoTexto
              control={control}
              name="nombre_comercial"
              label="Nombre comercial"
              className="md:col-span-2"
              descripcion="Opcional. El nombre con el que lo conocen sus clientes."
            />
          </Campos>
        </Seccion>

        <Seccion titulo="Contacto" descripcion="Se imprimen en sus comprobantes para que sus clientes puedan comunicarse.">
          <Campos>
            <CampoTexto control={control} name="telefono" label="Teléfono" inputMode="tel" autoComplete="tel" />
            <CampoTexto control={control} name="email" label="Correo" type="email" autoComplete="email" />
          </Campos>
        </Seccion>

        <Seccion titulo="Dirección fiscal" descripcion="La registrada en SUNAT. Se usa en todos los comprobantes electrónicos.">
          <Campos>
            <CampoTexto control={control} name="direccion" label="Dirección" className="md:col-span-2" />
            <CampoTexto control={control} name="ubigeo" label="Ubigeo" inputMode="numeric" maxLength={6} descripcion="Código de 6 dígitos del distrito." />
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
    <div className="flex items-center gap-4">
      <div className="panel grid size-20 shrink-0 place-items-center overflow-hidden rounded-xl">
        {tieneLogo && url ? <img src={url} alt="Logo de la empresa" className="size-full object-contain p-1.5" /> : <ImageIcon className="text-muted-foreground size-6" />}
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
        <p className="text-muted-foreground text-xs">PNG o JPG, hasta 2 MB. Se guarda al elegirlo.</p>
      </div>
    </div>
  )
}

/* ---------------- Comprobantes ---------------- */

const CAMPOS_COMPROBANTES = ['boleta_envio_default', 'envio_diferido', 'mensaje_agradecimiento'] as const

export function ComprobantesAjustesPage() {
  return (
    <>
      <PageHeader titulo="Comprobantes" descripcion="Cómo se envían a SUNAT y qué dicen al imprimirse." />
      <Carga q={useEmpresa()}>{(e) => <Comprobantes empresa={e} />}</Carga>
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
        <Seccion titulo="Envío de boletas" descripcion="Opción que aparece marcada al emitir una boleta. Se puede cambiar en cada una.">
          <CampoOpciones
            control={control}
            name="boleta_envio_default"
            label="Por defecto"
            disabled={!editable}
            opciones={[
              { value: 'individual', label: 'Una por una', descripcion: 'Cada boleta se envía a SUNAT en cuanto se emite.' },
              {
                value: 'resumen',
                label: 'En el resumen diario',
                descripcion: 'Las boletas del día se envían juntas desde Facturación › Resúmenes diarios, dentro de los 7 días.',
              },
            ]}
          />
        </Seccion>

        <Seccion titulo="Momento del envío" descripcion="Cuándo salen a SUNAT las facturas, las notas y las boletas que no van en el resumen.">
          <CampoSwitch
            control={control}
            name="envio_diferido"
            label="Revisar antes de enviar"
            disabled={!editable}
            descripcion="Quedan pendientes hasta que usted los envíe. Desactivado: se envían a SUNAT en cuanto se emiten."
          />
        </Seccion>

        <Seccion titulo="Impresión" descripcion="Texto que acompaña a sus comprobantes impresos y en PDF.">
          <CampoTexto
            control={control}
            name="mensaje_agradecimiento"
            label="Mensaje al pie"
            maxLength={250}
            placeholder="¡Gracias por su compra!"
            descripcion="Opcional. Hasta 250 caracteres."
          />
        </Seccion>

        {editable && <BarraCambios visible={pendientes} guardando={guardar.isPending} onDescartar={descartar} />}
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
      <PageHeader titulo="Tributos" descripcion="Regímenes de retención, percepción y detracción que aplica su empresa." />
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
        <Seccion titulo="Designaciones de SUNAT" descripcion="Actívelas solo si SUNAT designó a su empresa. Puede verificarlo en la consulta RUC.">
          <div className="grid gap-5">
            <CampoSwitch
              control={control}
              name="es_agente_retencion"
              label="Agente de retención"
              disabled={!editable}
              descripcion="Retiene un porcentaje de lo que paga a sus proveedores y emite comprobantes de retención."
            />
            <CampoSwitch
              control={control}
              name="es_agente_percepcion"
              label="Agente de percepción"
              disabled={!editable}
              descripcion="Cobra a sus clientes un porcentaje adicional en sus ventas y emite comprobantes de percepción."
            />
          </div>
        </Seccion>

        <Seccion titulo="Detracciones" descripcion="Para las ventas sujetas al sistema de detracciones (SPOT).">
          <CampoTexto
            control={control}
            name="cuenta_detracciones"
            label="Cuenta en el Banco de la Nación"
            inputMode="numeric"
            placeholder="00-000-000000"
            descripcion="Donde sus clientes depositan la detracción. Se informa en las facturas sujetas."
          />
        </Seccion>

        {editable && <BarraCambios visible={pendientes} guardando={guardar.isPending} onDescartar={descartar} />}
      </fieldset>
      <ProtegerCambios pendientes={pendientes} />
    </form>
  )
}
