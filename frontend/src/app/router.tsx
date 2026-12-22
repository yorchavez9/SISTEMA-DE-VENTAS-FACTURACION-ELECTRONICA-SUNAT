import { createBrowserRouter } from 'react-router'
import { AppLayout } from './layout/AppLayout'
import { RequireAuth, RequirePermiso } from '@/features/auth/guards'
import { LoginPage } from '@/features/auth/LoginPage'
import { OlvidePage, RestablecerPage } from '@/features/auth/PasswordPages'
import { RegistroPage } from '@/features/auth/RegistroPage'
import { MiCuentaPage } from '@/features/saas/MiCuentaPage'
import { PlataformaPage } from '@/features/saas/PlataformaPage'
import { ProductosPage } from '@/features/catalogo/ProductosPage'
import { MovimientosPage } from '@/features/inventario/MovimientosPage'
import { StockPage } from '@/features/inventario/StockPage'
import { CajaPage } from '@/features/caja/CajaPage'
import { PosPage } from '@/features/pos/PosPage'
import { BajasPage } from '@/features/ventas/BajasPage'
import { ConsultaCpePage } from '@/features/ventas/ConsultaCpePage'
import { RetencionesPage } from '@/features/compras/RetencionesPage'
import { PercepcionesPage } from '@/features/cuentas/PercepcionesPage'
import { NotasPage } from '@/features/ventas/NotasPage'
import { ComprasPage } from '@/features/compras/ComprasPage'
import { NuevaCompraPage } from '@/features/compras/NuevaCompraPage'
import { OrdenesCompraPage } from '@/features/compras/OrdenesCompraPage'
import { OrdenImprimirPage } from '@/features/compras/OrdenImprimirPage'
import { PorPagarPage } from '@/features/compras/PorPagarPage'
import { PorCobrarPage } from '@/features/cuentas/PorCobrarPage'
import { CotizacionesPage } from '@/features/ventas/CotizacionesPage'
import { CotizacionFormPage } from '@/features/ventas/CotizacionFormPage'
import { CotizacionImprimirPage } from '@/features/ventas/CotizacionImprimirPage'
import { NotasVentaPage } from '@/features/ventas/NotasVentaPage'
import { NotaVentaImprimirPage } from '@/features/ventas/NotaVentaImprimirPage'
import { ComprobantesPage } from '@/features/ventas/ComprobantesPage'
import { MonitorPage } from '@/features/ventas/MonitorPage'
import { CorregirVentaPage, NuevaVentaPage } from '@/features/ventas/NuevaVentaPage'
import { ResumenesPage } from '@/features/ventas/ResumenesPage'
import { TercerosPage } from '@/features/terceros/TercerosPage'
import { DashboardPage } from '@/features/dashboard/DashboardPage'
import { EstadoCuentaPage } from '@/features/cuentas/EstadoCuentaPage'
import { ReportesComercialesPage } from '@/features/reportes/ReportesComercialesPage'
import { ReportesTributariosPage } from '@/features/reportes/ReportesTributariosPage'
import { UsuariosPage } from '@/features/seguridad/usuarios/UsuariosPage'
import { RolesPage } from '@/features/seguridad/roles/RolesPage'
import { RolFormPage } from '@/features/seguridad/roles/RolFormPage'
import { AuditoriaPage } from '@/features/auditoria/AuditoriaPage'
import { ComprobantesAjustesPage, EmpresaPage, TributosPage } from '@/features/empresa/EmpresaPage'
import { FacturacionPage, PlanApiPage, RegimenPage, SunatPage } from '@/features/empresa/FacturacionPage'
import { TipoCambioPage } from '@/features/empresa/TipoCambioPage'
import { ConsultaDniRucPage } from '@/features/empresa/ConsultaDniRucPage'
import { ConfiguracionInicio, ConfiguracionLayout } from '@/features/configuracion/ConfiguracionLayout'
import { OrganizacionPage } from '@/features/organizacion/OrganizacionPage'
import { NotFoundPage } from '@/components/shared/NotFoundPage'

