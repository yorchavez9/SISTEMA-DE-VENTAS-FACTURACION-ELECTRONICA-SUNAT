import { useState } from 'react'
import { PackageIcon } from 'lucide-react'
import { cn } from '@/lib/utils'

/**
 * Foto de un producto con proporción fija y carga diferida. Sin foto (o si falla), un placeholder
 * con las iniciales: así la cuadrícula no salta mientras cargan las imágenes.
 */
export function FotoProducto({ url, nombre, className, prioridad }: { url: string | null | undefined; nombre: string; className?: string; prioridad?: boolean }) {
  const [estado, setEstado] = useState<'cargando' | 'lista' | 'error'>('cargando')
  const iniciales = nombre
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase())
    .join('')

  return (
    <div className={cn('@container bg-muted relative isolate grid aspect-square place-items-center overflow-hidden', className)}>
      {(!url || estado !== 'lista') && (
        <span className="text-muted-foreground/70 grid place-items-center gap-1" aria-hidden>
          {iniciales ? <span className="text-[clamp(0.7rem,28cqi,1.6rem)] font-semibold tracking-tight">{iniciales}</span> : <PackageIcon className="size-1/3" />}
        </span>
      )}
      {url && estado !== 'error' && (
        <img
          key={url}
          src={url}
          alt={nombre}
          loading={prioridad ? 'eager' : 'lazy'}
          decoding="async"
          draggable={false}
          onLoad={() => setEstado('lista')}
          onError={() => setEstado('error')}
          className={cn('absolute inset-0 size-full object-cover transition-opacity duration-300', estado === 'lista' ? 'opacity-100' : 'opacity-0')}
        />
      )}
    </div>
  )
}
