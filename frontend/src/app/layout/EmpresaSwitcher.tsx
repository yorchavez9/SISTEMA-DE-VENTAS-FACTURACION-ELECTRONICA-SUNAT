import { useState } from 'react'
import { useNavigate } from 'react-router'
import { toast } from 'sonner'
import { Building2Icon, CheckIcon, ChevronsUpDownIcon } from 'lucide-react'
import { useSesion } from '@/features/auth/sesion-context'
import { Button } from '@/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { mensajeError } from '@/lib/errors'

export function EmpresaSwitcher() {
  const { sesion, empresa, seleccionarEmpresa } = useSesion()
  const navigate = useNavigate()
  const [cambiando, setCambiando] = useState(false)
  const empresas = sesion?.empresas ?? []

  const cambiar = async (id: number) => {
    if (id === empresa?.id) return
    setCambiando(true)
    try {
      await seleccionarEmpresa(id)
      navigate('/')
      toast.success('Empresa cambiada.')
    } catch (e) {
      toast.error(mensajeError(e))
    } finally {
      setCambiando(false)
    }
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="outline" size="sm" className="max-w-72 min-w-0 shrink" disabled={cambiando}>
          <Building2Icon />
          <span className="truncate">{empresa ? `${empresa.ruc} · ${empresa.nombre_comercial ?? empresa.razon_social}` : 'Sin empresa'}</span>
          <ChevronsUpDownIcon className="opacity-50" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start" className="w-72">
        <DropdownMenuLabel>Empresas</DropdownMenuLabel>
        <DropdownMenuSeparator />
        {empresas.map((e) => (
          <DropdownMenuItem key={e.id} onSelect={() => cambiar(e.id)}>
            <div className="grid flex-1 leading-tight">
              <span className="truncate">{e.razon_social}</span>
              <span className="text-muted-foreground text-xs">RUC {e.ruc}</span>
            </div>
            {e.id === empresa?.id && <CheckIcon />}
          </DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
