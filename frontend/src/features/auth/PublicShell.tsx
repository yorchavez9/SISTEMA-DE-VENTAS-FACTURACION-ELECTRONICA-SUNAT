import type { ReactNode } from 'react'
import { Link } from 'react-router'
import { useTheme } from 'next-themes'
import { ArrowRightIcon, BoxesIcon, ChartColumnIcon, Loader2Icon, MoonIcon, ReceiptTextIcon, SunIcon, TruckIcon, WalletIcon } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { cn } from '@/lib/utils'

const ANIO = new Date().getFullYear()

function Marca() {
  return (
    <Link to="/login" className="flex items-center gap-2.5 font-semibold tracking-tight">
      <div className="bg-primary-solid text-primary-foreground flex size-9 items-center justify-center rounded-xl shadow-sm">
        <ReceiptTextIcon className="size-5" />
      </div>
      <span className="text-lg">Sistema de Ventas</span>
    </Link>
  )
}

function CambiarTema() {
  const { resolvedTheme, setTheme } = useTheme()
  const oscuro = resolvedTheme === 'dark'
  return (
    <button
      type="button"
      onClick={() => setTheme(oscuro ? 'light' : 'dark')}
      aria-label={oscuro ? 'Usar tema claro' : 'Usar tema oscuro'}
      className="text-muted-foreground hover:text-foreground hover:bg-accent flex size-9 items-center justify-center rounded-full border transition-colors"
    >
      {oscuro ? <SunIcon className="size-4" /> : <MoonIcon className="size-4" />}
    </button>
  )
}

/** Iconos grandes del negocio que flotan muy tenues en el fondo. */
const FIGURAS: { icono: LucideIcon; clase: string; retraso: string }[] = [
  { icono: ReceiptTextIcon, clase: 'top-[12%] left-[6%] size-40 -rotate-12', retraso: '0s' },
  { icono: BoxesIcon, clase: 'bottom-[10%] left-[12%] size-32 rotate-6', retraso: '-2s' },
  { icono: WalletIcon, clase: 'top-[16%] right-[8%] size-36 rotate-12', retraso: '-4s' },
  { icono: ChartColumnIcon, clase: 'right-[12%] bottom-[14%] size-44 -rotate-6', retraso: '-1s' },
  { icono: TruckIcon, clase: 'top-[48%] left-[2%] size-24 rotate-3', retraso: '-3s' },
]

function Fondo() {
  return (
    <div aria-hidden className="pointer-events-none absolute inset-0 overflow-hidden">
      <div className="absolute inset-0 bg-[linear-gradient(to_right,var(--border)_1px,transparent_1px),linear-gradient(to_bottom,var(--border)_1px,transparent_1px)] bg-[size:56px_56px] opacity-40" />
      {FIGURAS.map(({ icono: Icono, clase, retraso }, i) => (
        <div key={i} className={cn('absolute hidden md:block', clase)}>
          <Icono strokeWidth={1} className="animate-flotar size-full text-foreground/[0.05] motion-reduce:animate-none" style={{ animationDelay: retraso }} />
        </div>
      ))}
    </div>
  )
}

/** Entrada escalonada de los bloques del formulario. */
export function Aparecer({ orden = 0, className, children }: { orden?: number; className?: string; children: ReactNode }) {
  return (
    <div
      className={cn('animate-in fade-in slide-in-from-bottom-3 fill-mode-both duration-500 motion-reduce:animate-none', className)}
      style={{ animationDelay: `${80 + orden * 70}ms` }}
    >
      {children}
    </div>
  )
}

/**
 * Marco de las páginas sin sesión (login, registro, contraseña): fondo del tema (claro u oscuro) con una retícula y
 * figuras tenues, y el formulario centrado en una tarjeta.
 */
export function PublicShell({
  titulo,
  descripcion,
  ancho = 'max-w-md',
  pestana,
  children,
  pie,
}: {
  titulo: string
  descripcion: string
  ancho?: string
  pestana?: 'login' | 'registro'
  children: ReactNode
  pie?: ReactNode
}) {
  return (
    <div className="bg-background relative flex min-h-svh flex-col">
      <Fondo />

      <header className="relative flex items-center justify-between px-6 py-5 sm:px-10">
        <Marca />
        <div className="text-muted-foreground flex items-center gap-4 text-sm">
          {pestana === 'login' && (
            <p className="hidden sm:block">
              ¿No tiene cuenta?{' '}
              <Link to="/registro" className="text-primary font-medium underline-offset-4 hover:underline">
                Crear cuenta
              </Link>
            </p>
          )}
          {pestana === 'registro' && (
            <p className="hidden sm:block">
              ¿Ya tiene cuenta?{' '}
              <Link to="/login" className="text-primary font-medium underline-offset-4 hover:underline">
                Ingresar
              </Link>
            </p>
          )}
          <CambiarTema />
        </div>
      </header>

      <main className="relative flex flex-1 items-center justify-center px-4 py-8 sm:px-6">
        <div
          className={cn(
            'bg-card text-card-foreground animate-in fade-in zoom-in-95 slide-in-from-bottom-4 w-full rounded-2xl p-7 border shadow-xl shadow-black/5 duration-500 sm:p-10 motion-reduce:animate-none dark:shadow-black/40',
            ancho,
          )}
        >
          <div className="grid gap-7">
            <Aparecer orden={1} className="grid gap-2 text-center">
              <h1 className="text-2xl font-semibold tracking-tight sm:text-3xl">{titulo}</h1>
              {descripcion && <p className="text-muted-foreground text-sm sm:text-base">{descripcion}</p>}
            </Aparecer>
            {/* Campos más altos que en el resto del sistema: aquí el formulario es el protagonista. */}
            <Aparecer
              orden={2}
              className="[&_[data-slot=input-group]]:h-11 [&_[data-slot=input-group]]:rounded-lg [&_[data-slot=input-group-control]]:h-full [&_input]:text-[15px] [&_input[data-slot=input]]:h-11 [&_input[data-slot=input]]:rounded-lg"
            >
              {children}
            </Aparecer>
            {pie && (
              <Aparecer orden={4}>
                <p className="text-muted-foreground border-t pt-6 text-center text-sm">{pie}</p>
              </Aparecer>
            )}
          </div>
        </div>
      </main>

      <footer className="relative py-5 text-center text-muted-foreground text-xs">
        © {ANIO} Sistema de Ventas · Facturación electrónica conectada con SUNAT
      </footer>
    </div>
  )
}

/** Botón principal: color sólido, se eleva un poco y la flecha avanza al pasar el puntero. */
export function BotonEnviar({ cargando, children, className }: { cargando: boolean; children: ReactNode; className?: string }) {
  return (
    <Button
      type="submit"
      size="lg"
      disabled={cargando}
      className={cn('group h-11 w-full rounded-lg text-[15px] font-medium shadow-sm transition-all hover:shadow-md active:scale-[0.99]', className)}
    >
      {cargando && <Loader2Icon className="animate-spin" />}
      {children}
      {!cargando && <ArrowRightIcon className="transition-transform group-hover:translate-x-1" />}
    </Button>
  )
}
