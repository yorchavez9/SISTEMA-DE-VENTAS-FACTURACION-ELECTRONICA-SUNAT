import { Link, useNavigate } from 'react-router'
import { ArrowLeftIcon, CompassIcon } from 'lucide-react'
import { Button } from '@/components/ui/button'

export function NotFoundPage() {
  const navigate = useNavigate()
  return (
    <div className="flex flex-col items-center justify-center gap-4 py-24 text-center">
      <CompassIcon className="text-primary size-10" aria-hidden />
      <div className="grid gap-1">
        <p className="text-muted-foreground text-sm tabular-nums">Error 404</p>
        <h1 className="text-xl font-semibold tracking-tight">No encontramos esta página</h1>
        <p className="text-muted-foreground max-w-sm text-sm">Puede que el enlace esté mal escrito o que la página ya no exista.</p>
      </div>
      <div className="flex flex-wrap justify-center gap-2">
        <Button variant="outline" onClick={() => navigate(-1)}>
          <ArrowLeftIcon />
          Volver
        </Button>
        <Button asChild>
          <Link to="/">Ir al inicio</Link>
        </Button>
      </div>
    </div>
  )
}
