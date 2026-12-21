import { NavLink, useLocation } from 'react-router'
import { ReceiptTextIcon } from 'lucide-react'
import { navegacion, navegacionPlataforma } from '@/app/navigation'
import { useSesion } from '@/features/auth/sesion-context'
import { Badge } from '@/components/ui/badge'
import {
  Sidebar,
  SidebarContent,
  SidebarGroup,
  SidebarGroupLabel,
  SidebarHeader,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  SidebarRail,
} from '@/components/ui/sidebar'

export function AppSidebar() {
  const { puede, empresa, sesion } = useSesion()
  const { pathname } = useLocation()

  const grupos = (sesion?.user.es_superadmin ? navegacionPlataforma : navegacion)
    .map((g) => ({ ...g, items: g.items.filter((i) => !i.permiso || puede(i.permiso)) }))
    .filter((g) => g.items.length > 0)

  return (
    <Sidebar collapsible="icon">
      <SidebarHeader>
        <SidebarMenu>
          <SidebarMenuItem>
            <SidebarMenuButton size="lg" asChild>
              <NavLink to="/">
                <div className="bg-sidebar-primary text-sidebar-primary-foreground flex aspect-square size-8 items-center justify-center rounded-lg">
                  <ReceiptTextIcon className="size-4" />
                </div>
                <div className="grid flex-1 text-left text-sm leading-tight">
                  <span className="truncate font-semibold">Sistema de Ventas</span>
                  <span className="text-muted-foreground truncate text-xs">{empresa?.nombre_comercial ?? empresa?.razon_social}</span>
                </div>
              </NavLink>
            </SidebarMenuButton>
          </SidebarMenuItem>
        </SidebarMenu>
      </SidebarHeader>
      <SidebarContent>
        {grupos.map((grupo) => (
          <SidebarGroup key={grupo.titulo}>
            <SidebarGroupLabel>{grupo.titulo}</SidebarGroupLabel>
            <SidebarMenu>
              {grupo.items.map((item) => {
                const activo = item.ruta === '/' ? pathname === '/' : pathname.startsWith(item.ruta)
                return (
                  <SidebarMenuItem key={item.ruta}>
                    {item.fase ? (
                      <SidebarMenuButton disabled tooltip={`${item.titulo} (${item.fase})`} className="opacity-60">
                        <grupo.icono />
                        <span>{item.titulo}</span>
                        <Badge variant="outline" className="ml-auto text-[10px]">
                          {item.fase}
                        </Badge>
                      </SidebarMenuButton>
                    ) : (
                      <SidebarMenuButton asChild isActive={activo} tooltip={item.titulo}>
                        <NavLink to={item.ruta}>
                          <grupo.icono />
                          <span>{item.titulo}</span>
                        </NavLink>
                      </SidebarMenuButton>
                    )}
                  </SidebarMenuItem>
                )
              })}
            </SidebarMenu>
          </SidebarGroup>
        ))}
      </SidebarContent>
      <SidebarRail />
    </Sidebar>
  )
}
