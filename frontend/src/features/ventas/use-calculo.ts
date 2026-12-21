import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { ventasApi, ventasKeys } from './api'
import { useDebounce } from '@/hooks/use-debounce'

/** Totales calculados por el servidor: son los mismos que se guardan y se envían. null = aún no se puede calcular. */
export function useCalculo(venta: object | null, tipo: 'venta' | 'cotizacion' = 'venta') {
  const entrada = JSON.stringify(venta)
  const consultada = useDebounce(entrada, 300)
  const calculo = useQuery({
    queryKey: [...ventasKeys.todo, 'calculo', tipo, consultada],
    queryFn: ({ signal }) => ventasApi.calcular(JSON.parse(consultada), signal, tipo),
    enabled: consultada !== 'null',
    placeholderData: keepPreviousData,
    retry: false,
  })
  const totales = venta && !calculo.error ? calculo.data : undefined

  return {
    totales,
    error: venta ? calculo.error : null,
    alDia: venta !== null && entrada === consultada && !calculo.isPlaceholderData && !calculo.isFetching && !calculo.error,
    /** Lo que paga el cliente: la detracción la deposita aparte y la percepción se cobra encima. */
    porPagar: totales ? Math.round((Number(totales.total) - Number(totales.detraccion?.monto ?? 0) + (totales.percepcion?.en_cobro ? 0 : Number(totales.percepcion?.monto ?? 0))) * 100) / 100 : 0,
  }
}
