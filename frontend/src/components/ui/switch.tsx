import * as React from 'react'
import { Switch as SwitchPrimitive } from 'radix-ui'
import { cn } from '@/lib/utils'

function Switch({ className, size = 'default', ...props }: React.ComponentProps<typeof SwitchPrimitive.Root> & { size?: 'sm' | 'default' }) {
  return (
    <SwitchPrimitive.Root
      data-slot="switch"
      data-size={size}
      className={cn(
        'peer group/switch focus-ring relative inline-flex shrink-0 cursor-pointer items-center rounded-full transition-colors duration-200 after:absolute after:-inset-x-3 after:-inset-y-2',
        'data-[size=default]:h-5 data-[size=default]:w-9 data-[size=sm]:h-4 data-[size=sm]:w-7',
        'data-checked:bg-primary-solid data-unchecked:bg-foreground/15 hover:data-unchecked:bg-foreground/22',
        'aria-invalid:outline-destructive data-disabled:cursor-not-allowed data-disabled:opacity-50',
        className,
      )}
      {...props}
    >
      <SwitchPrimitive.Thumb
        data-slot="switch-thumb"
        className="pointer-events-none block rounded-full bg-white shadow-sm transition-transform duration-200 group-data-[size=default]/switch:size-4 group-data-[size=sm]/switch:size-3 data-unchecked:translate-x-0.5 group-data-[size=default]/switch:data-checked:translate-x-[1.125rem] group-data-[size=sm]/switch:data-checked:translate-x-[0.875rem]"
      />
    </SwitchPrimitive.Root>
  )
}

export { Switch }
