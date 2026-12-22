import * as React from 'react'
import { cn } from '@/lib/utils'

/** Tecla de un atajo, al estilo del Kbd de shadcn/ui. */
function Kbd({ className, ...props }: React.ComponentProps<'kbd'>) {
  return (
    <kbd
      data-slot="kbd"
      className={cn(
        'pointer-events-none inline-flex h-5 min-w-5 items-center justify-center rounded-md bg-current/12 px-1 font-sans text-[0.7rem] font-medium tabular-nums select-none',
        className,
      )}
      {...props}
    />
  )
}

export { Kbd }
