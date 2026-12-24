import { lazy, Suspense, type ReactNode } from 'react'
import { createBrowserRouter } from 'react-router'
import { AppLayout } from './layout/AppLayout'
import { RequireAuth, RequirePermiso } from '@/features/auth/guards'
import { ConfiguracionInicio, ConfiguracionLayout } from '@/features/configuracion/ConfiguracionLayout'
import { NotFoundPage } from '@/components/shared/NotFoundPage'
import { PantallaCarga } from '@/components/shared/PantallaCarga'

// Las páginas de acceso también se descargan aparte: con ellas salen zod y react-hook-form del paquete inicial,
// que quien ya tiene sesión no necesita para ver el panel.
const LoginPage = lazy(() => import('@/features/auth/LoginPage').then((m) => ({ default: m.LoginPage })))
const OlvidePage = lazy(() => import('@/features/auth/PasswordPages').then((m) => ({ default: m.OlvidePage })))
const RestablecerPage = lazy(() => import('@/features/auth/PasswordPages').then((m) => ({ default: m.RestablecerPage })))
const RegistroPage = lazy(() => import('@/features/auth/RegistroPage').then((m) => ({ default: m.RegistroPage })))
const InstalacionPage = lazy(() => import('@/features/auth/InstalacionPage').then((m) => ({ default: m.InstalacionPage })))
const acceso = (pagina: ReactNode) => <Suspense fallback={<PantallaCarga />}>{pagina}</Suspense>

