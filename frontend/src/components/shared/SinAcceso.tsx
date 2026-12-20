import { ShieldAlertIcon } from 'lucide-react'

export function SinAcceso({ mensaje = 'No tiene permisos para ver esta sección.' }: { mensaje?: string }) {
  return (
    <div className="flex flex-col items-center justify-center gap-2 py-24 text-center">
      <ShieldAlertIcon className="text-muted-foreground size-10" />
      <p className="font-medium">Acceso restringido</p>
      <p className="text-muted-foreground text-sm">{mensaje}</p>
    </div>
  )
}
