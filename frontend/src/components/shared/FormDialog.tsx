import type { ReactNode } from 'react'
import type { FieldValues, UseFormReturn } from 'react-hook-form'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Loader2Icon } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { cn } from '@/lib/utils'

interface Props<T extends FieldValues, R> {
  form: UseFormReturn<T>
  /** Consultas a refrescar tras guardar. */
  queryKey: readonly unknown[]
  titulo: string
  descripcion: string
  guardar: (valores: T) => Promise<R>
  onCerrar: () => void
  className?: string
  children: ReactNode
}

/** Diálogo de alta/edición. Se monta al abrirse, por eso recibe solo onCerrar. */
export function FormDialog<T extends FieldValues, R>({ form, queryKey, titulo, descripcion, guardar, onCerrar, className, children }: Props<T, R>) {
  const queryClient = useQueryClient()
  const m = useMutation({
    mutationFn: guardar,
    onSuccess: (r) => {
      queryClient.invalidateQueries({ queryKey })
      const apiError = (r as { api_error?: string | null } | undefined)?.api_error
      if (apiError) toast.warning(`Guardado, pero no se sincronizó con la API: ${apiError}`)
      else toast.success('Guardado.')
      onCerrar()
    },
    onError: (e) => {
      if (!aplicarErroresValidacion(e, form.setError)) toast.error(mensajeError(e))
    },
  })

  return (
    <Dialog open onOpenChange={(v) => !v && !m.isPending && onCerrar()}>
      <DialogContent className={cn('max-h-[90svh] overflow-y-auto sm:max-w-lg', className)}>
        <DialogHeader>
          <DialogTitle>{titulo}</DialogTitle>
          <DialogDescription>{descripcion}</DialogDescription>
        </DialogHeader>
        <form id="form-dialog" onSubmit={form.handleSubmit((v) => m.mutate(v as unknown as T))} noValidate className="grid gap-4 sm:grid-cols-2">
          {children}
        </form>
        <DialogFooter>
          <Button variant="outline" onClick={onCerrar} disabled={m.isPending}>
            Cancelar
          </Button>
          <Button type="submit" form="form-dialog" disabled={m.isPending}>
            {m.isPending && <Loader2Icon className="animate-spin" />}
            Guardar
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