// Cada página se descarga al abrirla: la primera carga es más liviana.
const SeguridadPage = lazy(() => import('@/features/auth/SeguridadPage').then((m) => ({ default: m.SeguridadPage })))
const MiCuentaPage = lazy(() => import('@/features/saas/MiCuentaPage').then((m) => ({ default: m.MiCuentaPage })))
const PlataformaPage = lazy(() => import('@/features/saas/PlataformaPage').then((m) => ({ default: m.PlataformaPage })))
const ProductosPage = lazy(() => import('@/features/catalogo/ProductosPage').then((m) => ({ default: m.ProductosPage })))
const MovimientosPage = lazy(() => import('@/features/inventario/MovimientosPage').then((m) => ({ default: m.MovimientosPage })))
const StockPage = lazy(() => import('@/features/inventario/StockPage').then((m) => ({ default: m.StockPage })))
const CuentasBancariasPage = lazy(() => import('@/features/caja/CuentasBancariasPage').then((m) => ({ default: m.CuentasBancariasPage })))
const CajaPage = lazy(() => import('@/features/caja/CajaPage').then((m) => ({ default: m.CajaPage })))
const PosPage = lazy(() => import('@/features/pos/PosPage').then((m) => ({ default: m.PosPage })))
const BajasPage = lazy(() => import('@/features/ventas/BajasPage').then((m) => ({ default: m.BajasPage })))
const ConsultaCpePage = lazy(() => import('@/features/ventas/ConsultaCpePage').then((m) => ({ default: m.ConsultaCpePage })))
const RetencionesPage = lazy(() => import('@/features/compras/RetencionesPage').then((m) => ({ default: m.RetencionesPage })))
const PercepcionesPage = lazy(() => import('@/features/cuentas/PercepcionesPage').then((m) => ({ default: m.PercepcionesPage })))
const NotasPage = lazy(() => import('@/features/ventas/NotasPage').then((m) => ({ default: m.NotasPage })))
const LiquidacionesPage = lazy(() => import('@/features/compras/LiquidacionesPage').then((m) => ({ default: m.LiquidacionesPage })))
const NuevaLiquidacionPage = lazy(() => import('@/features/compras/NuevaLiquidacionPage').then((m) => ({ default: m.NuevaLiquidacionPage })))
const SirePage = lazy(() => import('@/features/sire/SirePage').then((m) => ({ default: m.SirePage })))
const ComprasPage = lazy(() => import('@/features/compras/ComprasPage').then((m) => ({ default: m.ComprasPage })))
const NuevaCompraPage = lazy(() => import('@/features/compras/NuevaCompraPage').then((m) => ({ default: m.NuevaCompraPage })))
const OrdenesCompraPage = lazy(() => import('@/features/compras/OrdenesCompraPage').then((m) => ({ default: m.OrdenesCompraPage })))
const OrdenImprimirPage = lazy(() => import('@/features/compras/OrdenImprimirPage').then((m) => ({ default: m.OrdenImprimirPage })))
const PorPagarPage = lazy(() => import('@/features/compras/PorPagarPage').then((m) => ({ default: m.PorPagarPage })))
const PorCobrarPage = lazy(() => import('@/features/cuentas/PorCobrarPage').then((m) => ({ default: m.PorCobrarPage })))
const CotizacionesPage = lazy(() => import('@/features/ventas/CotizacionesPage').then((m) => ({ default: m.CotizacionesPage })))
const CotizacionFormPage = lazy(() => import('@/features/ventas/CotizacionFormPage').then((m) => ({ default: m.CotizacionFormPage })))
const CotizacionImprimirPage = lazy(() => import('@/features/ventas/CotizacionImprimirPage').then((m) => ({ default: m.CotizacionImprimirPage })))
const NotasVentaPage = lazy(() => import('@/features/ventas/NotasVentaPage').then((m) => ({ default: m.NotasVentaPage })))
const NotaVentaImprimirPage = lazy(() => import('@/features/ventas/NotaVentaImprimirPage').then((m) => ({ default: m.NotaVentaImprimirPage })))
const ComprobantesPage = lazy(() => import('@/features/ventas/ComprobantesPage').then((m) => ({ default: m.ComprobantesPage })))
const MonitorPage = lazy(() => import('@/features/ventas/MonitorPage').then((m) => ({ default: m.MonitorPage })))
const CorregirVentaPage = lazy(() => import('@/features/ventas/NuevaVentaPage').then((m) => ({ default: m.CorregirVentaPage })))
const NuevaVentaPage = lazy(() => import('@/features/ventas/NuevaVentaPage').then((m) => ({ default: m.NuevaVentaPage })))
const ResumenesPage = lazy(() => import('@/features/ventas/ResumenesPage').then((m) => ({ default: m.ResumenesPage })))
const TercerosPage = lazy(() => import('@/features/terceros/TercerosPage').then((m) => ({ default: m.TercerosPage })))
const DashboardPage = lazy(() => import('@/features/dashboard/DashboardPage').then((m) => ({ default: m.DashboardPage })))
const EstadoCuentaPage = lazy(() => import('@/features/cuentas/EstadoCuentaPage').then((m) => ({ default: m.EstadoCuentaPage })))
const ReportesComercialesPage = lazy(() => import('@/features/reportes/ReportesComercialesPage').then((m) => ({ default: m.ReportesComercialesPage })))
const ReportesTributariosPage = lazy(() => import('@/features/reportes/ReportesTributariosPage').then((m) => ({ default: m.ReportesTributariosPage })))
const UsuariosPage = lazy(() => import('@/features/seguridad/usuarios/UsuariosPage').then((m) => ({ default: m.UsuariosPage })))
const RolesPage = lazy(() => import('@/features/seguridad/roles/RolesPage').then((m) => ({ default: m.RolesPage })))
const RolFormPage = lazy(() => import('@/features/seguridad/roles/RolFormPage').then((m) => ({ default: m.RolFormPage })))
const AuditoriaPage = lazy(() => import('@/features/auditoria/AuditoriaPage').then((m) => ({ default: m.AuditoriaPage })))
const ComprobantesAjustesPage = lazy(() => import('@/features/empresa/EmpresaPage').then((m) => ({ default: m.ComprobantesAjustesPage })))
const EmpresaPage = lazy(() => import('@/features/empresa/EmpresaPage').then((m) => ({ default: m.EmpresaPage })))
const TributosPage = lazy(() => import('@/features/empresa/EmpresaPage').then((m) => ({ default: m.TributosPage })))
const FacturacionPage = lazy(() => import('@/features/empresa/FacturacionPage').then((m) => ({ default: m.FacturacionPage })))
const PlanApiPage = lazy(() => import('@/features/empresa/FacturacionPage').then((m) => ({ default: m.PlanApiPage })))
const RegimenPage = lazy(() => import('@/features/empresa/FacturacionPage').then((m) => ({ default: m.RegimenPage })))
const SunatPage = lazy(() => import('@/features/empresa/FacturacionPage').then((m) => ({ default: m.SunatPage })))
const TipoCambioPage = lazy(() => import('@/features/empresa/TipoCambioPage').then((m) => ({ default: m.TipoCambioPage })))
const ConsultaDniRucPage = lazy(() => import('@/features/empresa/ConsultaDniRucPage').then((m) => ({ default: m.ConsultaDniRucPage })))
const OrganizacionPage = lazy(() => import('@/features/organizacion/OrganizacionPage').then((m) => ({ default: m.OrganizacionPage })))
const GuiasPage = lazy(() => import('@/features/guias/GuiasPage').then((m) => ({ default: m.GuiasPage })))
const NuevaGuiaPage = lazy(() => import('@/features/guias/NuevaGuiaPage').then((m) => ({ default: m.NuevaGuiaPage })))

export const router = createBrowserRouter([
  { path: '/login', element: acceso(<LoginPage />) },
  { path: '/registro', element: acceso(<RegistroPage />) },
  { path: '/instalacion', element: acceso(<InstalacionPage />) },
  { path: '/olvide', element: acceso(<OlvidePage />) },
  { path: '/restablecer', element: acceso(<RestablecerPage />) },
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
          { path: 'seguridad', element: <SeguridadPage /> },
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
            path: 'caja/cuentas',
            element: (
              <RequirePermiso permiso="caja.ver">
                <CuentasBancariasPage />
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
            path: 'compras/sire',
            element: (
              <RequirePermiso permiso="sire.ver">
                <SirePage />
              </RequirePermiso>
            ),
          },
          {
            path: 'compras/liquidaciones',
            element: (
              <RequirePermiso permiso="compras.ver">
                <LiquidacionesPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'compras/liquidaciones/nueva',
            element: (
              <RequirePermiso permiso="compras.crear">
                <NuevaLiquidacionPage />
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
            path: 'ventas/guias',
            element: (
              <RequirePermiso permiso="guias.ver">
                <GuiasPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'ventas/guias/nueva',
            element: (
              <RequirePermiso permiso="guias.crear">
                <NuevaGuiaPage />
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
