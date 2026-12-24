import { useEffect, useRef, useState } from 'react'
import { mostrarDocumento } from '@/features/documentos/visor'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { useController, useFieldArray, useForm, useWatch, type Control } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { Loader2Icon, PlusIcon, Trash2Icon, XIcon } from 'lucide-react'
import { toast } from 'sonner'
import { z } from 'zod'
import {
  ENTRE_ESTABLECIMIENTOS,
  guiasApi,
  guiasKeys,
  MOTIVOS,
  PRIVADO,
  PUBLICO,
  VENTA,
  type GuiaInput,
  type GuiaDetalle,
  type OpcionesGuia,
  type TransferenciaParaGuia,
  type VentaParaGuia,
} from './api'
import { BuscadorProducto } from '@/features/inventario/BuscadorProducto'
import { BuscadorCliente, type ClienteVenta } from '@/features/ventas/Selectores'
import { useSesion } from '@/features/auth/sesion-context'
import { CampoUbigeo } from '@/components/shared/CampoUbigeo'
import { CampoSelect, CampoSwitch, CampoTexto } from '@/components/shared/Campos'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Field, FieldError, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { aplicarErroresValidacion, mensajeError } from '@/lib/errors'
import { formatCantidad, hoyLima } from '@/lib/format'
import { nuevaIdempotencyKey } from '@/lib/http'

const placa = z
  .string()
  .trim()
  .regex(/^[A-Za-z0-9]{3}-?[A-Za-z0-9]{3,4}$/, 'Placa inválida.')
const schema = z
  .object({
    cod_traslado: z.string(),
    serie_id: z.string().min(1, 'Seleccione.'),
    fecha_traslado: z
      .string()
      .min(1, 'Indique la fecha.')
      .refine((v) => v >= hoyLima(), 'No puede ser una fecha pasada.'),
    almacen_id: z.string().min(1, 'Seleccione.'),
    llegada_almacen_id: z.string(),
    tercero_id: z.number().nullable(),
    llegada_direccion: z.string().trim().max(200),
    llegada_ubigeo: z.string().trim(),
    mod_traslado: z.string(),
    vehiculo_m1l: z.boolean(),
    placa: z.string().trim(),
    conductores: z.array(
      z.object({
        tipo_doc: z.string(),
        num_doc: z
          .string()
          .trim()
          .regex(/^\d{8,12}$/, 'Entre 8 y 12 números.'),
        nombres: z.string().trim().min(1, 'Requerido.').max(100),
        apellidos: z.string().trim().min(1, 'Requerido.').max(100),
        licencia: z
          .string()
          .trim()
          .regex(/^[A-Za-z0-9]{9,10}$/, '9 o 10 letras o números.'),
      }),
    ),
    transportista_ruc: z.string().trim(),
    transportista_nombre: z.string().trim().max(200),
    transportista_mtc: z.string().trim().max(20),
    peso_total: z
      .string()
      .trim()
      .regex(/^\d{1,8}(\.\d{1,3})?$/, 'Hasta 3 decimales.')
      .refine((v) => Number(v) > 0, 'Debe ser mayor que cero.'),
    und_peso_total: z.string(),
    num_bultos: z
      .string()
      .trim()
      .regex(/^\d{0,6}$/, 'Solo números.'),
    items: z
      .array(
        z.object({
          producto_id: z.number(),
          sku: z.string(),
          nombre: z.string(),
          unidad: z.string(),
          maximo: z.string().nullable(),
          cantidad: z
            .string()
            .trim()
            .regex(/^\d{1,9}(\.\d{1,6})?$/, 'Número inválido.')
            .refine((v) => Number(v) > 0, 'Debe ser mayor que cero.'),
        }),
      )
      .min(1, 'Agregue al menos un producto.'),
  })
  .superRefine((d, ctx) => {
    const falta = (path: string, message: string) => ctx.addIssue({ code: 'custom', path: [path], message })
    if (d.cod_traslado === VENTA) {
      if (d.tercero_id === null) falta('tercero_id', 'Elija el destinatario.')
      if (d.llegada_direccion.length < 3) falta('llegada_direccion', 'Indique la dirección de llegada.')
      if (!/^\d{6}$/.test(d.llegada_ubigeo)) falta('llegada_ubigeo', '6 números.')
    } else if (!d.llegada_almacen_id) falta('llegada_almacen_id', 'Seleccione.')
    if (d.mod_traslado === PUBLICO) {
      if (!/^\d{11}$/.test(d.transportista_ruc)) falta('transportista_ruc', 'RUC de 11 números.')
      if (!d.transportista_nombre) falta('transportista_nombre', 'Requerido.')
    } else if (!d.vehiculo_m1l) {
      if (!placa.safeParse(d.placa).success) falta('placa', 'Placa inválida.')
      if (d.conductores.length === 0) falta('conductores', 'Agregue al conductor.')
    }
    d.items.forEach((i, n) => {
      if (i.maximo !== null && Number(i.cantidad) > Number(i.maximo))
        ctx.addIssue({
          code: 'custom',
          path: ['items', n, 'cantidad'],
          message: `Quedan ${formatCantidad(i.maximo)}.`,
        })
    })
  })
