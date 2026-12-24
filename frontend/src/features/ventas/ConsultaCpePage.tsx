import { useState } from 'react'
import { Link, useLocation } from 'react-router'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useMutation } from '@tanstack/react-query'
import { Loader2Icon, SearchIcon } from 'lucide-react'
import { consultasApi, TIPOS_COMPROBANTE, type ConsultaCpe } from './api'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoSelect, CampoTexto } from '@/components/shared/Campos'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { mensajeError } from '@/lib/errors'

const TIPOS = ['01', '03', '07', '08'] as const

const schema = z.object({
  ruc_emisor: z.string().regex(/^(10|15|16|17|20)\d{9}$/, 'RUC de 11 dígitos.'),
  tipo_doc: z.enum(TIPOS),
  serie: z.string().trim().regex(/^[A-Za-z0-9]{4}$/, '4 caracteres, p. ej. F001.'),
  correlativo: z.string().trim().regex(/^[1-9]\d{0,7}$/, 'Número sin ceros a la izquierda.'),
  fecha_emision: z.string().regex(/^\d{4}-\d{2}-\d{2}$/, 'Indique la fecha.'),
  monto: z
    .string()
    .trim()
    .regex(/^\d{1,9}(\.\d{1,2})?$/, 'Use hasta 2 decimales.')
    .refine((v) => Number(v) > 0, 'Debe ser mayor que cero.'),
})
type Valores = z.infer<typeof schema>

/** Prellenado desde otra pantalla (p. ej., una compra), por el estado de la navegación. */
export type ConsultaInicial = Partial<Valores>

/** Consulta en SUNAT el estado (CPE) o la constancia (CDR) de un comprobante propio o de un proveedor. */
export function ConsultaCpePage() {
  const { empresa } = useSesion()
  const inicial = (useLocation().state ?? {}) as ConsultaInicial
  const form = useForm<Valores>({
    resolver: zodResolver(schema),
    defaultValues: { ruc_emisor: empresa?.ruc ?? '', tipo_doc: '01', serie: '', correlativo: '', fecha_emision: '', monto: '', ...inicial },
  })
  const [resultado, setResultado] = useState<{ tipo: 'CPE' | 'CDR'; datos: ConsultaCpe } | null>(null)
  const consulta = useMutation({
    mutationFn: async ({ tipo, v }: { tipo: 'CPE' | 'CDR'; v: Valores }) => ({ tipo, datos: tipo === 'CPE' ? await consultasApi.estado(v) : await consultasApi.cdr(v) }),
    onMutate: () => setResultado(null),
    onSuccess: setResultado,
  })
  const cdr = async () => {
    // El CDR solo necesita emisor, tipo, serie y número.
    if (await form.trigger(['ruc_emisor', 'tipo_doc', 'serie', 'correlativo'])) consulta.mutate({ tipo: 'CDR', v: form.getValues() })
  }
  const error = consulta.error ? mensajeError(consulta.error) : null

  return (
    <>
      <PageHeader titulo="Consultar CPE" descripcion="Verifique en SUNAT un comprobante propio o de un proveedor, por ejemplo antes de pagarlo." />
      <div className="grid items-start gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader>
            <CardTitle>Comprobante</CardTitle>
            <CardDescription>El estado necesita todos los datos; el CDR, solo emisor, tipo, serie y número.</CardDescription>
          </CardHeader>
          <CardContent>
            <form onSubmit={form.handleSubmit((v) => consulta.mutate({ tipo: 'CPE', v }))} noValidate className="grid gap-4 sm:grid-cols-2">
              <CampoTexto control={form.control} name="ruc_emisor" label="RUC del emisor" inputMode="numeric" maxLength={11} />
              <CampoSelect control={form.control} name="tipo_doc" label="Tipo" opciones={TIPOS.map((t) => ({ value: t, label: TIPOS_COMPROBANTE[t] }))} />
              <CampoTexto control={form.control} name="serie" label="Serie" maxLength={4} autoComplete="off" />
              <CampoTexto control={form.control} name="correlativo" label="Número" inputMode="numeric" maxLength={8} autoComplete="off" placeholder="Ej.: 123" />
              <CampoTexto control={form.control} name="fecha_emision" label="Fecha de emisión" type="date" />
              <CampoTexto control={form.control} name="monto" label="Importe total (S/)" inputMode="decimal" autoComplete="off" />
              <div className="flex flex-wrap gap-2 sm:col-span-2">
                <Button type="submit" disabled={consulta.isPending}>
                  {consulta.isPending ? <Loader2Icon className="animate-spin" /> : <SearchIcon />}
                  Consultar estado
                </Button>
                <Button type="button" variant="outline" disabled={consulta.isPending} onClick={cdr}>
                  Consultar CDR
                </Button>
              </div>
            </form>
          </CardContent>
        </Card>
        <div className="grid gap-4">
          {error && (
            <Alert variant="destructive">
              <AlertTitle>No se pudo consultar</AlertTitle>
              <AlertDescription>
                <p>{error}</p>
                {error.includes('client_id') && (
                  <p>
                    Registre las credenciales API de SUNAT (client_id y client_secret, las mismas de guías) en{' '}
                    <Link to="/configuracion/facturacion" className="underline underline-offset-4">
                      Facturación electrónica
                    </Link>
                    .
                  </p>
                )}
              </AlertDescription>
            </Alert>
          )}
          {resultado && <Resultado {...resultado} />}
        </div>
      </div>
    </>
  )
}

/** La API no documenta el formato de la respuesta: se muestra lo que devuelve, campo por campo. */
function Resultado({ tipo, datos }: { tipo: 'CPE' | 'CDR'; datos: ConsultaCpe }) {
  const filas = datos && typeof datos === 'object' ? Object.entries(datos) : []

  return (
    <Card>
      <CardHeader>
        <CardTitle>Respuesta de SUNAT ({tipo === 'CPE' ? 'estado' : 'CDR'})</CardTitle>
        <CardDescription>Tal como la devuelve la API de facturación.</CardDescription>
      </CardHeader>
      <CardContent>
        {filas.length === 0 ? (
          <p className="text-muted-foreground text-sm">La API no devolvió datos.</p>
        ) : (
          <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
            {filas.map(([k, v]) => (
              <div key={k} className="contents">
                <dt className="text-muted-foreground font-mono">{k}</dt>
                <dd className="break-all">{typeof v === 'object' && v !== null ? JSON.stringify(v) : String(v ?? '-')}</dd>
              </div>
            ))}
          </dl>
        )}
      </CardContent>
    </Card>
  )
}
