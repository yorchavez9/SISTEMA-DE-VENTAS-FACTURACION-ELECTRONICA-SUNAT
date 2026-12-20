import { Loader2Icon } from 'lucide-react'

export function PantallaCarga() {
  return (
    <div className="flex min-h-svh items-center justify-center">
      <Loader2Icon className="text-muted-foreground size-6 animate-spin" />
    </div>
  )
}
