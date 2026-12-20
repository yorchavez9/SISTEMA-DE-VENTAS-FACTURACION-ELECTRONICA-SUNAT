import { createBrowserRouter } from 'react-router'
import { AppLayout } from './layout/AppLayout'
import { RequireAuth, RequirePermiso } from '@/features/auth/guards'
import { LoginPage } from '@/features/auth/LoginPage'
import { DashboardPage } from '@/features/dashboard/DashboardPage'
import { UsuariosPage } from '@/features/seguridad/usuarios/UsuariosPage'
import { RolesPage } from '@/features/seguridad/roles/RolesPage'
import { RolFormPage } from '@/features/seguridad/roles/RolFormPage'
import { AuditoriaPage } from '@/features/auditoria/AuditoriaPage'
import { NotFoundPage } from '@/components/shared/NotFoundPage'

export const router = createBrowserRouter([
  { path: '/login', element: <LoginPage /> },
  {
    element: <RequireAuth />,
    children: [
      {
        element: <AppLayout />,
        children: [
          { index: true, element: <DashboardPage /> },
          {
            path: 'configuracion/usuarios',
            element: (
              <RequirePermiso permiso="usuarios.ver">
                <UsuariosPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'configuracion/roles',
            element: (
              <RequirePermiso permiso="roles.ver">
                <RolesPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'configuracion/roles/nuevo',
            element: (
              <RequirePermiso permiso="roles.crear">
                <RolFormPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'configuracion/roles/:id',
            element: (
              <RequirePermiso permiso="roles.editar">
                <RolFormPage />
              </RequirePermiso>
            ),
          },
          {
            path: 'configuracion/auditoria',
            element: (
              <RequirePermiso permiso="auditoria.ver">
                <AuditoriaPage />
              </RequirePermiso>
            ),
          },
          { path: '*', element: <NotFoundPage /> },
        ],
      },
    ],
  },
])