export const router = createBrowserRouter([
  { path: '/login', element: <LoginPage /> },
  { path: '/registro', element: <RegistroPage /> },
  { path: '/olvide', element: <OlvidePage /> },
  { path: '/restablecer', element: <RestablecerPage /> },
  {
    element: <RequireAuth />,
    children: [
      // Sin menú, para imprimir
      {
        path: 'cuentas/cobrar/estado/:id',
        element: (
          <RequirePermiso permiso="cuentas.ver">
            <EstadoCuentaPage />
          </RequirePermiso>
        ),
      },
      {
        path: 'ventas/notas-venta/:id/imprimir',
        element: (
          <RequirePermiso permiso="ventas.ver">
            <NotaVentaImprimirPage />
          </RequirePermiso>
        ),
      },
      {
        path: 'compras/ordenes/:id/imprimir',
        element: (
          <RequirePermiso permiso="compras.ordenes">
            <OrdenImprimirPage />
          </RequirePermiso>
        ),
      },
      {
        path: 'ventas/cotizaciones/:id/imprimir',
        element: (
          <RequirePermiso permiso="cotizaciones.ver">
            <CotizacionImprimirPage />
          </RequirePermiso>
        ),
      },
      {
        element: <AppLayout />,
        children: [
          { index: true, element: <DashboardPage /> },
          { path: 'cuenta', element: <MiCuentaPage /> },
          { path: 'plataforma', element: <PlataformaPage /> },
          {
            path: 'inventario/productos',
            element: (
              <RequirePermiso permiso="productos.ver">
                <ProductosPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'inventario/stock',
            element: (
              <RequirePermiso permiso="inventario.ver">
                <StockPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'inventario/movimientos',
            element: (
              <RequirePermiso permiso="inventario.ver">
                <MovimientosPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'ventas/comprobantes',
            element: (
              <RequirePermiso permiso="ventas.ver">
                <ComprobantesPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'ventas/comprobantes/:id/corregir',
            element: (
              <RequirePermiso permiso="ventas.corregir">
                <CorregirVentaPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'ventas/nueva',
            element: (
              <RequirePermiso permiso="ventas.crear">
                <NuevaVentaPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'pos',
            element: (
              <RequirePermiso permiso="pos.usar">
                <RequirePermiso permiso="ventas.crear">
                  <PosPage />
                </RequirePermiso>
              </RequirePermiso>
            ),
          },
          {
            path: 'caja',
            element: (
              <RequirePermiso permiso="caja.ver">
                <CajaPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'compras',
            element: (
              <RequirePermiso permiso="compras.ver">
                <ComprasPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'compras/ordenes',
            element: (
              <RequirePermiso permiso="compras.ordenes">
                <OrdenesCompraPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'compras/nueva',
            element: (
              <RequirePermiso permiso="compras.crear">
                <NuevaCompraPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'cuentas/pagar',
            element: (
              <RequirePermiso permiso="cuentas.ver">
                <PorPagarPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'reportes/tributarios',
            element: (
              <RequirePermiso permiso="reportes.tributarios">
                <ReportesTributariosPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'reportes/comerciales',
            element: (
              <RequirePermiso permiso="reportes.comerciales">
                <ReportesComercialesPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'cuentas/cobrar',
            element: (
              <RequirePermiso permiso="cuentas.ver">
                <PorCobrarPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'ventas/cotizaciones',
            element: (
              <RequirePermiso permiso="cotizaciones.ver">
                <CotizacionesPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'ventas/cotizaciones/nueva',
            element: (
              <RequirePermiso permiso="cotizaciones.crear">
                <CotizacionFormPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'ventas/cotizaciones/:id/editar',
            element: (
              <RequirePermiso permiso="cotizaciones.editar">
                <CotizacionFormPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'ventas/notas-venta',
            element: (
              <RequirePermiso permiso="ventas.ver">
                <NotasVentaPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'ventas/notas',
            element: (
              <RequirePermiso permiso="ventas.ver">
                <NotasPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'facturacion/percepciones',
            element: (
              <RequirePermiso permiso="facturacion.percepciones">
                <PercepcionesPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'facturacion/retenciones',
            element: (
              <RequirePermiso permiso="facturacion.retenciones">
                <RetencionesPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'facturacion/consultas',
            element: (
              <RequirePermiso permiso="facturacion.consultas">
                <ConsultaCpePage />
              </RequirePermiso>
            ),
          },
          {
            path: 'facturacion/bajas',
            element: (
              <RequirePermiso permiso="facturacion.bajas">
                <BajasPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'facturacion/monitor',
            element: (
              <RequirePermiso permiso="facturacion.ver">
                <MonitorPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'facturacion/resumenes',
            element: (
              <RequirePermiso permiso="facturacion.resumenes">
                <ResumenesPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'terceros',
            element: (
              <RequirePermiso permiso="terceros.ver">
                <TercerosPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'configuracion',
            element: <ConfiguracionLayout />,
            children: [
              { index: true, element: <ConfiguracionInicio /> },
              {
                path: 'empresa',
                element: (
                  <RequirePermiso permiso={'empresa.ver'}>
                    <EmpresaPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'comprobantes',
                element: (
                  <RequirePermiso permiso={'empresa.ver'}>
                    <ComprobantesAjustesPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'tributos',
                element: (
                  <RequirePermiso permiso={'empresa.ver'}>
                    <TributosPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'tipo-cambio',
                element: (
                  <RequirePermiso permiso={'empresa.ver'}>
                    <TipoCambioPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'facturacion',
                element: (
                  <RequirePermiso permiso={'empresa.integracion'}>
                    <FacturacionPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'facturacion/sunat',
                element: (
                  <RequirePermiso permiso={'empresa.integracion'}>
                    <SunatPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'facturacion/regimen',
                element: (
                  <RequirePermiso permiso={'empresa.integracion'}>
                    <RegimenPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'facturacion/plan',
                element: (
                  <RequirePermiso permiso={'empresa.integracion'}>
                    <PlanApiPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'consulta-dni-ruc',
                element: (
                  <RequirePermiso permiso={'empresa.integracion'}>
                    <ConsultaDniRucPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'sucursales',
                element: (
                  <RequirePermiso permiso={['sucursales.ver','series.ver']}>
                    <OrganizacionPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'usuarios',
                element: (
                  <RequirePermiso permiso={'usuarios.ver'}>
                    <UsuariosPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'roles',
                element: (
                  <RequirePermiso permiso={'roles.ver'}>
                    <RolesPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'roles/nuevo',
                element: (
                  <RequirePermiso permiso={'roles.crear'}>
                    <RolFormPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'roles/:id',
                element: (
                  <RequirePermiso permiso={'roles.editar'}>
                    <RolFormPage />
                  </RequirePermiso>
                ),
              },
              {
                path: 'auditoria',
                element: (
                  <RequirePermiso permiso={'auditoria.ver'}>
                    <AuditoriaPage />
                  </RequirePermiso>
                ),
              },
            ],
          },
          { path: '*', element: <NotFoundPage /> },
        ],
      },
    ],
  },
])
