import { z } from 'zod'

/** Misma regla que el backend. */
export const passwordSchema = z
  .string()
  .min(8, 'Mínimo 8 caracteres.')
  .regex(/[A-Za-z]/, 'Debe incluir letras.')
  .regex(/\d/, 'Debe incluir números.')
