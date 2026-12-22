import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ExternalLinkIcon, Loader2Icon } from 'lucide-react'
import { empresaApi, empresaKeys, type ConsultaToken } from './api'
import { Carga, Estado, Seccion } from '@/features/configuracion/ajustes'
import { CampoSecreto } from '@/components/shared/Campos'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { Button } from '@/components/ui/button'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'

const schema = z.object({ token: z.string().trim().min(1, 'Ingrese el token.').max(1000).regex(/^\S+$/, 'El token no lleva espacios.') })

/** Token propio de cada empresa para consultar DNI y RUC (apisperu.com). */
export function ConsultaDniRucPage() {
  const q = useQuery({ queryKey: empresaKeys.consultaToken, queryFn: empresaApi.consultaToken })
  return (
    <>
      <PageHeader titulo="Consulta DNI y RUC" descripcion="Completa automáticamente nombre y dirección al registrar clientes y proveedores." />
      <Carga q={q}>{(d) => <Token datos={d} />}</Carga>
    </>
  )
}

function Token({ datos }: { datos: ConsultaToken }) {
  const queryClient = useQueryClient()
  const form = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema), defaultValues: { token: '' } })
  const aplicar = (d: ConsultaToken) => queryClient.setQueryData(empresaKeys.consultaToken, d)

  const guardar = useMutation({
    mutationFn: ({ token }: { token: string }) => empresaApi.guardarConsultaToken(token),
    onSuccess: (d) => {
      aplicar(d)
      form.reset()
      if (d.aviso) toast.warning(`Token guardado. Al probarlo con su RUC respondió: ${d.aviso}`)
      else toast.success('Token verificado y guardado.')
    },
    onError: (e) => {
      if (!aplicarErroresValidacion(e, form.setError)) toast.error(mensajeError(e))
    },
  })

  return (
    <>
      <Seccion titulo="Estado" descripcion="Sin token, los datos de clientes y proveedores se llenan a mano.">
        <div className="panel flex flex-wrap items-center justify-between gap-3 rounded-xl px-4 py-3.5">
          <div className="grid gap-0.5">
            <span className="text-sm font-medium">Servicio de apisperu.com</span>
            <span className="text-muted-foreground text-xs">Búsqueda por DNI y por RUC</span>
          </div>
          <Estado activo={datos.configurado} si="Activa" no="Sin configurar" />
        </div>
      </Seccion>

      <Seccion
        titulo={datos.configurado ? 'Reemplazar token' : 'Token de acceso'}
        descripcion={
          <>
            Obtenga su token en{' '}
            <a href="https://apisperu.com/servicios/dniruc/" target="_blank" rel="noreferrer" className="text-primary inline-flex items-center gap-0.5 underline-offset-4 hover:underline">
              apisperu.com
              <ExternalLinkIcon className="size-3" />
            </a>
            . Se guarda cifrado y nunca se vuelve a mostrar.
          </>
        }
      >
        <form onSubmit={form.handleSubmit((v) => guardar.mutate(v))} noValidate className="grid gap-4">
          <CampoSecreto
            control={form.control}
            name="token"
            label="Token"
            placeholder={datos.configurado ? 'Token guardado · escriba uno nuevo para reemplazarlo' : undefined}
            descripcion="Al guardarlo se prueba con una consulta del RUC de esta empresa."
          />
          <div className="flex flex-wrap justify-end gap-2">
            {datos.configurado && (
              <ConfirmDialog
                trigger={
                  <Button type="button" variant="ghost">
                    Quitar token
                  </Button>
                }
                titulo="¿Quitar el token?"
                descripcion="Los datos de clientes y proveedores se deberán llenar a mano."
                textoConfirmar="Quitar"
                destructivo
                onConfirmar={async () => {
                  try {
                    aplicar(await empresaApi.quitarConsultaToken())
                    toast.success('Token quitado.')
                  } catch (e) {
                    toast.error(mensajeError(e))
                  }
                }}
              />
            )}
            <Button type="submit" disabled={guardar.isPending}>
              {guardar.isPending && <Loader2Icon className="animate-spin" />}
              Verificar y guardar
            </Button>
          </div>
        </form>
      </Seccion>
    </>
  )
}
