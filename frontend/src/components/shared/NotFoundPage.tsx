import { Link } from 'react-router'
import { Button } from '@/components/ui/button'

export function NotFoundPage() {
  return (
    <div className="flex flex-col items-center justify-center gap-3 py-24 text-center">
      <p className="text-4xl font-semibold">404</p>
      <p className="text-muted-foreground text-sm">La página no existe.</p>
      <Button variant="outline" asChild>
        <Link to="/">Ir al inicio</Link>
      </Button>
    </div>
  )
}
