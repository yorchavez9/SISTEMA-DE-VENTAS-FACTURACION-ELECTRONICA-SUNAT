/**
 * Placeholder por defecto de un campo según su etiqueta y tipo, para que ningún campo quede vacío.
 * Los ejemplos son genéricos (no datos reales): orientan el formato que se espera.
 */
const REGLAS: [RegExp, string][] = [
  [/url/i, 'https://'],
  [/client_id/i, 'Ej.: 1a2b3c4d-…'],
  [/\bcci\b/i, '20 dígitos'],
  [/n[uú]mero de cuenta/i, 'Ej.: 191-1234567-0-12'],
  [/c[oó]digo recibido|c[oó]digo de verificaci[oó]n/i, 'Pegue aquí el código'],
  [/c[oó]digo sunat/i, 'Ej.: 037'],
  [/^(empresas|usuarios|sucursales)\b/i, '0'],
  [/peso/i, '0.000'],
  [/apellidos/i, 'Ej.: Pérez Gómez'],
  [/^nombres$/i, 'Ej.: Juan Carlos'],
  [/\bruc\b/i, '20123456789'],
  [/\bdni\b/i, '12345678'],
  [/correo|e-?mail/i, 'nombre@correo.com'],
  [/tel[eé]fono|celular|whatsapp/i, '987 654 321'],
  [/ubigeo/i, '150101'],
  [/direcci[oó]n|domicilio|lugar/i, 'Av. Los Olivos 123, Lima'],
  [/raz[oó]n social/i, 'Mi Empresa S.A.C.'],
  [/nombre comercial/i, 'Mi Tienda'],
  [/\bserie\b/i, 'F001'],
  [/placa/i, 'ABC-123'],
  [/licencia/i, 'Q12345678'],
  [/c[oó]digo de barras/i, '7750000000000'],
  [/\bsku\b|c[oó]digo/i, 'P-001'],
  [/porcentaje|tasa|%/i, '0.00'],
  [/precio|costo|monto|importe|total|valor|saldo|l[ií]mite|efectivo|apertura|declarado|pago/i, '0.00'],
  [/cantidad|stock|bultos|d[ií]as|n[uú]mero|correlativo/i, '0'],
  [/referencia|operaci[oó]n/i, 'Ej.: OP-000123'],
  [/observaci[oó]n|nota|motivo|descripci[oó]n|comentario|detalle/i, 'Escriba un detalle…'],
  [/contrase[nñ]a|clave|secret|token|password/i, '••••••••'],
  [/usuario/i, 'Ej.: USUARIO01'],
  [/^(su )?nombre$/i, 'Ej.: Juan Pérez'],
]

export function placeholderPara(label: string, tipo?: string, inputMode?: string): string {
  if (tipo === 'email') return 'nombre@correo.com'
  if (tipo === 'password') return '••••••••'
  if (tipo === 'date') return 'dd/mm/aaaa'
  if (tipo === 'month') return 'aaaa-mm'
  if (tipo === 'url') return 'https://'
  const limpia = label.replace(/\s*\((opcional|.*?)\)\s*$/i, '').trim()
  for (const [regla, ejemplo] of REGLAS) if (regla.test(limpia)) return ejemplo
  if (tipo === 'number' || inputMode === 'decimal') return '0.00'
  if (inputMode === 'numeric') return '0'
  // «Ingrese distrito», pero conserva siglas como «MTC».
  const inicio = /^[A-ZÁÉÍÓÚÑ]{2}/.test(limpia) ? limpia : `${limpia.charAt(0).toLowerCase()}${limpia.slice(1)}`
  return limpia ? `Ingrese ${inicio}` : 'Escriba aquí…'
}
