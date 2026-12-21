import { Link, Navigate, Outlet, useLocation } from 'react-router'
import { TriangleAlertIcon } from 'lucide-react'
import { AppSidebar } from './AppSidebar'
import { AvisosCuenta } from './AvisosCuenta'
import { EmpresaSwitcher } from './EmpresaSwitcher'
import { UserMenu } from './UserMenu'
import { useSesion } from '@/features/auth/sesion-context'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Separator } from '@/components/ui/separator'
import { SidebarInset, SidebarProvider, SidebarTrigger } from '@/components/ui/sidebar'
import { SinAcceso } from '@/components/shared/SinAcceso'

export function AppLayout() {
  const { empresa, sesion, puede } = useSesion()
  const { pathname } = useLocation()

  return (
    <SidebarProvider>
      <AppSidebar />
      <SidebarInset>
        <header className="bg-background sticky top-0 z-10 flex h-14 shrink-0 items-center gap-2 border-b px-4">
          <SidebarTrigger className="-ml-1" />
          <Separator orientation="vertical" className="mr-1 data-[orientation=vertical]:h-4" />
          {!sesion?.user.es_superadmin && <EmpresaSwitcher />}
          {empresa && (
            <Badge variant={empresa.entorno === 'production' ? 'default' : 'secondary'} className="hidden sm:inline-flex">
              {empresa.entorno === 'production' ? 'Producción' : 'Beta SUNAT'}
            </Badge>
          )}
          <div className="ml-auto">
            <UserMenu />
          </div>
        </header>
        <main className="flex flex-1 flex-col gap-4 p-4 md:p-6">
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
          {sesion?.user.es_superadmin && pathname !== '/plataforma' ? (
            <Navigate to="/plataforma" replace />
          ) : empresa || sesion?.user.es_superadmin || pathname === '/cuenta' ? (
            <Outlet />
          ) : (
            <SinAcceso mensaje="Su usuario no tiene acceso a ninguna empresa activa. Contacte al administrador de su cuenta." />
          )}
        </main>
      </SidebarInset>
    </SidebarProvider>
  )
}
