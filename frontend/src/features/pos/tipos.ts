import { useState } from 'react'
import type { ProductoVenta } from '@/features/ventas/api'

export interface Linea {
  producto: ProductoVenta
  cantidad: string
  /** '' = el del catálogo (o lista) para esa cantidad. */
  precio: string
  /** Sin IGV, como en la venta normal; '' = sin descuento. */
  descuento: string
}

const decimal = (max: number) => new RegExp(`^\\d{1,9}(\\.\\d{1,${max}})?$`)
export const cantidadValida = (c: string) => decimal(6).test(c) && Number(c) > 0
export const precioValido = (p: string) => p === '' || (decimal(6).test(p) && Number(p) > 0)
export const descuentoValido = (d: string) => d === '' || decimal(2).test(d)
export const lineaValida = (l: Linea) => cantidadValida(l.cantidad) && precioValido(l.precio) && descuentoValido(l.descuento)
export const faltaStock = (l: Pick<Linea, 'producto' | 'cantidad'>) => l.producto.stock !== null && Number(l.cantidad) > Number(l.producto.stock)
export const sumar = (a: string, n: number) => Math.round(((Number(a) || 0) + n) * 1e6) / 1e6

/** Códigos de unidad de SUNAT (catálogo 03) más usados, en corto. */
const UNIDADES: Record<string, string> = {
  NIU: 'und',
  ZZ: 'servicio',
  KGM: 'kg',
  GRM: 'g',
  LTR: 'L',
  MLT: 'ml',
  MTR: 'm',
  BX: 'caja',
  PK: 'paquete',
  DZN: 'docena',
  GLL: 'galón',
  SET: 'juego',
  PR: 'par',
}
export const unidad = (codigo: string) => UNIDADES[codigo] ?? codigo

/** Preferencia de la pantalla que se recuerda en este equipo. */
export function usePreferencia<T extends string | boolean>(clave: string, inicial: T) {
  const [valor, setValor] = useState<T>(() => {
    try {
      const guardado = localStorage.getItem(clave)
      return guardado === null ? inicial : (JSON.parse(guardado) as T)
    } catch {
      return inicial
    }
  })
  const guardar = (v: T) => {
    setValor(v)
    try {
      localStorage.setItem(clave, JSON.stringify(v))
    } catch {
      // Sin almacenamiento (modo privado): solo dura la sesión.
    }
  }
  return [valor, guardar] as const
}
