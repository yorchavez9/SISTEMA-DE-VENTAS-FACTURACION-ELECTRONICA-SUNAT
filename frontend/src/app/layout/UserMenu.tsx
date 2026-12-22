import { useNavigate } from 'react-router'
import { ChevronsUpDownIcon, CreditCardIcon, LogOutIcon, ShieldCheckIcon } from 'lucide-react'
import { useSesion } from '@/features/auth/sesion-context'
import { Avatar, AvatarFallback } from '@/components/ui/avatar'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { iniciales } from '@/lib/format'

/** Perfil del usuario en la barra superior: avatar, y en pantallas medianas también nombre y rol. */
export function UserMenu() {
  const { sesion, empresa, cerrarSesion } = useSesion()
  const navigate = useNavigate()
  if (!sesion) return null

  const salir = async () => {
    await cerrarSesion()
    navigate('/login', { replace: true })
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        aria-label="Menú de usuario"
        className="focus-ring hover:bg-accent data-[state=open]:bg-accent flex items-center gap-2.5 rounded-lg p-1 text-left transition-colors sm:pr-2"
      >
        <Avatar className="size-8 rounded-lg">
          <AvatarFallback className="bg-primary/12 text-primary rounded-lg text-xs font-medium">{iniciales(sesion.user.name)}</AvatarFallback>
        </Avatar>
        <span className="hidden max-w-44 leading-tight sm:grid">
          <span className="truncate text-sm font-medium">{sesion.user.name}</span>
          <span className="text-muted-foreground truncate text-xs">{empresa ? empresa.roles.join(', ') : sesion.user.email}</span>
        </span>
        <ChevronsUpDownIcon className="text-muted-foreground hidden size-4 sm:block" />
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" sideOffset={6} className="w-60">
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
        <DropdownMenuItem onSelect={() => navigate('/seguridad')}>
          <ShieldCheckIcon />
          Verificación en dos pasos
        </DropdownMenuItem>
        <DropdownMenuItem onSelect={salir} variant="destructive">
          <LogOutIcon />
          Cerrar sesión
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
