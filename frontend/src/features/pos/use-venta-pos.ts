import { useState } from 'react'
import { toast } from 'sonner'
import type { ClienteVenta } from '@/features/ventas/Selectores'
import { enMoneda, enSoles, FACTURA, NOTA_VENTA, precioDe, type OpcionesVenta, type ProductoVenta } from '@/features/ventas/api'
import { useCalculo } from '@/features/ventas/use-calculo'
import { formatCantidad } from '@/lib/format'
import { faltaStock, lineaValida, sumar, unidad, type Linea } from './tipos'

/**
 * Estado de una venta del punto de venta. Arma la misma entrada que la venta normal (al contado):
 * el servidor calcula los totales y valida precios, descuentos y stock.
 */
export function useVentaPos(o: OpcionesVenta) {
  const [serieId, setSerieId] = useState(String((o.series.find((s) => s.tipo_comprobante !== FACTURA) ?? o.series[0])?.id ?? NOTA_VENTA))
  const [almacenId, setAlmacenId] = useState(o.almacenes[0].id)
  const [listaId, setListaId] = useState<number | null>(null)
  const [envio, setEnvio] = useState(o.boleta_envio)
  const [moneda, setMoneda] = useState<'PEN' | 'USD'>('PEN')
  const [cliente, setCliente] = useState<ClienteVenta | null>(null)
  const [lineas, setLineas] = useState<Linea[]>([])

  const interna = serieId === NOTA_VENTA
  const factura = o.series.find((s) => String(s.id) === serieId)?.tipo_comprobante === FACTURA
  // En dólares solo factura o boleta, y con el tipo de cambio de hoy.
  const tc = moneda === 'USD' && !interna ? o.tipo_cambio : null
  const enDolares = tc !== null

  const precioDeLinea = (l: Linea) => l.precio || enMoneda(precioDe(l.producto, listaId, l.cantidad), tc)
  const validas = lineas.length > 0 && lineas.every(lineaValida)
  const entrada = {
    moneda: enDolares ? 'USD' : 'PEN',
    serie_id: interna ? null : Number(serieId),
    nota_venta: interna,
    almacen_id: almacenId,
    lista_precio_id: listaId,
    forma_pago: 'contado',
    tercero_id: cliente?.id ?? null,
    items: lineas.map((l) => ({ producto_id: l.producto.id, cantidad: l.cantidad, precio_unitario: precioDeLinea(l), descuento: l.descuento || null })),
  }
  const calculo = useCalculo(validas ? entrada : null)
  const sinRuc = factura && cliente?.tipo_doc !== '6'
  const listo = validas && calculo.alDia && !lineas.some(faltaStock) && !sinRuc

  const agregar = (p: ProductoVenta) => {
    const previa = lineas.find((l) => l.producto.id === p.id)
    const cantidad = previa ? String(sumar(previa.cantidad, 1)) : '1'
    if (faltaStock({ producto: p, cantidad })) {
      toast.error(`${p.nombre}: hay ${formatCantidad(p.stock ?? 0)} ${unidad(p.unidad)}.`)
      return
    }
    // Se guarda el producto recién consultado: trae precio y stock actuales.
    setLineas(previa ? lineas.map((l) => (l === previa ? { ...l, producto: p, cantidad } : l)) : [...lineas, { producto: p, cantidad, precio: '', descuento: '' }])
  }
  const cambiar = (id: number, cambio: Partial<Omit<Linea, 'producto'>>) => setLineas((ls) => ls.map((l) => (l.producto.id === id ? { ...l, ...cambio } : l)))
  const quitar = (id: number) => setLineas((ls) => ls.filter((l) => l.producto.id !== id))
  const vaciar = () => {
    setLineas([])
    setCliente(null)
  }

  return {
    o,
    serieId,
    almacenId,
    listaId,
    envio,
    moneda: enDolares ? ('USD' as const) : ('PEN' as const),
    cliente,
    lineas,
    interna,
    factura,
    tc,
    entrada,
    ...calculo,
    /** Lo que entra a caja: en dólares, en soles al tipo de cambio de la venta. */
    aCobrar: enSoles(calculo.porPagar, tc),
    sinRuc,
    listo,
    precioDeLinea,
    /** Boletas en soles: individual o resumen. Factura y dólares, siempre individual. */
    envioModo: factura ? null : enDolares ? ('individual' as const) : envio,
    setSerieId,
    setEnvio,
    setListaId,
    setCliente,
    agregar,
    cambiar,
    quitar,
    vaciar,
    /** El stock que se muestra es el del almacén elegido: el carrito empieza de nuevo. */
    setAlmacenId: (id: number) => {
      setAlmacenId(id)
      setLineas([])
    },
    /** Los precios escritos a mano estaban en la otra moneda: vuelven al del catálogo. */
    setMoneda: (m: 'PEN' | 'USD') => {
      setMoneda(m)
      setLineas((ls) => ls.map((l) => ({ ...l, precio: '', descuento: '' })))
    },
    /** Tras cobrar. */
    reiniciar: () => {
      setLineas([])
      setCliente(null)
    },
  }
}

export type VentaPos = ReturnType<typeof useVentaPos>
