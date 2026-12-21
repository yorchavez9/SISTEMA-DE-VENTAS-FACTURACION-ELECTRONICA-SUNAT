import { useNavigate } from 'react-router'
import { useTheme } from 'next-themes'
import { CreditCardIcon, LogOutIcon, MoonIcon, SunIcon } from 'lucide-react'
import { useSesion } from '@/features/auth/sesion-context'
import { Avatar, AvatarFallback } from '@/components/ui/avatar'
import { Button } from '@/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { iniciales } from '@/lib/format'

export function UserMenu() {
  const { sesion, empresa, cerrarSesion } = useSesion()
  const { resolvedTheme, setTheme } = useTheme()
  const navigate = useNavigate()
  if (!sesion) return null

  const salir = async () => {
    await cerrarSesion()
    navigate('/login', { replace: true })
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="ghost" size="icon" className="rounded-full" aria-label="Menú de usuario">
          <Avatar className="size-8">
            <AvatarFallback>{iniciales(sesion.user.name)}</AvatarFallback>
          </Avatar>
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-60">
        <DropdownMenuLabel className="grid leading-tight">
          <span className="truncate">{sesion.user.name}</span>
          <span className="text-muted-foreground truncate text-xs font-normal">{sesion.user.email}</span>
          {empresa && <span className="text-muted-foreground truncate text-xs font-normal">Rol: {empresa.roles.join(', ')}</span>}
        </DropdownMenuLabel>
        <DropdownMenuSeparator />
        {sesion.user.es_propietario && (
          <DropdownMenuItem onSelect={() => navigate('/cuenta')}>
            <CreditCardIcon />
            Mi cuenta y plan
          </DropdownMenuItem>
        )}
        <DropdownMenuItem onSelect={() => setTheme(resolvedTheme === 'dark' ? 'light' : 'dark')}>
          {resolvedTheme === 'dark' ? <SunIcon /> : <MoonIcon />}
          Tema {resolvedTheme === 'dark' ? 'claro' : 'oscuro'}
        </DropdownMenuItem>
        <DropdownMenuItem onSelect={salir} variant="destructive">
          <LogOutIcon />
          Cerrar sesión
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
