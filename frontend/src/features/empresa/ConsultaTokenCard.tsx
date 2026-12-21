import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Loader2Icon } from 'lucide-react'
import { empresaApi, empresaKeys, type ConsultaToken } from './api'
import { CampoTexto } from '@/components/shared/Campos'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'

const schema = z.object({ token: z.string().trim().min(1, 'Ingrese el token.').max(1000).regex(/^\S+$/, 'El token no lleva espacios.') })

/** Token propio de cada empresa para consultar DNI y RUC (apisperu.com). */
export function ConsultaTokenCard() {
  const queryClient = useQueryClient()
  const { data, error } = useQuery({ queryKey: empresaKeys.consultaToken, queryFn: empresaApi.consultaToken })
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
    <Card className="max-w-3xl">
      <CardHeader>
        <CardTitle className="flex items-center gap-2">
          Consulta de DNI y RUC
          {data && <Badge variant={data.configurado ? 'default' : 'outline'}>{data.configurado ? 'Configurada' : 'Sin configurar'}</Badge>}
        </CardTitle>
        <CardDescription>
          Completa los datos de clientes y proveedores. Obtenga su token en{' '}
          <a href="https://apisperu.com/servicios/dniruc/" target="_blank" rel="noreferrer" className="underline">
            apisperu.com
          </a>
          .
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-4">
        {error && (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(error)}</AlertDescription>
          </Alert>
        )}
        <form onSubmit={form.handleSubmit((v) => guardar.mutate(v))} noValidate className="grid gap-4">
          <CampoTexto
            control={form.control}
            name="token"
            label={data?.configurado ? 'Reemplazar token' : 'Token'}
            type="password"
            autoComplete="new-password"
            placeholder={data?.configurado ? '••••••••' : undefined}
            descripcion="Se guarda cifrado. Al guardarlo se prueba con una consulta del RUC de esta empresa."
          />
          <div className="flex justify-end gap-2">
            {data?.configurado && (
              <ConfirmDialog
                trigger={
                  <Button type="button" variant="outline">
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
      </CardContent>
    </Card>
  )
}