type Form = z.infer<typeof schema>

const CONDUCTOR = {
  tipo_doc: '1',
  num_doc: '',
  nombres: '',
  apellidos: '',
  licencia: '',
}

export function NuevaGuiaPage() {
  const [params] = useSearchParams()
  const ventaId = Number(params.get('venta')) || null
  const opciones = useQuery({
    queryKey: guiasKeys.opciones,
    queryFn: guiasApi.opciones,
  })
  const venta = useQuery({
    queryKey: guiasKeys.venta(ventaId ?? 0),
    queryFn: () => guiasApi.venta(ventaId!),
    enabled: ventaId !== null,
    staleTime: 0,
  })
  const transferenciaId = ventaId === null ? Number(params.get('transferencia')) || null : null
  const transferencia = useQuery({
    queryKey: guiasKeys.transferencia(transferenciaId ?? 0),
    queryFn: () => guiasApi.transferencia(transferenciaId!),
    enabled: transferenciaId !== null,
    staleTime: 0,
  })

  const corregirId = Number(params.get('corregir')) || null
  const previa = useQuery({
    queryKey: guiasKeys.detalle(corregirId ?? 0),
    queryFn: () => guiasApi.ver(corregirId!),
    enabled: corregirId !== null,
    staleTime: 0,
  })

  const error = opciones.error ?? venta.error ?? transferencia.error ?? previa.error
  return (
    <>
      <PageHeader
        titulo={previa.data ? `Corregir guía ${previa.data.numero}` : 'Nueva guía de remisión'}
        descripcion={
          previa.data
            ? (previa.data.envio_error ?? previa.data.sunat_mensaje ?? 'Rechazada por SUNAT.')
            : venta.data
              ? `Despacho de ${venta.data.numero}`
              : transferencia.data
                ? `Transferencia ${transferencia.data.numero}`
                : 'Remitente, tipo 09.'
        }
      />
      {error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(error)}</AlertDescription>
        </Alert>
      ) : !opciones.data || (ventaId !== null && !venta.data) || (transferenciaId !== null && !transferencia.data) || (corregirId !== null && !previa.data) ? (
        <Skeleton className="h-96" />
      ) : (
        <Formulario o={opciones.data} venta={venta.data ?? null} transferencia={transferencia.data ?? null} previa={previa.data ?? null} />
      )}
    </>
  )
}

