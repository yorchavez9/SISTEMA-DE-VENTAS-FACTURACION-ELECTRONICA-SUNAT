import { useSyncExternalStore, type ComponentType } from 'react'
import { Link } from 'react-router'
import { useQuery } from '@tanstack/react-query'
import { useTheme } from 'next-themes'
import { BellIcon, CheckCircle2Icon, CheckIcon, Clock3Icon, MaximizeIcon, MinimizeIcon, MonitorIcon, MoonIcon, PackageXIcon, SunIcon, XCircleIcon } from 'lucide-react'
import { toast } from 'sonner'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { reportesApi, reportesKeys, type Alerta } from '@/features/reportes/api'
import { formatMoneda } from '@/lib/format'
import { cn } from '@/lib/utils'
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'

const TEMAS = [
  { valor: 'light', titulo: 'Claro', icono: SunIcon },
  { valor: 'dark', titulo: 'Oscuro', icono: MoonIcon },
  { valor: 'system', titulo: 'Sistema', icono: MonitorIcon },
] as const

/** Claro, oscuro o el del sistema operativo. */
export function SelectorTema() {
  const { theme, resolvedTheme, setTheme } = useTheme()
  const Icono = resolvedTheme === 'dark' ? MoonIcon : SunIcon

  return (
    <DropdownMenu>
      <Tooltip>
        <TooltipTrigger asChild>
          <DropdownMenuTrigger asChild>
            <Button variant="ghost" size="icon" aria-label="Cambiar tema">
              <Icono />
            </Button>
          </DropdownMenuTrigger>
        </TooltipTrigger>
        <TooltipContent>Tema</TooltipContent>
      </Tooltip>
      <DropdownMenuContent align="end" sideOffset={6} className="w-40">
        {TEMAS.map((t) => (
          <DropdownMenuItem key={t.valor} onSelect={() => setTheme(t.valor)}>
            <t.icono />
            {t.titulo}
            {theme === t.valor && <CheckIcon className="ml-auto" />}
          </DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

const suscribir = (cb: () => void) => {
  document.addEventListener('fullscreenchange', cb)
  return () => document.removeEventListener('fullscreenchange', cb)
}

/** Pantalla completa (como F11). Se oculta si el navegador no lo permite. */
export function PantallaCompleta() {
  const activa = useSyncExternalStore(suscribir, () => document.fullscreenElement !== null)
  if (!document.fullscreenEnabled) return null

  const alternar = async () => {
    try {
      if (activa) await document.exitFullscreen()
      else await document.documentElement.requestFullscreen()
    } catch {
      toast.error('El navegador no permitió la pantalla completa.')
    }
  }
  const titulo = activa ? 'Salir de pantalla completa' : 'Pantalla completa'

  return (
    <Tooltip>
      <TooltipTrigger asChild>
        {/* En el teléfono no aporta y quita espacio a la empresa; en tablet y PC sí (caja en pantalla completa). */}
        <Button variant="ghost" size="icon" className="hidden sm:inline-flex" aria-label={titulo} aria-pressed={activa} onClick={alternar}>
          {activa ? <MinimizeIcon /> : <MaximizeIcon />}
        </Button>
      </TooltipTrigger>
      <TooltipContent>{titulo}</TooltipContent>
    </Tooltip>
  )
}

const TEXTOS: Record<Alerta['clave'], { icono: ComponentType<{ className?: string }>; titulo: (a: Alerta) => string; detalle: string }> = {
  sunat_observados: { icono: XCircleIcon, titulo: (a) => `${a.cantidad} comprobante(s) rechazados o con error`, detalle: 'Revisar y corregir ante SUNAT' },
  sunat_en_proceso: { icono: Clock3Icon, titulo: (a) => `${a.cantidad} comprobante(s) en proceso`, detalle: 'Esperando respuesta de SUNAT' },
  cobrar_vencido: { icono: Clock3Icon, titulo: (a) => `${formatMoneda(a.monto ?? 0)} por cobrar vencido`, detalle: 'Gestionar la cobranza' },
  pagar_vencido: { icono: Clock3Icon, titulo: (a) => `${formatMoneda(a.monto ?? 0)} por pagar vencido`, detalle: 'Programar los pagos' },
  stock_bajo: { icono: PackageXIcon, titulo: (a) => `${a.cantidad} producto(s) en stock mínimo`, detalle: 'Reponer inventario' },
}

/** Campana: se actualiza cada minuto con la pestaña visible. El contador va en rojo si alguna alerta es crítica. */
export function Alertas() {
  const q = useQuery({ queryKey: reportesKeys.alertas, queryFn: reportesApi.alertas, refetchInterval: 60_000, staleTime: 30_000 })
  const alertas = q.data ?? []
  const criticas = alertas.filter((a) => a.nivel === 'critica').length

  return (
    <DropdownMenu>
      <Tooltip>
        <TooltipTrigger asChild>
          <DropdownMenuTrigger asChild>
            <Button variant="ghost" size="icon" className="relative" aria-label={alertas.length ? `Alertas: ${alertas.length}` : 'Alertas'}>
              <BellIcon />
              {alertas.length > 0 && (
                <span
                  className={cn(
                    'absolute top-1 right-1 grid h-4 min-w-4 place-items-center rounded-full px-1 text-[0.625rem] leading-none font-semibold text-white tabular-nums',
                    criticas ? 'bg-destructive-solid' : 'bg-primary-solid',
                  )}
                >
                  {alertas.length}
                </span>
              )}
            </Button>
          </DropdownMenuTrigger>
        </TooltipTrigger>
        <TooltipContent>Alertas</TooltipContent>
      </Tooltip>
      <DropdownMenuContent align="end" sideOffset={6} className="w-80">
        <DropdownMenuLabel className="flex items-center justify-between">
          Alertas
          {alertas.length > 0 && <span className="text-muted-foreground text-xs font-normal">{alertas.length} pendiente(s)</span>}
        </DropdownMenuLabel>
        <DropdownMenuSeparator />
        {q.isError ? (
          <p className="text-muted-foreground px-2 py-6 text-center text-sm">No se pudieron cargar las alertas.</p>
        ) : alertas.length === 0 ? (
          <p className="text-muted-foreground flex items-center justify-center gap-2 px-2 py-6 text-sm">
            <CheckCircle2Icon className="size-4 text-emerald-600 dark:text-emerald-400" />
            {q.isPending ? 'Cargando…' : 'Todo en orden'}
          </p>
        ) : (
          alertas.map((a) => {
            const t = TEXTOS[a.clave]
            return (
              <DropdownMenuItem key={a.clave} asChild className="items-start gap-3 py-2">
                <Link to={a.ruta}>
                  <span
                    className={cn('grid size-8 shrink-0 place-items-center rounded-md', a.nivel === 'critica' ? 'bg-destructive/10 text-destructive' : 'bg-primary/10 text-primary')}
                  >
                    <t.icono className="size-4" />
                  </span>
                  <span className="grid min-w-0 leading-tight">
                    <span className="text-sm font-medium">{t.titulo(a)}</span>
                    <span className="text-muted-foreground text-xs">{t.detalle}</span>
                  </span>
                </Link>
              </DropdownMenuItem>
            )
          })
        )}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}
