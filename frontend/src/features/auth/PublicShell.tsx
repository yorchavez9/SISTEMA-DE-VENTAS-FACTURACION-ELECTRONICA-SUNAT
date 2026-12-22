import { useEffect, useState, type CSSProperties, type ReactNode } from 'react'
import { Link } from 'react-router'
import { useTheme } from 'next-themes'
import {
  ArrowRightIcon,
  BadgeCheckIcon,
  Loader2Icon,
  BoxesIcon,
  Building2Icon,
  MoonIcon,
  ReceiptTextIcon,
  ShieldCheckIcon,
  SunIcon,
  TrendingUpIcon,
} from 'lucide-react'
import { Button } from '@/components/ui/button'
import { cn } from '@/lib/utils'

const ANIO = new Date().getFullYear()
const PALABRAS = ['Vender', 'Facturar', 'Cobrar', 'Controlar su stock']

function Marca({ claro = false }: { claro?: boolean }) {
  return (
    <Link to="/login" className="flex items-center gap-2.5 font-semibold tracking-tight">
      <div
        className={cn(
          'relative flex size-9 items-center justify-center overflow-hidden rounded-xl shadow-lg',
          claro ? 'bg-white/15 ring-1 ring-white/30 backdrop-blur' : 'bg-gradient-to-br from-indigo-500 to-violet-600 text-white shadow-indigo-500/30',
        )}
      >
        <ReceiptTextIcon className="size-5" />
      </div>
      <span className="text-lg">Sistema de Ventas</span>
    </Link>
  )
}

/** La palabra del titular cambia cada pocos segundos. */
function PalabraRotativa() {
  const [i, setI] = useState(0)
  useEffect(() => {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return
    const t = setInterval(() => setI((v) => (v + 1) % PALABRAS.length), 2600)
    return () => clearInterval(t)
  }, [])
  return (
    <span
      key={i}
      className="animate-palabra inline-block bg-gradient-to-r from-white via-indigo-100 to-fuchsia-200 bg-clip-text text-transparent motion-reduce:animate-none"
    >
      {PALABRAS[i]}
    </span>
  )
}

const vidrio = 'rounded-2xl border border-white/15 bg-white/10 shadow-2xl shadow-indigo-950/40 backdrop-blur-xl'

