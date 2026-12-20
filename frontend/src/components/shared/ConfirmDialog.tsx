import { useState, type ReactNode } from 'react'
import { Loader2Icon } from 'lucide-react'
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
  AlertDialogTrigger,
} from '@/components/ui/alert-dialog'

interface Props {
  /** Elemento que abre el diálogo (modo no controlado). */
  trigger?: ReactNode
  /** Modo controlado (p. ej. abierto desde un menú desplegable). */
  abierto?: boolean
  onAbiertoChange?: (v: boolean) => void
  titulo: string
  descripcion: ReactNode
  textoConfirmar?: string
  destructivo?: boolean
  onConfirmar: () => Promise<unknown> | void
}

/** Confirmación para acciones irreversibles. Mantiene el diálogo abierto mientras se procesa. */
export function ConfirmDialog({ trigger, abierto: abiertoProp, onAbiertoChange, titulo, descripcion, textoConfirmar = 'Confirmar', destructivo, onConfirmar }: Props) {
  const [abiertoLocal, setAbiertoLocal] = useState(false)
  const abierto = abiertoProp ?? abiertoLocal
  const setAbierto = (v: boolean) => (onAbiertoChange ?? setAbiertoLocal)(v)
  const [procesando, setProcesando] = useState(false)

  const confirmar = async (e: React.MouseEvent) => {
    e.preventDefault()
    setProcesando(true)
    try {
      await onConfirmar()
      setAbierto(false)
    } finally {
      setProcesando(false)
    }
  }

  return (
    <AlertDialog open={abierto} onOpenChange={(v) => !procesando && setAbierto(v)}>
      {trigger && <AlertDialogTrigger asChild>{trigger}</AlertDialogTrigger>}
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{titulo}</AlertDialogTitle>
          <AlertDialogDescription>{descripcion}</AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogCancel disabled={procesando}>Cancelar</AlertDialogCancel>
          <AlertDialogAction onClick={confirmar} disabled={procesando} variant={destructivo ? 'destructive' : 'default'}>
            {procesando && <Loader2Icon className="animate-spin" />}
            {textoConfirmar}
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  )
}
