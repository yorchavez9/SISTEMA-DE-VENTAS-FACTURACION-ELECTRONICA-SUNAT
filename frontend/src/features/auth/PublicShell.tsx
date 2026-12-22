import type { ReactNode } from 'react'
import { ReceiptTextIcon } from 'lucide-react'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'

/** Marco de las páginas sin sesión (login, registro, contraseña). */
export function PublicShell({ titulo, descripcion, ancho = 'max-w-sm', children, pie }: { titulo: string; descripcion: string; ancho?: string; children: ReactNode; pie?: ReactNode }) {
  return (
    <div className="bg-muted flex min-h-svh items-center justify-center p-6">
      <div className={`flex w-full flex-col gap-6 ${ancho}`}>
        <div className="flex items-center gap-2 self-center font-semibold">
          <div className="bg-primary-solid text-primary-foreground flex size-7 items-center justify-center rounded-md">
            <ReceiptTextIcon className="size-4" />
          </div>
          Sistema de Ventas
        </div>
        <Card>
          <CardHeader className="text-center">
            <CardTitle className="text-xl">{titulo}</CardTitle>
            <CardDescription>{descripcion}</CardDescription>
          </CardHeader>
          <CardContent>{children}</CardContent>
        </Card>
        {pie && <p className="text-muted-foreground text-center text-sm">{pie}</p>}
      </div>
    </div>
  )
}
