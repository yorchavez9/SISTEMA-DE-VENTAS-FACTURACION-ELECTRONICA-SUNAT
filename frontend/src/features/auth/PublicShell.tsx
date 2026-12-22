import type { ReactNode } from 'react'
import { BoxesIcon, Building2Icon, ReceiptTextIcon, WalletIcon } from 'lucide-react'

const BENEFICIOS = [
  { icono: ReceiptTextIcon, titulo: 'Comprobantes electrónicos', texto: 'Facturas, boletas, notas y guías enviadas a SUNAT.' },
  { icono: BoxesIcon, titulo: 'Inventario al día', texto: 'Stock por almacén y kardex valorizado.' },
  { icono: WalletIcon, titulo: 'Caja y cuentas', texto: 'Turnos de caja, cobros y pagos en un solo lugar.' },
  { icono: Building2Icon, titulo: 'Varias empresas', texto: 'Sucursales, usuarios y permisos para cada una.' },
]

function Marca({ claro = false }: { claro?: boolean }) {
  return (
    <div className="flex items-center gap-2.5 font-semibold tracking-tight">
      <div
        className={`flex size-9 items-center justify-center rounded-xl shadow-sm ${claro ? 'bg-white/15 ring-1 ring-white/25 backdrop-blur' : 'bg-primary-solid text-primary-foreground'}`}
      >
        <ReceiptTextIcon className="size-5" />
      </div>
      <span className="text-lg">Sistema de Ventas</span>
    </div>
  )
}

/** Marco de las páginas sin sesión (login, registro, contraseña): panel de marca a la izquierda en pantallas grandes y el formulario a la derecha. */
export function PublicShell({
  titulo,
  descripcion,
  ancho = 'max-w-sm',
  children,
  pie,
}: {
  titulo: string
  descripcion: string
  ancho?: string
  children: ReactNode
  pie?: ReactNode
}) {
  return (
    <div className="bg-background grid min-h-svh lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)]">
      <aside className="bg-primary-solid relative hidden overflow-hidden p-10 text-white lg:flex lg:flex-col lg:justify-between lg:gap-12 xl:p-14">
        {/* Fondo: brillos suaves y una retícula que se desvanece. */}
        <div aria-hidden className="pointer-events-none absolute inset-0">
          <div className="absolute -top-32 -left-24 size-[28rem] rounded-full bg-white/15 blur-3xl" />
          <div className="absolute -right-24 -bottom-40 size-[32rem] rounded-full bg-indigo-300/25 blur-3xl" />
          <div className="absolute inset-0 bg-[linear-gradient(to_right,rgb(255_255_255/0.07)_1px,transparent_1px),linear-gradient(to_bottom,rgb(255_255_255/0.07)_1px,transparent_1px)] [mask-image:radial-gradient(ellipse_at_center,black_30%,transparent_75%)] bg-[size:44px_44px]" />
        </div>

        <div className="relative">
          <Marca claro />
        </div>

        <div className="relative grid max-w-md gap-10">
          <div className="grid gap-4">
            <h2 className="text-4xl leading-tight font-semibold tracking-tight text-balance">Vende, factura y controla su negocio en un solo lugar.</h2>
            <p className="text-base text-white/75">Ventas, compras, inventario y facturación electrónica, pensados para empresas peruanas.</p>
          </div>
          <ul className="grid gap-5">
            {BENEFICIOS.map(({ icono: Icono, titulo, texto }) => (
              <li key={titulo} className="flex gap-4">
                <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-white/10 ring-1 ring-white/20">
                  <Icono className="size-5" />
                </div>
                <div className="grid gap-0.5">
                  <span className="font-medium">{titulo}</span>
                  <span className="text-sm text-white/70">{texto}</span>
                </div>
              </li>
            ))}
          </ul>
        </div>

        <p className="relative text-sm text-white/60">Facturación electrónica conectada con SUNAT.</p>
      </aside>

      <main className="flex min-h-svh flex-col px-6 py-8 sm:px-10">
        <div className="lg:hidden">
          <Marca />
        </div>
        <div className="flex flex-1 items-center justify-center py-10">
          <div className={`grid w-full gap-8 ${ancho}`}>
            <header className="grid gap-2">
              <h1 className="text-3xl font-semibold tracking-tight">{titulo}</h1>
              {descripcion && <p className="text-muted-foreground">{descripcion}</p>}
            </header>
            {children}
            {pie && <p className="text-muted-foreground text-sm">{pie}</p>}
          </div>
        </div>
        <p className="text-muted-foreground text-center text-xs">© {new Date().getFullYear()} Sistema de Ventas</p>
      </main>
    </div>
  )
}
