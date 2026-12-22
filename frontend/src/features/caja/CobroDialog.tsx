import { useState } from 'react'
import { BanknoteIcon, CreditCardIcon, LandmarkIcon, Loader2Icon, PlusIcon, SmartphoneIcon, XIcon, type LucideIcon } from 'lucide-react'
import { METODOS, type Metodo, type Pago } from './api'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { formatMoneda } from '@/lib/format'

interface Fila {
  metodo: Metodo
  monto: string
  referencia: string
}

interface Props {
  titulo: string
  descripcion: string
  total: number
  iniciales?: Pago[]
  textoConfirmar: string
  onConfirmar: (pagos: Pago[], vuelto: number) => Promise<void>
  onCerrar: () => void
}

const ICONOS: Record<Metodo, LucideIcon> = {
  efectivo: BanknoteIcon,
  tarjeta: CreditCardIcon,
  yape: SmartphoneIcon,
  plin: SmartphoneIcon,
  transferencia: LandmarkIcon,
}

function IconoMetodo({ metodo }: { metodo: Metodo }) {
  const Icono = ICONOS[metodo]
  return <Icono />
}

/** Montos que el cliente suele entregar: el exacto y los billetes que lo cubren (en céntimos). */
function sugeridos(total: number): number[] {
  const montos = [total, ...[10, 20, 50, 100, 200].map((b) => Math.ceil(total / (b * 100)) * b * 100)]
  return [...new Set(montos)].filter((m) => m >= total && m > 0).slice(0, 5)
}

const centimos = (s: string) => (/^\d{1,9}(\.\d{0,2})?$/.test(s) ? Math.round(Number(s) * 100) : s === '' ? 0 : NaN)
const texto = (c: number) => (c / 100).toFixed(2)

/** Cobro con uno o varios medios de pago. El vuelto solo sale del efectivo. */
export function CobroDialog({ titulo, descripcion, total, iniciales, textoConfirmar, onConfirmar, onCerrar }: Props) {
  const [filas, setFilas] = useState<Fila[]>(() =>
    iniciales?.length ? iniciales.map((p) => ({ ...p, referencia: p.referencia ?? '' })) : [{ metodo: 'efectivo', monto: total.toFixed(2), referencia: '' }],
  )
  const [enviando, setEnviando] = useState(false)

  const debe = Math.round(total * 100)
  const montos = filas.map((f) => centimos(f.monto))
  const suma = montos.reduce((s, m) => s + m, 0)
  const efectivo = montos[filas.findIndex((f) => f.metodo === 'efectivo')] ?? 0
  const vuelto = suma - debe
  const error = Number.isNaN(suma)
    ? 'Revise los montos: use hasta 2 decimales.'
    : vuelto < 0
      ? `Faltan ${formatMoneda(-vuelto / 100)}.`
      : vuelto > efectivo
        ? 'Los pagos que no son en efectivo superan el total.'
        : null
  const libres = (Object.keys(METODOS) as Metodo[]).filter((m) => !filas.some((f) => f.metodo === m))

  const cambiar = (i: number, cambio: Partial<Fila>) => setFilas((fs) => fs.map((f, j) => (j === i ? { ...f, ...cambio } : f)))

  const confirmar = async () => {
    if (error || enviando) return
    setEnviando(true)
    try {
      await onConfirmar(
        filas
          .map((f, i) => ({ metodo: f.metodo, monto: montos[i] - (f.metodo === 'efectivo' ? vuelto : 0), referencia: f.referencia.trim() || null }))
          .filter((p) => p.monto > 0)
          .map((p) => ({ ...p, monto: texto(p.monto) })),
        vuelto / 100,
      )
    } finally {
      setEnviando(false)
    }
  }

  return (
    <Dialog open onOpenChange={(v) => !v && !enviando && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{titulo}</DialogTitle>
          <DialogDescription>{descripcion}</DialogDescription>
        </DialogHeader>
        <form
          id="cobro"
          noValidate
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault()
            e.stopPropagation()
            void confirmar()
          }}
        >
          <div className="flex items-baseline justify-between">
            <span className="text-muted-foreground">Por cobrar</span>
            <span className="text-3xl font-semibold tabular-nums">{formatMoneda(total)}</span>
          </div>
          {filas.map((f, i) => (
            <div key={f.metodo} className="grid gap-2">
              <Label htmlFor={`pago-${f.metodo}`}>{f.metodo === 'efectivo' ? 'Efectivo recibido' : METODOS[f.metodo]}</Label>
              <div className="flex gap-2">
                <Input
                  placeholder="0.00"
                  id={`pago-${f.metodo}`}
                  value={f.monto}
                  inputMode="decimal"
                  autoComplete="off"
                  autoFocus={i === filas.length - 1}
                  onFocus={(e) => e.target.select()}
                  onChange={(e) => cambiar(i, { monto: e.target.value.trim() })}
                />
                {f.metodo !== 'efectivo' && (
                  <Input
                    aria-label={`Número de operación de ${METODOS[f.metodo]}`}
                    placeholder="N.º de operación"
                    maxLength={50}
                    value={f.referencia}
                    onChange={(e) => cambiar(i, { referencia: e.target.value })}
                  />
                )}
                {filas.length > 1 && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    aria-label={`Quitar ${METODOS[f.metodo]}`}
                    onClick={() => setFilas((fs) => fs.filter((_, j) => j !== i))}
                  >
                    <XIcon />
                  </Button>
                )}
              </div>
              {f.metodo === 'efectivo' && (
                <div className="flex flex-wrap gap-1.5">
                  {sugeridos(filas.length === 1 ? debe : Math.max(debe - (suma - (Number.isNaN(montos[i]) ? 0 : montos[i])), 0)).map((m, j) => (
                    <Button
                      key={m}
                      type="button"
                      size="sm"
                      variant={centimos(f.monto) === m ? 'secondary' : 'outline'}
                      onClick={() => cambiar(i, { monto: texto(m) })}
                    >
                      {j === 0 ? 'Exacto' : formatMoneda(m / 100)}
                    </Button>
                  ))}
                </div>
              )}
            </div>
          ))}
          {libres.length > 0 && (
            <div className="flex flex-wrap gap-1.5">
              {libres.map((m) => (
                <Button
                  key={m}
                  type="button"
                  size="sm"
                  variant="secondary"
                  onClick={() =>
                    // Si lo anterior ya cubre el total, el nuevo medio lo reemplaza; si no, toma lo que falta.
                    setFilas((fs) => {
                      const fila = { metodo: m, referencia: '' }
                      return vuelto === 0 && fs.length === 1 ? [{ ...fila, monto: texto(debe) }] : [...fs, { ...fila, monto: vuelto < 0 ? texto(-vuelto) : '' }]
                    })
                  }
                >
                  <IconoMetodo metodo={m} />
                  {METODOS[m]}
                  <PlusIcon className="opacity-60" />
                </Button>
              ))}
            </div>
          )}
          <div role="status" className="bg-muted flex items-baseline justify-between rounded-lg p-3">
            {error ? (
              <span className="text-destructive text-sm">{error}</span>
            ) : (
              <>
                <span>Vuelto</span>
                <span className="text-2xl font-semibold tabular-nums">{formatMoneda(vuelto / 100)}</span>
              </>
            )}
          </div>
        </form>
        <DialogFooter>
          <Button variant="outline" onClick={onCerrar} disabled={enviando}>
            Cancelar
          </Button>
          <Button type="submit" form="cobro" disabled={!!error || enviando}>
            {enviando && <Loader2Icon className="animate-spin" />}
            {textoConfirmar}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
