import { ESTADOS_SUNAT, type EstadoResumen } from './api'
import { Badge } from '@/components/ui/badge'

/** Estado de un resumen diario o de una baja. */
export function EstadoEnvio({ estado }: { estado: EstadoResumen }) {
  const e = estado === 'sin_respuesta' ? { titulo: 'Sin respuesta', variante: 'outline' as const } : ESTADOS_SUNAT[estado]
  return <Badge variant={e.variante}>{e.titulo}</Badge>
}
