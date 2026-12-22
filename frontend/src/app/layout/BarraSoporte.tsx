import { useState } from 'react'
import { useNavigate } from 'react-router'
import { Loader2Icon, LifeBuoyIcon } from 'lucide-react'
import { toast } from 'sonner'
import { useSesion } from '@/features/auth/sesion-context'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'

/** Siempre visible mientras soporte opera dentro de la cuenta de un cliente: todo queda en su auditoría. */
export function BarraSoporte({ nombre, cliente }: { nombre: string; cliente: string }) {
  const { terminarImpersonacion } = useSesion()
  const navigate = useNavigate()
  const [saliendo, setSaliendo] = useState(false)
  const volver = async () => {
    setSaliendo(true)
    try {
      await terminarImpersonacion()
      navigate('/plataforma', { replace: true })
    } catch (e) {
      toast.error(mensajeError(e))
      setSaliendo(false)
    }
  }
  return (
    <Alert className="border-amber-500/50 bg-amber-500/10">
      <LifeBuoyIcon />
      <AlertTitle>
        Modo soporte: {nombre} está dentro de la cuenta de {cliente}
      </AlertTitle>
      <AlertDescription className="flex flex-wrap items-center gap-3">
        Lo que haga queda en la auditoría del cliente como hecho por soporte.
        <Button size="sm" variant="outline" disabled={saliendo} onClick={volver}>
          {saliendo && <Loader2Icon className="animate-spin" />}
          Volver a la plataforma
        </Button>
      </AlertDescription>
    </Alert>
  )
}
