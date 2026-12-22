import { useState } from 'react'
import { NavLink, useLocation } from 'react-router'
import { ChevronRightIcon, ReceiptTextIcon } from 'lucide-react'
import { navegacion, navegacionPlataforma, type NavEntrada, type NavItem, type NavSeccion } from '@/app/navigation'
import { useSesion } from '@/features/auth/sesion-context'
import { useIconoEmpresa } from '@/features/empresa/icono'
import { Badge } from '@/components/ui/badge'
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import {
  Sidebar,
  SidebarContent,
  SidebarGroup,
  SidebarGroupLabel,
  SidebarHeader,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  SidebarMenuSub,
  SidebarMenuSubButton,
  SidebarMenuSubItem,
  SidebarRail,
  useSidebar,
} from '@/components/ui/sidebar'
import { cn } from '@/lib/utils'

const CLAVE_MENUS = 'sidebar_menus'

/** Ruta más específica que corresponde a la página actual: /compras/ordenes no marca también /compras. */
function rutaActiva(secciones: NavSeccion[], pathname: string): string | null {
  const rutas = secciones.flatMap((s) => s.entradas.flatMap((e) => (e.items ? e.items.map((i) => i.ruta) : [e.ruta])))
  const coincide = (r: string) => (r === '/' ? pathname === '/' : pathname === r || pathname.startsWith(`${r}/`))
  return rutas.filter(coincide).sort((a, b) => b.length - a.length)[0] ?? null
}

function leerMenus(): Record<string, boolean> {
  try {
    return JSON.parse(localStorage.getItem(CLAVE_MENUS) ?? '{}') as Record<string, boolean>
  } catch {
    return {}
  }
}

export function AppSidebar() {
  const { puede, empresa, sesion } = useSesion()
  const { pathname } = useLocation()
  const { isMobile, setOpenMobile } = useSidebar()
  const icono = useIconoEmpresa()

  const secciones = (sesion?.user.es_superadmin ? navegacionPlataforma : navegacion)
    .map((s) => ({
      ...s,
      entradas: s.entradas
        .map((e): NavEntrada | null => {
          if (!e.items) return !e.permiso || puede(e.permiso) ? e : null
          const items = e.items.filter((i) => !i.permiso || puede(i.permiso))
          return items.length > 0 ? { ...e, items } : null
        })
        .filter((e): e is NavEntrada => e !== null),
    }))
    .filter((s) => s.entradas.length > 0)
  const activa = rutaActiva(secciones, pathname)
  const contieneActiva = (e: NavEntrada) => !!e.items?.some((i) => i.ruta === activa)

  // Menús abiertos por el usuario (se recuerdan). El que contiene la página actual se abre al llegar a ella.
  const conActual = (menus: Record<string, boolean>) => {
    const actual = secciones.flatMap((s) => s.entradas).find(contieneActiva)
    return actual && !menus[actual.titulo] ? { ...menus, [actual.titulo]: true } : menus
  }
  const [abiertos, setAbiertos] = useState(() => conActual(leerMenus()))
  const [ruta, setRuta] = useState(pathname)
  if (ruta !== pathname) {
    setRuta(pathname)
    setAbiertos(conActual(abiertos))
  }
  const alternar = (titulo: string, abierto: boolean) => {
    const nuevos = { ...abiertos, [titulo]: abierto }
    setAbiertos(nuevos)
    localStorage.setItem(CLAVE_MENUS, JSON.stringify(nuevos))
  }
  // En el móvil el menú es un panel: se cierra al elegir una página.
  const alNavegar = () => isMobile && setOpenMobile(false)

  return (
    <Sidebar collapsible="icon">
      <SidebarHeader>
        <SidebarMenu>
          <SidebarMenuItem>
            <SidebarMenuButton size="lg" asChild tooltip="Sistema de Ventas">
              <NavLink to="/" onClick={alNavegar}>
                {icono ? (
                  <img src={icono} alt="" className="aspect-square size-8 shrink-0 rounded-lg object-cover" />
                ) : (
                  <div className="bg-sidebar-primary text-sidebar-primary-foreground flex aspect-square size-8 items-center justify-center rounded-lg">
                    <ReceiptTextIcon className="size-4" />
                  </div>
                )}
                <div className="grid flex-1 text-left text-sm leading-tight">
                  <span className="truncate font-semibold">Sistema de Ventas</span>
                  <span className="text-muted-foreground truncate text-xs">{empresa?.nombre_comercial ?? empresa?.razon_social ?? 'Plataforma'}</span>
                </div>
              </NavLink>
            </SidebarMenuButton>
          </SidebarMenuItem>
        </SidebarMenu>
      </SidebarHeader>
      {/* Solo la navegación se desplaza, sin barras visibles (Firefox: scrollbar-width; Chrome, Edge y Safari: ::-webkit-scrollbar). */}
      <SidebarContent className="overflow-x-hidden overscroll-contain [scrollbar-width:none] group-data-[collapsible=icon]:overflow-auto group-data-[collapsible=icon]:overflow-x-hidden [&::-webkit-scrollbar]:hidden">
        {secciones.map((seccion) => (
          <SidebarGroup key={seccion.titulo} className="py-1">
            <SidebarGroupLabel className="text-sidebar-foreground/50 h-7 text-[11px] font-medium tracking-wider uppercase">{seccion.titulo}</SidebarGroupLabel>
            <SidebarMenu className="gap-0.5">
              {seccion.entradas.map((entrada) =>
                entrada.items ? (
                  <Desplegable
                    key={entrada.titulo}
                    entrada={entrada}
                    items={entrada.items}
                    activa={activa}
                    abierto={abiertos[entrada.titulo] ?? contieneActiva(entrada)}
                    onAbiertoChange={(a) => alternar(entrada.titulo, a)}
                    onNavegar={alNavegar}
                  />
                ) : (
                  <SidebarMenuItem key={entrada.ruta}>
                    <SidebarMenuButton asChild isActive={entrada.ruta === activa} tooltip={entrada.titulo}>
                      <NavLink to={entrada.ruta} onClick={alNavegar}>
                        <entrada.icono />
                        <span>{entrada.titulo}</span>
                      </NavLink>
                    </SidebarMenuButton>
                  </SidebarMenuItem>
                ),
              )}
            </SidebarMenu>
          </SidebarGroup>
        ))}
      </SidebarContent>
      <SidebarRail />
    </Sidebar>
  )
}

