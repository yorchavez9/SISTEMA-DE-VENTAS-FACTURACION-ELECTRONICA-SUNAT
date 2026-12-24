import { useState, type ReactNode } from 'react'
import { useMutation } from '@tanstack/react-query'
import { Loader2Icon } from 'lucide-react'
import { toast } from 'sonner'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { mensajeError } from '@/lib/errors'

/** Acción sensible sobre otra persona: se confirma con la contraseña de quien la hace. */
export function ContrasenaConfirmDialog({
  titulo,
  descripcion,
  textoConfirmar,
  onConfirmar,
  onCerrar,
}: {
  titulo: string
  descripcion: ReactNode
  textoConfirmar: string
  onConfirmar: (password: string) => Promise<void>
  onCerrar: () => void
}) {
  const [password, setPassword] = useState('')
  const m = useMutation({ mutationFn: () => onConfirmar(password), onSuccess: onCerrar, onError: (e) => toast.error(mensajeError(e)) })
  return (
    <Dialog open onOpenChange={(o) => !o && onCerrar()}>
      <DialogContent className="sm:max-w-sm">
        <DialogHeader>
          <DialogTitle>{titulo}</DialogTitle>
          <DialogDescription>{descripcion}</DialogDescription>
        </DialogHeader>
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault()
            m.mutate()
          }}
        >
          <Field>
            <FieldLabel htmlFor="password-confirmar">Su contraseña</FieldLabel>
            <Input
              id="password-confirmar"
              type="password"
              autoComplete="current-password"
              autoFocus
              placeholder="Su contraseña actual"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
            />
          </Field>
          <DialogFooter>
            <Button type="submit" variant="destructive" disabled={m.isPending || password === ''}>
              {m.isPending && <Loader2Icon className="animate-spin" />}
              {textoConfirmar}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}
