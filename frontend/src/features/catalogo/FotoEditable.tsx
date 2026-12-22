import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Loader2Icon, Trash2Icon, UploadIcon } from 'lucide-react'
import { catalogoKeys, imagenesApi, type Producto } from './api'
import { ventasKeys } from '@/features/ventas/api'
import { FotoProducto } from '@/components/shared/FotoProducto'
import { Button } from '@/components/ui/button'
import { mensajeError } from '@/lib/errors'

/** La foto se guarda al elegirla, aparte del formulario del producto. */
export function FotoEditable({ producto }: { producto: Producto }) {
  const queryClient = useQueryClient()
  const [url, setUrl] = useState(producto.imagen_url)
  const alGuardar = (p: Producto) => {
    setUrl(p.imagen_url)
    for (const queryKey of [catalogoKeys.productos, ventasKeys.productos]) queryClient.invalidateQueries({ queryKey })
  }
  const subir = useMutation({
    mutationFn: (f: File) => imagenesApi.subir(producto.id, f),
    onSuccess: (p) => {
      alGuardar(p)
      toast.success('Foto actualizada.')
    },
    onError: (e) => toast.error(mensajeError(e)),
  })
  const quitar = useMutation({ mutationFn: () => imagenesApi.quitar(producto.id), onSuccess: alGuardar, onError: (e) => toast.error(mensajeError(e)) })
  const ocupado = subir.isPending || quitar.isPending

  return (
    <div className="flex items-center gap-4 sm:col-span-2">
      <FotoProducto url={url} nombre={producto.nombre} prioridad className="size-20 shrink-0 rounded-xl" />
      <div className="grid gap-1.5">
        <div className="flex flex-wrap gap-2">
          <Button type="button" variant="outline" size="sm" asChild disabled={ocupado}>
            <label className="cursor-pointer">
              {subir.isPending ? <Loader2Icon className="animate-spin" /> : <UploadIcon />}
              {url ? 'Cambiar foto' : 'Subir foto'}
              <input
                type="file"
                accept="image/png,image/jpeg,image/webp"
                className="sr-only"
                disabled={ocupado}
                onChange={(e) => {
                  const f = e.target.files?.[0]
                  if (f) subir.mutate(f)
                  e.target.value = ''
                }}
              />
            </label>
          </Button>
          {url && (
            <Button type="button" variant="ghost" size="sm" disabled={ocupado} onClick={() => quitar.mutate()}>
              {quitar.isPending ? <Loader2Icon className="animate-spin" /> : <Trash2Icon />}
              Quitar
            </Button>
          )}
        </div>
        <p className="text-muted-foreground text-xs">JPG, PNG o WebP, máx. 4 MB</p>
      </div>
    </div>
  )
}