interface DesplegableProps {
  entrada: NavEntrada
  items: NavItem[]
  activa: string | null
  abierto: boolean
  onAbiertoChange: (abierto: boolean) => void
  onNavegar: () => void
}

/** Menú con submenú: se despliega en línea; con el sidebar compacto, sus páginas se abren en un menú flotante. */
function Desplegable({ entrada, items, activa, abierto, onAbiertoChange, onNavegar }: DesplegableProps) {
  const { state, isMobile } = useSidebar()
  const contiene = items.some((i) => i.ruta === activa)

  if (state === 'collapsed' && !isMobile) {
    return (
      <SidebarMenuItem>
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <SidebarMenuButton isActive={contiene} tooltip={entrada.titulo}>
              <entrada.icono />
              <span>{entrada.titulo}</span>
            </SidebarMenuButton>
          </DropdownMenuTrigger>
          <DropdownMenuContent side="right" align="start" sideOffset={8} className="min-w-52">
            <DropdownMenuLabel className="text-muted-foreground text-xs font-medium">{entrada.titulo}</DropdownMenuLabel>
            <DropdownMenuSeparator />
            {items.map((item) =>
              item.fase ? (
                <DropdownMenuItem key={item.ruta} disabled>
                  {item.titulo}
                  <Fase fase={item.fase} />
                </DropdownMenuItem>
              ) : (
                <DropdownMenuItem key={item.ruta} asChild className={cn(item.ruta === activa && 'bg-accent font-medium')}>
                  <NavLink to={item.ruta}>{item.titulo}</NavLink>
                </DropdownMenuItem>
              ),
            )}
          </DropdownMenuContent>
        </DropdownMenu>
      </SidebarMenuItem>
    )
  }

  return (
    <Collapsible asChild open={abierto} onOpenChange={onAbiertoChange} className="group/menu">
      <SidebarMenuItem>
        <CollapsibleTrigger asChild>
          <SidebarMenuButton tooltip={entrada.titulo} className={cn(contiene && !abierto && 'text-sidebar-accent-foreground font-medium')}>
            <entrada.icono />
            <span>{entrada.titulo}</span>
            <ChevronRightIcon className="text-sidebar-foreground/50 ml-auto transition-transform duration-200 ease-out group-data-[state=open]/menu:rotate-90" />
          </SidebarMenuButton>
        </CollapsibleTrigger>
        <CollapsibleContent className="data-[state=closed]:animate-collapsible-up data-[state=open]:animate-collapsible-down overflow-hidden">
          <SidebarMenuSub className="mr-0 gap-0.5 py-1 pr-0">
            {items.map((item) => (
              <SidebarMenuSubItem key={item.ruta}>
                {item.fase ? (
                  <SidebarMenuSubButton aria-disabled className="pointer-events-none opacity-50">
                    <span>{item.titulo}</span>
                    <Fase fase={item.fase} />
                  </SidebarMenuSubButton>
                ) : (
                  <SidebarMenuSubButton asChild isActive={item.ruta === activa}>
                    <NavLink to={item.ruta} onClick={onNavegar}>
                      <span>{item.titulo}</span>
                    </NavLink>
                  </SidebarMenuSubButton>
                )}
              </SidebarMenuSubItem>
            ))}
          </SidebarMenuSub>
        </CollapsibleContent>
      </SidebarMenuItem>
    </Collapsible>
  )
}

function Fase({ fase }: { fase: string }) {
  return (
    <Badge variant="outline" className="ml-auto h-4 px-1.5 text-[10px] font-normal">
      {fase}
    </Badge>
  )
}
