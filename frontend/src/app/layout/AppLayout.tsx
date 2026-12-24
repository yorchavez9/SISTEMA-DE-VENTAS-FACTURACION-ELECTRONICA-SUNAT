import { Suspense } from 'react'
import { VisorGlobal } from '@/features/documentos/VisorGlobal'
import { Link, Navigate, Outlet, useLocation } from 'react-router'
import { TriangleAlertIcon } from 'lucide-react'
import { AppSidebar } from './AppSidebar'
import { CargandoPagina } from '@/components/shared/CargandoPagina'
import { AvisosCuenta } from './AvisosCuenta'
import { BarraSoporte } from './BarraSoporte'
import { EmpresaSwitcher } from './EmpresaSwitcher'
import { UserMenu } from './UserMenu'
import { Alertas, PantallaCompleta, SelectorTema } from './HeaderAcciones'
import { useSesion } from '@/features/auth/sesion-context'
import { FaviconEmpresa } from '@/features/empresa/FaviconEmpresa'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { SidebarInset, SidebarProvider, SidebarTrigger } from '@/components/ui/sidebar'
import { SinAcceso } from '@/components/shared/SinAcceso'

/** El sidebar recuerda si quedó contraído (cookie que escribe SidebarProvider). */
const sidebarAbierto = () => !/(?:^|;\s*)sidebar_state=false/.test(document.cookie)

export function AppLayout() {
  const { empresa, sesion, puede } = useSesion()
  const { pathname } = useLocation()

  return (
    <SidebarProvider defaultOpen={sidebarAbierto()}>
      <FaviconEmpresa />
      <VisorGlobal />
      <AppSidebar />
      {/* min-w-0: una tabla ancha no estira la página; la tabla oculta columnas para entrar. */}
      <SidebarInset className="min-w-0">
        <header className="bg-background/85 supports-backdrop-filter:backdrop-blur-md sticky top-0 z-10 flex h-14 shrink-0 items-center gap-2 px-4 md:px-6">
          <SidebarTrigger className="-ml-1 shrink-0" />
          {!sesion?.user.es_superadmin && <EmpresaSwitcher />}
          {empresa && (
            <Badge variant={empresa.entorno === 'production' ? 'default' : 'secondary'} className="hidden sm:inline-flex">
              {empresa.entorno === 'production' ? 'Producción' : 'Beta SUNAT'}
            </Badge>
          )}
          <div className="ml-auto flex shrink-0 items-center gap-1">
            {empresa && <Alertas />}
            <SelectorTema />
            <PantallaCompleta />
            <UserMenu />
          </div>
        </header>
        <main className="mx-auto flex w-full min-w-0 max-w-[1600px] flex-1 flex-col gap-5 p-4 md:p-6 lg:px-8">
          {sesion?.impersonador && <BarraSoporte nombre={sesion.impersonador} cliente={sesion.user.name} />}
          <AvisosCuenta />
          {empresa && empresa.integracion_estado !== 'verificada' && (
            <Alert>
              <TriangleAlertIcon />
              <AlertTitle>Facturación electrónica sin configurar</AlertTitle>
              <AlertDescription>
                Complete la conexión con la API de facturación y sus datos SUNAT para emitir comprobantes electrónicos.
                {puede('empresa.integracion') && (
                  <Link to="/configuracion/facturacion" className="font-medium underline">
                    Configurar ahora
                  </Link>
                )}
              </AlertDescription>
            </Alert>
          )}
          {sesion?.user.es_superadmin && !sesion.user.dos_pasos && pathname === '/seguridad' && (
            <Alert className="mb-4">
              <AlertDescription>Para usar el panel de plataforma, active primero la verificación en dos pasos.</AlertDescription>
            </Alert>
          )}
          {sesion?.user.es_superadmin && !sesion.user.dos_pasos && pathname !== '/seguridad' ? (
            <Navigate to="/seguridad" replace />
          ) : sesion?.user.es_superadmin && pathname !== '/plataforma' && pathname !== '/seguridad' ? (
            <Navigate to="/plataforma" replace />
          ) : empresa || sesion?.user.es_superadmin || pathname === '/cuenta' || pathname === '/seguridad' ? (
            <Suspense fallback={<CargandoPagina />}>
              <Outlet />
            </Suspense>
          ) : (
            <SinAcceso mensaje="Su usuario no tiene acceso a ninguna empresa activa. Contacte al administrador de su cuenta." />
          )}
        </main>
      </SidebarInset>
    </SidebarProvider>
  )
}