function Formulario({
  o,
  venta,
  transferencia,
  previa,
}: {
  o: OpcionesGuia
  venta: VentaParaGuia | null
  transferencia: TransferenciaParaGuia | null
  /** Al corregir una guía no aceptada. */
  previa: GuiaDetalle | null
}) {
  const { puede } = useSesion()
  const navigate = useNavigate()
  const qc = useQueryClient()
  const clave = useRef(nuevaIdempotencyKey())
  const [destinatario, setDestinatario] = useState<ClienteVenta | null>(
    venta?.tercero ??
      (previa?.tercero_id
        ? { id: previa.tercero_id, tipo_doc: previa.destinatario_tipo_doc, num_doc: previa.destinatario_num_doc, razon_social: previa.destinatario_nombre }
        : null),
  )
  const almacenInicial = previa?.almacen_id ?? venta?.almacen_id ?? transferencia?.almacen_id ?? o.almacenes.find((a) => a.permitido)?.id
  // Lo que viene de una venta o transferencia no se cambia: ni sus almacenes ni su cliente.
  const origen = venta ?? transferencia ?? (previa && (previa.comprobante_id !== null || previa.operacion_id !== null) ? previa : null)
  const conductoresPrevios = previa?.conductores?.length ? previa.conductores : [CONDUCTOR]

  const form = useForm<Form>({
    resolver: zodResolver(schema),
    defaultValues: {
      cod_traslado: previa?.cod_traslado ?? (transferencia ? ENTRE_ESTABLECIMIENTOS : VENTA),
      serie_id: previa ? String(previa.serie_id) : o.series.length === 1 ? String(o.series[0].id) : '',
      fecha_traslado: previa && previa.fecha_traslado.slice(0, 10) >= hoyLima() ? previa.fecha_traslado.slice(0, 10) : hoyLima(),
      almacen_id: almacenInicial ? String(almacenInicial) : '',
      llegada_almacen_id: previa?.llegada_almacen_id ? String(previa.llegada_almacen_id) : transferencia ? String(transferencia.almacen_destino_id) : '',
      tercero_id: previa?.tercero_id ?? venta?.tercero?.id ?? null,
      llegada_direccion: previa && previa.cod_traslado === VENTA ? previa.llegada_direccion : (venta?.tercero?.direccion ?? ''),
      llegada_ubigeo: previa && previa.cod_traslado === VENTA ? previa.llegada_ubigeo : (venta?.tercero?.ubigeo ?? ''),
      mod_traslado: previa?.mod_traslado ?? PRIVADO,
      vehiculo_m1l: previa?.vehiculo_m1l ?? false,
      placa: previa?.vehiculo?.placa ?? '',
      conductores: conductoresPrevios,
      transportista_ruc: previa?.transportista?.num_doc ?? '',
      transportista_nombre: previa?.transportista?.razon_social ?? '',
      transportista_mtc: previa?.transportista?.nro_mtc ?? '',
      peso_total: previa ? String(Number(previa.peso_total)) : '',
      und_peso_total: previa?.und_peso_total ?? 'KGM',
      num_bultos: previa?.num_bultos ? String(previa.num_bultos) : '',
      // Al corregir, el servidor revisa lo que falta trasladar.
      items: previa
        ? previa.items.map((i) => ({
            producto_id: i.producto_id,
            sku: i.codigo,
            nombre: i.descripcion,
            unidad: i.unidad,
            maximo: null,
            cantidad: String(Number(i.cantidad)),
          }))
        : ((venta ?? transferencia)?.items ?? []).map((i) => ({
            producto_id: i.producto_id,
            sku: i.codigo,
            nombre: i.descripcion,
            unidad: i.unidad,
            maximo: i.pendiente,
            cantidad: i.pendiente,
          })),
    },
  })
  const { control, setValue, handleSubmit, setError } = form
  const items = useFieldArray({ control, name: 'items' })
  const conductores = useFieldArray({ control, name: 'conductores' })
  const [motivo, modalidad, m1l, almacenId, serieId] = useWatch({
    control,
    name: ['cod_traslado', 'mod_traslado', 'vehiculo_m1l', 'almacen_id', 'serie_id'],
  })
  const partida = o.almacenes.find((a) => String(a.id) === almacenId)
  const sinDireccion = partida && (!partida.sucursal.direccion || !/^\d{6}$/.test(partida.sucursal.ubigeo ?? ''))
  const llegadas = o.almacenes.filter((a) => partida && a.sucursal_id !== partida.sucursal_id)

  // La serie se elige entre las de la sucursal de partida, si tiene.
  useEffect(() => {
    const propias = o.series.filter((s) => s.sucursal_id === partida?.sucursal_id)
    if (propias.length === 1 && !propias.some((s) => String(s.id) === serieId)) setValue('serie_id', String(propias[0].id))
  }, [partida?.sucursal_id, o.series, serieId, setValue])

  const emitir = useMutation({
    mutationFn: (d: Form) => {
      const input: GuiaInput = {
        serie_id: Number(d.serie_id),
        cod_traslado: d.cod_traslado,
        mod_traslado: d.mod_traslado,
        fecha_traslado: d.fecha_traslado,
        almacen_id: Number(d.almacen_id),
        peso_total: d.peso_total,
        und_peso_total: d.und_peso_total,
        num_bultos: d.num_bultos ? Number(d.num_bultos) : null,
        vehiculo_m1l: d.mod_traslado === PRIVADO && d.vehiculo_m1l,
        items: d.items.map((i) => ({
          producto_id: i.producto_id,
          cantidad: i.cantidad,
        })),
        ...(d.cod_traslado === VENTA
          ? {
              tercero_id: d.tercero_id,
              comprobante_id: venta?.id ?? null,
              llegada_direccion: d.llegada_direccion,
              llegada_ubigeo: d.llegada_ubigeo,
            }
          : { llegada_almacen_id: Number(d.llegada_almacen_id), operacion_id: transferencia?.id ?? null }),
        ...(d.mod_traslado === PUBLICO
          ? {
              transportista: {
                num_doc: d.transportista_ruc,
                razon_social: d.transportista_nombre,
                ...(d.transportista_mtc && { nro_mtc: d.transportista_mtc }),
              },
            }
          : d.vehiculo_m1l
            ? {}
            : {
                vehiculo: { placa: d.placa, secundarias: [] },
                conductores: d.conductores,
              }),
      }
      return previa ? guiasApi.corregir(previa.id, input) : guiasApi.crear(input, clave.current)
    },
    onSuccess: (g) => {
      void qc.invalidateQueries({ queryKey: guiasKeys.todo })
      toast.success(previa ? `Guía ${g.numero} corregida y enviada.` : `Guía ${g.numero} registrada.`)
      mostrarDocumento({ tipo: 'guia', id: g.id })
      navigate('/ventas/guias')
    },
    onError: (e) => {
      // Una respuesta del servidor deja la operación cerrada: el próximo intento es otro.
      if (isAxiosError(e) && e.response && e.response.status < 500 && e.response.status !== 409) clave.current = nuevaIdempotencyKey()
      if (!aplicarErroresValidacion(e, setError)) toast.error(mensajeError(e))
    },
  })

  const bloqueo = !o.puede_emitir
    ? 'Conecte la API de facturación para emitir guías.'
    : !o.gre_configurado
      ? 'Registre las credenciales de guías de remisión de SUNAT.'
      : o.series.length === 0
        ? 'Cree una serie de guía de remisión (T001) en Sucursales y series.'
        : null

  return (
    <form onSubmit={handleSubmit((d) => emitir.mutate(d))} className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start" noValidate>
      <div className="grid min-w-0 gap-4">
        {bloqueo && (
          <Alert variant="destructive">
            <AlertDescription className="flex flex-wrap items-center gap-x-3">
              {bloqueo}
              {puede('empresa.integracion') && (
                <Link
                  className="font-medium underline-offset-4 hover:underline"
                  to={o.series.length === 0 && o.gre_configurado ? '/configuracion/sucursales' : '/configuracion/facturacion/sunat'}
                >
                  Ir a configuración
                </Link>
              )}
            </AlertDescription>
          </Alert>
        )}

        <Card>
          <CardHeader>
            <CardTitle>Traslado</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-4 sm:grid-cols-2">
            <CampoSelect
              control={control}
              name="cod_traslado"
              label="Motivo"
              disabled={origen !== null || previa !== null}
              opciones={Object.entries(MOTIVOS).map(([value, label]) => ({
                value,
                label,
              }))}
            />
            <CampoTexto control={control} name="fecha_traslado" label="Fecha de traslado" type="date" min={hoyLima()} />
            <CampoSelect
              control={control}
              name="almacen_id"
              label="Sale de"
              disabled={transferencia !== null || !!previa?.operacion_id}
              opciones={o.almacenes
                .filter((a) => a.permitido || String(a.id) === almacenId)
                .map((a) => ({
                  value: String(a.id),
                  label: `${a.nombre} · ${a.sucursal.nombre}`,
                }))}
            />
            {o.series.length > 1 && (
              <CampoSelect
                control={control}
                name="serie_id"
                label="Serie"
                opciones={o.series.map((s) => ({
                  value: String(s.id),
                  label: s.serie,
                }))}
              />
            )}
            {sinDireccion && (
              <p className="text-destructive text-sm sm:col-span-2">
                Falta la dirección o el ubigeo de {partida.sucursal.nombre}. Regístrelos en Sucursales y series.
              </p>
            )}

            {motivo === ENTRE_ESTABLECIMIENTOS ? (
              <CampoSelect
                control={control}
                name="llegada_almacen_id"
                label="Llega a"
                disabled={transferencia !== null || !!previa?.operacion_id}
                descripcion={llegadas.length === 0 ? 'Necesita otro establecimiento con almacén.' : undefined}
                opciones={llegadas.map((a) => ({
                  value: String(a.id),
                  label: `${a.nombre} · ${a.sucursal.nombre}`,
                }))}
              />
            ) : (
              <>
                <Field data-invalid={!!form.formState.errors.tercero_id} className="sm:col-span-2">
                  <FieldLabel htmlFor="destinatario">Destinatario</FieldLabel>
                  {venta || previa?.comprobante_id ? (
                    <p className="text-sm">
                      {destinatario ? `${destinatario.num_doc} · ${destinatario.razon_social}` : 'La venta no tiene cliente registrado.'}
                    </p>
                  ) : (
                    <BuscadorCliente
                      id="destinatario"
                      cliente={destinatario}
                      vacio="Buscar cliente"
                      onElegir={(t) => {
                        setDestinatario(t)
                        setValue('tercero_id', t.id, { shouldValidate: true })
                        setValue('llegada_direccion', t.direccion ?? '')
                        setValue('llegada_ubigeo', t.ubigeo ?? '')
                      }}
                    />
                  )}
                  <FieldError errors={[form.formState.errors.tercero_id]} />
                </Field>
                <CampoTexto control={control} name="llegada_direccion" label="Dirección de llegada" maxLength={200} />
                <CampoUbigeo control={control} name="llegada_ubigeo" label="Ubigeo de llegada" className="sm:col-span-2" />
              </>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Transporte</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-4 sm:grid-cols-2">
            <CampoSelect
              control={control}
              name="mod_traslado"
              label="Modalidad"
              className="sm:col-span-2"
              opciones={[
                { value: PRIVADO, label: 'Privado: con vehículo propio' },
                {
                  value: PUBLICO,
                  label: 'Público: con una empresa de transporte',
                },
              ]}
            />
            {modalidad === PUBLICO ? (
              <>
                <CampoTexto control={control} name="transportista_ruc" label="RUC del transportista" inputMode="numeric" maxLength={11} />
                <CampoTexto control={control} name="transportista_mtc" label="Registro MTC (opcional)" maxLength={20} />
                <CampoTexto control={control} name="transportista_nombre" label="Razón social" maxLength={200} className="sm:col-span-2" />
              </>
            ) : (
              <>
                <CampoSwitch
                  control={control}
                  name="vehiculo_m1l"
                  label="Vehículo menor (M1 o L)"
                  descripcion="Motos y autos pequeños: sin placa ni conductor."
                  className="sm:col-span-2"
                />
                {!m1l && (
                  <>
                    <CampoTexto control={control} name="placa" label="Placa" maxLength={8} placeholder="ABC-123" className="sm:col-span-2 sm:max-w-48" />
                    {conductores.fields.map((c, n) => (
                      <fieldset key={c.id} className="grid gap-3 sm:col-span-2 sm:grid-cols-2">
                        <legend className="mb-2 flex w-full items-center justify-between text-sm font-medium">
                          {n === 0 ? 'Conductor' : `Conductor ${n + 1}`}
                          {n > 0 && (
                            <Button type="button" variant="ghost" size="icon-sm" aria-label="Quitar conductor" onClick={() => conductores.remove(n)}>
                              <XIcon />
                            </Button>
                          )}
                        </legend>
                        <CampoSelect
                          control={control}
                          name={`conductores.${n}.tipo_doc`}
                          label="Documento"
                          opciones={[
                            { value: '1', label: 'DNI' },
                            { value: '4', label: 'Carnet de extranjería' },
                          ]}
                        />
                        <CampoTexto
                          control={control}
                          name={`conductores.${n}.num_doc`}
                          label="Número"
                          inputMode="numeric"
                          maxLength={12}
                          placeholder="12345678"
                        />
                        <CampoTexto control={control} name={`conductores.${n}.nombres`} label="Nombres" maxLength={100} />
                        <CampoTexto control={control} name={`conductores.${n}.apellidos`} label="Apellidos" maxLength={100} />
                        <CampoTexto control={control} name={`conductores.${n}.licencia`} label="Licencia" maxLength={10} placeholder="Q12345678" />
                      </fieldset>
                    ))}
                    {conductores.fields.length < 3 && (
                      <Button type="button" variant="ghost" size="sm" className="justify-self-start" onClick={() => conductores.append(CONDUCTOR)}>
                        <PlusIcon />
                        {conductores.fields.length === 0 ? 'Agregar conductor' : 'Otro conductor'}
                      </Button>
                    )}
                    <FieldError className="sm:col-span-2" errors={[form.formState.errors.conductores?.root ?? form.formState.errors.conductores]} />
                  </>
                )}
              </>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Bienes</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-3">
            {items.fields.length === 0 && <p className="text-muted-foreground text-sm">Agregue los productos que se trasladan.</p>}
            {items.fields.map((i, n) => (
              <div key={i.id} className="flex items-start gap-3">
                <div className="grid min-w-0 flex-1 pt-2 leading-tight">
                  <span className="truncate text-sm">{i.nombre}</span>
                  <span className="text-muted-foreground font-mono text-xs">
                    {i.sku}
                    {i.maximo !== null && ` · quedan ${formatCantidad(i.maximo)}`}
                  </span>
                </div>
                <Cantidad control={control} n={n} unidad={i.unidad} />
                <Button type="button" variant="ghost" size="icon" aria-label={`Quitar ${i.nombre}`} onClick={() => items.remove(n)}>
                  <Trash2Icon />
                </Button>
              </div>
            ))}
            {!origen && puede('inventario.ver') && almacenId && (
              <BuscadorProducto
                almacenId={Number(almacenId)}
                excluir={items.fields.map((i) => i.producto_id)}
                onElegir={(p) =>
                  items.append({
                    producto_id: p.id,
                    sku: p.sku,
                    nombre: p.nombre,
                    unidad: p.unidad,
                    maximo: null,
                    cantidad: '1',
                  })
                }
              />
            )}
            <FieldError errors={[form.formState.errors.items?.root ?? form.formState.errors.items]} />
          </CardContent>
        </Card>
      </div>

      <Card className="lg:sticky lg:top-[4.5rem]">
        <CardContent className="grid gap-4">
          <div className="grid grid-cols-[minmax(0,1fr)_6rem] items-start gap-3">
            <CampoTexto control={control} name="peso_total" label="Peso total" inputMode="decimal" />
            <CampoSelect
              control={control}
              name="und_peso_total"
              label="Unidad"
              opciones={[
                { value: 'KGM', label: 'kg' },
                { value: 'TNE', label: 't' },
              ]}
            />
          </div>
          <CampoTexto control={control} name="num_bultos" label="Bultos (opcional)" inputMode="numeric" maxLength={6} />
          <Button type="submit" size="lg" disabled={emitir.isPending || bloqueo !== null || !!sinDireccion}>
            {emitir.isPending && <Loader2Icon className="animate-spin" />}
            Emitir guía
          </Button>
          <p className="text-muted-foreground text-xs">Se envía a SUNAT al emitirla. No mueve stock.</p>
        </CardContent>
      </Card>
    </form>
  )
}

function Cantidad({ control, n, unidad }: { control: Control<Form>; n: number; unidad: string }) {
  const { field, fieldState } = useController({
    control,
    name: `items.${n}.cantidad`,
  })
  return (
    <Field data-invalid={fieldState.invalid} className="w-32 gap-1">
      <div className="flex items-center gap-2">
        <Input {...field} placeholder="0" aria-label="Cantidad" inputMode="decimal" className="text-right tabular-nums" aria-invalid={fieldState.invalid} />
        <span className="text-muted-foreground w-8 text-xs">{unidad}</span>
      </div>
      <FieldError errors={[fieldState.error]} />
    </Field>
  )
}
