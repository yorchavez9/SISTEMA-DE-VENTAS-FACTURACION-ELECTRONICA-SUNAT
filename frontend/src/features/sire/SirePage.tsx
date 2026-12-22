import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Loader2Icon, ShieldCheckIcon } from 'lucide-react'
import { toast } from 'sonner'
import { http } from '@/lib/http'
import { useSesion } from '@/features/auth/sesion-context'
import { ConfirmDialog } from '@/components/shared/ConfirmDialog'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Field, FieldDescription, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'

const CLAVE = ['sire'] as const

interface EstadoSire {
  activo: boolean
  periodos: unknown
}

const sireApi = {
  estado: async () => (await http.get<{ data: EstadoSire }>('/sire')).data.data,
  activar: async (input: Credenciales) => (await http.post<{ message: string }>('/sire/activar', input)).data.message,
  desactivar: async () => (await http.post<{ message: string }>('/sire/desactivar')).data.message,
}

type Credenciales = { sol_user: string; sol_pass: string; client_id: string; client_secret: string }
const EJEMPLOS: Credenciales = {
  sol_user: 'Ej.: USUARIO01',
  sol_pass: 'Su clave SOL',
  client_id: 'Ej.: 1a2b3c4d-…',
  client_secret: 'Clave de la aplicación SIRE',
}
const VACIAS: Credenciales = { sol_user: '', sol_pass: '', client_id: '', client_secret: '' }

/** SIRE, Registro de Compras Electrónico: trabaja contra SUNAT real con las credenciales de la empresa. */
export function SirePage() {
  const { puede } = useSesion()
  const qc = useQueryClient()
  const q = useQuery({ queryKey: CLAVE, queryFn: sireApi.estado, retry: false })
  const [desactivar, setDesactivar] = useState(false)

  return (
    <div className="grid max-w-2xl gap-6">
      <PageHeader
        titulo="SIRE: Registro de Compras Electrónico"
        descripcion="Se conecta con SUNAT real (no hay entorno de pruebas) con las credenciales de su empresa."
      />
      {q.error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(q.error)}</AlertDescription>
        </Alert>
      ) : !q.data ? (
        <Skeleton className="h-64" />
      ) : q.data.activo ? (
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2">
              <ShieldCheckIcon className="size-5" />
              SIRE activo <Badge>Conectado</Badge>
            </CardTitle>
            <CardDescription>
              {Array.isArray(q.data.periodos) ? `SUNAT informa ${q.data.periodos.length} periodos disponibles.` : 'SUNAT respondió la consulta de periodos.'} La
              propuesta, el resumen y la conciliación del registro de compras se agregan a continuación.
            </CardDescription>
          </CardHeader>
          {puede('sire.gestionar') && (
            <CardContent>
              <Button variant="outline" onClick={() => setDesactivar(true)}>
                Desactivar
              </Button>
            </CardContent>
          )}
        </Card>
      ) : puede('sire.gestionar') ? (
        <Activar onListo={() => void qc.invalidateQueries({ queryKey: CLAVE })} />
      ) : (
        <Alert>
          <AlertDescription>SIRE no está activado. Pida a un administrador que lo active.</AlertDescription>
        </Alert>
      )}
      <ConfirmDialog
        abierto={desactivar}
        onAbiertoChange={setDesactivar}
        titulo="¿Desactivar SIRE?"
        descripcion="La API borra las credenciales SIRE de la empresa. Para volver a usarlo deberá ingresarlas de nuevo."
        textoConfirmar="Desactivar"
        destructivo
        onConfirmar={async () => {
          try {
            toast.success(await sireApi.desactivar())
            await qc.invalidateQueries({ queryKey: CLAVE })
          } catch (e) {
            toast.error(mensajeError(e))
          }
        }}
      />
    </div>
  )
}

function Activar({ onListo }: { onListo: () => void }) {
  const [v, setV] = useState<Credenciales>(VACIAS)
  const [errores, setErrores] = useState<Partial<Record<keyof Credenciales, string>>>({})
  const m = useMutation({
    mutationFn: () => sireApi.activar(v),
    onSuccess: (mensaje) => {
      setV(VACIAS) // no se quedan en la pantalla
      toast.success(mensaje)
      onListo()
    },
    onError: (e) => {
      const campos: typeof errores = {}
      if (!aplicarErroresValidacion(e, (campo, error) => (campos[campo as keyof Credenciales] = error.message))) toast.error(mensajeError(e))
      setErrores(campos)
    },
  })
  const campo = (k: keyof Credenciales, label: string, tipo: 'text' | 'password', ayuda?: string) => (
    <Field data-invalid={!!errores[k]}>
      <FieldLabel htmlFor={`sire-${k}`}>{label}</FieldLabel>
      <Input placeholder={EJEMPLOS[k]} id={`sire-${k}`} type={tipo} autoComplete="off" value={v[k]} onChange={(e) => setV({ ...v, [k]: e.target.value })} />
      {errores[k] ? <FieldDescription className="text-destructive">{errores[k]}</FieldDescription> : ayuda && <FieldDescription>{ayuda}</FieldDescription>}
    </Field>
  )
  return (
    <Card>
      <CardHeader>
        <CardTitle>Activar SIRE</CardTitle>
        <CardDescription>
          Primero registre una aplicación en SUNAT SOL (menú SIRE → Registro de aplicaciones) para obtener su client_id y client_secret. Las credenciales pasan
          directo a la API de facturación: este sistema no las guarda.
        </CardDescription>
      </CardHeader>
      <CardContent>
        <form
          onSubmit={(e) => {
            e.preventDefault()
            m.mutate()
          }}
        >
          <FieldGroup>
            {campo('sol_user', 'Usuario SOL', 'text', 'El usuario secundario o principal de la clave SOL de la empresa.')}
            {campo('sol_pass', 'Clave SOL', 'password')}
            {campo('client_id', 'client_id de la aplicación SIRE', 'text')}
            {campo('client_secret', 'client_secret de la aplicación SIRE', 'password')}
            <Button type="submit" className="justify-self-start" disabled={m.isPending || Object.values(v).some((x) => x.trim() === '')}>
              {m.isPending && <Loader2Icon className="animate-spin" />}
              Activar
            </Button>
          </FieldGroup>
        </form>
      </CardContent>
    </Card>
  )
}
