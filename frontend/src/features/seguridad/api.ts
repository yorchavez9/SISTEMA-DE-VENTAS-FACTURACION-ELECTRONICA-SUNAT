import { http } from '@/lib/http'
import type { ListParams, Paginated } from '@/types/api'

export interface PermisoGrupo {
  modulo: string
  label: string
  permisos: { name: string; label: string }[]
}

export interface Rol {
  id: number
  name: string
  es_administrador: boolean
  permisos: string[]
  usuarios_count: number
  created_at: string | null
}

export interface Usuario {
  id: number
  name: string
  email: string
  estado: 'activo' | 'inactivo'
  rol: { id: number; name: string } | null
  es_propietario: boolean
  /** Tiene activa la verificación en dos pasos. */
  dos_pasos: boolean
  /** Almacenes a los que se limita; vacío = todos. */
  almacenes?: number[]
  ultimo_acceso_at: string | null
  created_at: string | null
}

export interface UsuarioInput {
  name: string
  email: string
  password?: string
  rol_id: number
  estado: 'activo' | 'inactivo'
  almacenes?: number[]
}

export const seguridadKeys = {
  permisos: ['permisos'] as const,
  roles: ['roles'] as const,
  rol: (id: number) => ['roles', id] as const,
  usuarios: ['usuarios'] as const,
}

export const seguridadApi = {
  permisos: async () => (await http.get<{ data: PermisoGrupo[] }>('/permisos')).data.data,
  roles: async (params: ListParams) => (await http.get<Paginated<Rol>>('/roles', { params })).data,
  rol: async (id: number) => (await http.get<{ data: Rol }>(`/roles/${id}`)).data.data,
  crearRol: async (input: { name: string; permisos: string[] }) => (await http.post<{ data: Rol }>('/roles', input)).data.data,
  actualizarRol: async (id: number, input: { name: string; permisos: string[] }) =>
    (await http.put<{ data: Rol }>(`/roles/${id}`, input)).data.data,
  eliminarRol: async (id: number) => http.delete(`/roles/${id}`),

  usuarios: async (params: ListParams) => (await http.get<Paginated<Usuario>>('/usuarios', { params })).data,
  crearUsuario: async (input: UsuarioInput, idempotencyKey: string) =>
    (await http.post<{ data: Usuario }>('/usuarios', input, { headers: { 'Idempotency-Key': idempotencyKey } })).data.data,
  /** Perdió el teléfono y los códigos: se los quita quien manda sobre él, confirmando con su contraseña. */
  quitarDosPasos: async (id: number, password: string) => http.post(`/usuarios/${id}/dos-pasos/quitar`, { password }),
  actualizarUsuario: async (id: number, input: UsuarioInput) => (await http.put<{ data: Usuario }>(`/usuarios/${id}`, input)).data.data,
  usuariosDisponibles: async () => (await http.get<{ data: Pick<Usuario, 'id' | 'name' | 'email'>[] }>('/usuarios/disponibles')).data.data,
  darAcceso: async (usuario_id: number, rol_id: number) =>
    (await http.post<{ data: Usuario }>('/usuarios/acceso', { usuario_id, rol_id })).data.data,
  quitarUsuario: async (id: number) => http.delete(`/usuarios/${id}`),
}
