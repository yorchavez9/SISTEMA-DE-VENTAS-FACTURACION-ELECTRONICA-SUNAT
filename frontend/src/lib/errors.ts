import { isAxiosError } from 'axios'
import type { FieldValues, Path, UseFormSetError } from 'react-hook-form'

interface ApiErrorBody {
  message?: string
  code?: string
  errors?: Record<string, string[]>
}

export function mensajeError(error: unknown, porDefecto = 'Ocurrió un error inesperado.'): string {
  if (isAxiosError<ApiErrorBody>(error)) {
    if (!error.response) return 'No hay conexión con el servidor.'
    return error.response.data?.message ?? porDefecto
  }
  return error instanceof Error ? error.message : porDefecto
}

export function codigoError(error: unknown): string | undefined {
  return isAxiosError<ApiErrorBody>(error) ? error.response?.data?.code : undefined
}

/**
 * Lleva los errores 422 de Laravel al formulario. Devuelve true si hubo errores de campo.
 */
export function aplicarErroresValidacion<T extends FieldValues>(error: unknown, setError: UseFormSetError<T>): boolean {
  if (!isAxiosError<ApiErrorBody>(error) || error.response?.status !== 422) return false
  const errores = error.response.data?.errors
  if (!errores) return false
  for (const [campo, mensajes] of Object.entries(errores)) {
    setError(campo as Path<T>, { type: 'server', message: mensajes[0] })
  }
  return true
}
