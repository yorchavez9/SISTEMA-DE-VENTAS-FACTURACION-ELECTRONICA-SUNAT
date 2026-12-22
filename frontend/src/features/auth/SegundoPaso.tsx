import { useState } from 'react'
import { Loader2Icon } from 'lucide-react'
import { PublicShell } from './PublicShell'
import { useSesion } from './sesion-context'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Field, FieldDescription, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { mensajeError } from '@/lib/errors'

/** Segundo paso del inicio de sesión: código de la aplicación de autenticación o uno de recuperación. */
export function SegundoPaso({ onListo, onVolver }: { onListo: () => void; onVolver: () => void }) {
  const { verificarDosPasos } = useSesion()
  const [recuperacion, setRecuperacion] = useState(false)
  const [valor, setValor] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [enviando, setEnviando] = useState(false)

  const enviar = async (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    setEnviando(true)
    try {
      await verificarDosPasos(recuperacion ? { recuperacion: valor.trim() } : { codigo: valor.replace(/\s/g, '') })
      onListo()
    } catch (err) {
      setError(mensajeError(err))
      setValor('')
    } finally {
      setEnviando(false)
    }
  }

  return (
    <PublicShell
      titulo="Verificación en dos pasos"
      descripcion={recuperacion ? 'Ingrese uno de sus códigos de recuperación' : 'Ingrese el código de 6 dígitos de su aplicación de autenticación'}
    >
      <form onSubmit={enviar} noValidate>
        <FieldGroup>
          {error && (
            <Alert variant="destructive">
              <AlertDescription>{error}</AlertDescription>
            </Alert>
          )}
          <Field>
            <FieldLabel htmlFor="codigo-dos-pasos">{recuperacion ? 'Código de recuperación' : 'Código'}</FieldLabel>
            <Input
              placeholder={recuperacion ? 'Código de recuperación' : '123456'}
              id="codigo-dos-pasos"
              key={String(recuperacion)}
              autoFocus
              autoComplete="one-time-code"
              inputMode={recuperacion ? 'text' : 'numeric'}
              maxLength={recuperacion ? 20 : 7}
              value={valor}
              onChange={(e) => setValor(e.target.value)}
            />
            {recuperacion && <FieldDescription>Cada código de recuperación sirve una sola vez.</FieldDescription>}
          </Field>
          <Button type="submit" disabled={enviando || valor.trim() === ''}>
            {enviando && <Loader2Icon className="animate-spin" />}
            Verificar
          </Button>
          <Button
            type="button"
            variant="link"
            onClick={() => {
              setRecuperacion(!recuperacion)
              setValor('')
              setError(null)
            }}
          >
            {recuperacion ? 'Usar el código de la aplicación' : 'No tengo el teléfono: usar un código de recuperación'}
          </Button>
          <Button type="button" variant="ghost" onClick={onVolver}>
            Volver
          </Button>
        </FieldGroup>
      </form>
    </PublicShell>
  )
}