/** Ilustración del producto: un comprobante, un gráfico y un aviso. Es decorativa, no muestra datos de nadie. */
function Ilustracion() {
  const barras = [38, 55, 46, 70, 62, 84, 96]
  return (
    <div aria-hidden className="relative mx-auto h-72 w-full max-w-lg select-none">
      {/* Comprobante */}
      <div className={cn(vidrio, 'animate-flotar absolute top-2 left-0 w-64 p-4 motion-reduce:animate-none')}>
        <div className="flex items-center justify-between text-xs text-white/70">
          <span>Factura electrónica</span>
          <span className="flex items-center gap-1 rounded-full bg-emerald-400/20 px-2 py-0.5 font-medium text-emerald-200">
            <svg viewBox="0 0 16 16" className="size-3">
              <path d="M3 8.5l3 3 7-7" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeDasharray="24" className="animate-trazo" />
            </svg>
            Aceptada
          </span>
        </div>
        <div className="mt-3 font-mono text-sm font-semibold tracking-wide">F001-00000001</div>
        <div className="mt-3 grid gap-1.5">
          <div className="h-1.5 w-full rounded-full bg-white/20" />
          <div className="h-1.5 w-4/5 rounded-full bg-white/15" />
          <div className="h-1.5 w-3/5 rounded-full bg-white/10" />
        </div>
        <div className="mt-4 flex items-end justify-between">
          <span className="text-xs text-white/60">Total</span>
          <span className="text-lg font-semibold">S/ 1,180.00</span>
        </div>
      </div>

      {/* Gráfico de ventas */}
      <div className={cn(vidrio, 'animate-flotar absolute top-20 right-0 w-56 p-4 [animation-delay:-2s] motion-reduce:animate-none')}>
        <div className="flex items-center gap-2 text-xs text-white/70">
          <TrendingUpIcon className="size-3.5 text-emerald-300" />
          Ventas de la semana
        </div>
        <div className="mt-3 flex h-20 items-end gap-1.5">
          {barras.map((h, i) => (
            <div
              key={i}
              className="animate-crecer flex-1 origin-bottom rounded-t-[4px] bg-gradient-to-t from-indigo-300/60 to-fuchsia-200/90 motion-reduce:animate-none"
              style={{ height: `${h}%`, animationDelay: `${0.25 + i * 0.08}s` } as CSSProperties}
            />
          ))}
        </div>
      </div>

      {/* Aviso de stock */}
      <div
        className={cn(vidrio, 'animate-flotar absolute bottom-0 left-10 flex items-center gap-3 px-4 py-3 [animation-delay:-4s] motion-reduce:animate-none')}
      >
        <div className="flex size-9 items-center justify-center rounded-xl bg-amber-300/20 text-amber-200">
          <BoxesIcon className="size-5" />
        </div>
        <div className="grid text-sm leading-tight">
          <span className="font-medium">Stock actualizado</span>
          <span className="text-xs text-white/60">Kardex al día en cada venta</span>
        </div>
      </div>
    </div>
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

/** Pestañas Ingresar / Crear cuenta con un indicador que se desliza. */
function Pestanas({ activa }: { activa: 'login' | 'registro' }) {
  return (
    <nav className="bg-muted relative grid grid-cols-2 rounded-full p-1 text-sm font-medium">
      <span
        aria-hidden
        className={cn(
          'bg-background absolute inset-y-1 left-1 w-[calc(50%-0.25rem)] rounded-full shadow-sm transition-transform duration-300 ease-out',
          activa === 'registro' && 'translate-x-full',
        )}
      />
      {(
        [
          ['login', '/login', 'Ingresar'],
          ['registro', '/registro', 'Crear cuenta'],
        ] as const
      ).map(([clave, ruta, texto]) => (
        <Link
          key={clave}
          to={ruta}
          aria-current={activa === clave ? 'page' : undefined}
          className={cn(
            'relative z-10 rounded-full py-2 text-center transition-colors',
            activa === clave ? 'text-foreground' : 'text-muted-foreground hover:text-foreground',
          )}
        >
          {texto}
        </Link>
      ))}
    </nav>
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
 * Marco de las páginas sin sesión (login, registro, contraseña): a la izquierda un panel de marca animado,
 * a la derecha el formulario. En pantallas chicas solo se ve el formulario.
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
    <div className="bg-background grid min-h-svh lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
      <aside className="relative hidden overflow-hidden lg:sticky lg:top-0 lg:h-svh bg-[#140f3d] p-10 text-white lg:flex lg:flex-col lg:justify-between lg:gap-10 xl:p-14">
        {/* Aurora: tres brillos que se desplazan lentamente, una retícula y un velo. */}
        <div aria-hidden className="pointer-events-none absolute inset-0">
          <div className="animate-aurora absolute -top-1/4 -left-1/4 size-[70%] rounded-full bg-indigo-500/50 blur-[110px] motion-reduce:animate-none" />
          <div className="animate-aurora absolute top-1/3 -right-1/4 size-[65%] rounded-full bg-fuchsia-500/35 blur-[120px] [animation-delay:-6s] motion-reduce:animate-none" />
          <div className="animate-aurora absolute -bottom-1/3 left-1/4 size-[60%] rounded-full bg-sky-400/30 blur-[120px] [animation-delay:-12s] motion-reduce:animate-none" />
          <div className="absolute inset-0 bg-[linear-gradient(to_right,rgb(255_255_255/0.06)_1px,transparent_1px),linear-gradient(to_bottom,rgb(255_255_255/0.06)_1px,transparent_1px)] [mask-image:radial-gradient(ellipse_at_center,black_20%,transparent_75%)] bg-[size:48px_48px]" />
        </div>

        <div className="relative">
          <Marca claro />
        </div>

        <div className="relative grid gap-10">
          <div className="grid max-w-lg gap-4">
            <h2 className="text-5xl leading-[1.05] font-semibold tracking-tight">
              <PalabraRotativa />
              <br />
              nunca fue tan fácil.
            </h2>
            <p className="text-lg text-white/70">Ventas, compras, inventario y facturación electrónica con SUNAT, en un solo lugar.</p>
          </div>
          <Ilustracion />
        </div>

        <ul className="relative flex flex-wrap gap-2 text-sm text-white/80">
          {[
            [BadgeCheckIcon, 'Conectado con SUNAT'],
            [Building2Icon, 'Varias empresas y sucursales'],
            [ShieldCheckIcon, 'Verificación en dos pasos'],
          ].map(([Icono, texto]) => {
            const I = Icono as typeof BadgeCheckIcon
            return (
              <li key={texto as string} className="flex items-center gap-1.5 rounded-full border border-white/15 bg-white/5 px-3 py-1.5 backdrop-blur">
                <I className="size-4 text-indigo-200" />
                {texto as string}
              </li>
            )
          })}
        </ul>
      </aside>

      <main className="relative flex min-h-svh flex-col overflow-hidden px-6 py-6 sm:px-10">
        {/* Fondo suave del lado del formulario */}
        <div aria-hidden className="pointer-events-none absolute inset-0">
          <div className="absolute -top-40 -right-40 size-96 rounded-full bg-indigo-500/10 blur-3xl" />
          <div className="absolute -bottom-40 -left-40 size-96 rounded-full bg-fuchsia-500/10 blur-3xl" />
          <div className="absolute inset-0 [background-image:radial-gradient(var(--border)_1px,transparent_1px)] [mask-image:radial-gradient(ellipse_at_center,transparent_45%,black_95%)] [background-size:22px_22px] opacity-50" />
        </div>

        <div className="relative flex items-center justify-between">
          <div className="lg:invisible">
            <Marca />
          </div>
          <CambiarTema />
        </div>

        <div className="relative flex flex-1 items-center justify-center py-10">
          <div className={cn('grid w-full gap-7', ancho)}>
            {pestana && (
              <Aparecer>
                <Pestanas activa={pestana} />
              </Aparecer>
            )}
            <Aparecer orden={1} className="grid gap-2">
              <h1 className="text-3xl font-semibold tracking-tight sm:text-4xl">{titulo}</h1>
              {descripcion && <p className="text-muted-foreground">{descripcion}</p>}
            </Aparecer>
            <Aparecer orden={2}>{children}</Aparecer>
            {pie && (
              <Aparecer orden={4}>
                <p className="text-muted-foreground text-center text-sm">{pie}</p>
              </Aparecer>
            )}
          </div>
        </div>
        <p className="text-muted-foreground relative text-center text-xs">© {ANIO} Sistema de Ventas</p>
      </main>
    </div>
  )
}

/** Botón principal con degradado, un brillo que lo recorre y la flecha que avanza al pasar el puntero. */
export function BotonEnviar({ cargando, children, className }: { cargando: boolean; children: ReactNode; className?: string }) {
  return (
    <Button
      type="submit"
      size="lg"
      disabled={cargando}
      className={cn(
        'group relative h-11 w-full overflow-hidden bg-gradient-to-r from-indigo-600 via-violet-600 to-indigo-600 bg-[length:200%_100%] text-base text-white shadow-lg shadow-indigo-600/25 transition-all duration-500 hover:-translate-y-px hover:bg-right hover:shadow-xl hover:shadow-indigo-600/35 active:translate-y-0',
        className,
      )}
    >
      {!cargando && (
        <span
          aria-hidden
          className="animate-brillo pointer-events-none absolute inset-y-0 left-0 w-1/3 bg-gradient-to-r from-transparent via-white/30 to-transparent motion-reduce:hidden"
        />
      )}
      {cargando && <Loader2Icon className="animate-spin" />}
      {children}
      {!cargando && <ArrowRightIcon className="transition-transform group-hover:translate-x-1" />}
    </Button>
  )
}
