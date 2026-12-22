import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Controller, type Control, type FieldPath, type FieldValues } from 'react-hook-form'
import { Field, FieldDescription, FieldError, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { http } from '@/lib/http'

interface Lugar {
  id: string
  nombre: string
}

/** Nombres del lugar elegido, para formularios que también los guardan. */
export interface NombresUbigeo {
  departamento: string
  provincia: string
  distrito: string
}

const lista = async (ruta: string) => (await http.get<{ data: Lugar[] }>(`/catalogos/ubigeo/${ruta}`)).data.data
// El catálogo casi no cambia y el servidor lo guarda 30 días.
const opcionesQuery = { staleTime: Infinity, gcTime: 60 * 60 * 1000, retry: false } as const

/**
 * Ubigeo INEI con tres listas (departamento, provincia, distrito) del catálogo de la API de facturación.
 * El valor del formulario es el código de 6 dígitos del distrito. Si el catálogo no responde (por ejemplo, la
 * API aún no está conectada), el código se escribe a mano.
 */
export function CampoUbigeo<T extends FieldValues>({
  control,
  name,
  label = 'Ubigeo',
  descripcion,
  className,
  disabled,
  alElegir,
}: {
  control: Control<T>
  name: FieldPath<T>
  label?: string
  descripcion?: string
  className?: string
  disabled?: boolean
  alElegir?: (n: NombresUbigeo) => void
}) {
  return (
    <Controller
      control={control}
      name={name}
      render={({ field, fieldState }) => (
        <Field data-invalid={fieldState.invalid} className={className}>
          <FieldLabel htmlFor={`${name}-departamento`}>{label}</FieldLabel>
          <Listas
            id={name}
            valor={(field.value as string | null) ?? ''}
            invalido={fieldState.invalid}
            disabled={disabled}
            onChange={(v, n) => {
              field.onChange(v)
              if (n) alElegir?.(n)
            }}
          />
          {descripcion && <FieldDescription>{descripcion}</FieldDescription>}
          <FieldError errors={[fieldState.error]} />
        </Field>
      )}
    />
  )
}

function Listas(p: { id: string; valor: string; invalido: boolean; disabled?: boolean; onChange: (v: string, n?: NombresUbigeo) => void }) {
  const completo = /^\d{6}$/.test(p.valor)
  // Departamento y provincia salen del propio código; mientras no hay distrito se guardan aquí.
  const [region, setRegion] = useState(completo ? p.valor.slice(0, 2) : '')
  const [provincia, setProvincia] = useState(completo ? p.valor.slice(0, 4) : '')
  const regionActual = completo ? p.valor.slice(0, 2) : region
  const provinciaActual = completo ? p.valor.slice(0, 4) : provincia

  const regiones = useQuery({ queryKey: ['ubigeo', 'regiones'], queryFn: () => lista('regiones'), ...opcionesQuery })
  const provincias = useQuery({
    queryKey: ['ubigeo', 'provincias', regionActual],
    queryFn: () => lista(`regiones/${regionActual}/provincias`),
    enabled: regionActual !== '',
    ...opcionesQuery,
  })
  const distritos = useQuery({
    queryKey: ['ubigeo', 'distritos', provinciaActual],
    queryFn: () => lista(`provincias/${provinciaActual}/distritos`),
    enabled: provinciaActual !== '',
    ...opcionesQuery,
  })

  if (regiones.isError || provincias.isError || distritos.isError) {
    return (
      <Input
        id={`${p.id}-departamento`}
        inputMode="numeric"
        maxLength={6}
        placeholder="150101"
        value={p.valor}
        disabled={p.disabled}
        aria-invalid={p.invalido}
        onChange={(e) => p.onChange(e.target.value.trim())}
      />
    )
  }

  const nombre = (xs: Lugar[] | undefined, id: string) => xs?.find((x) => x.id === id)?.nombre ?? ''
  return (
    <div className="grid gap-2 sm:grid-cols-3">
      <Lista
        id={`${p.id}-departamento`}
        etiqueta="Departamento"
        opciones={regiones.data}
        valor={regionActual}
        cargando={regiones.isPending}
        invalido={p.invalido}
        disabled={p.disabled}
        onChange={(v) => {
          setRegion(v)
          setProvincia('')
          p.onChange('')
        }}
      />
      <Lista
        id={`${p.id}-provincia`}
        etiqueta="Provincia"
        opciones={provincias.data}
        valor={provinciaActual}
        cargando={regionActual !== '' && provincias.isPending}
        invalido={p.invalido}
        disabled={p.disabled || regionActual === ''}
        onChange={(v) => {
          setRegion(regionActual)
          setProvincia(v)
          p.onChange('')
        }}
      />
      <Lista
        id={`${p.id}-distrito`}
        etiqueta="Distrito"
        opciones={distritos.data}
        valor={completo ? p.valor : ''}
        cargando={provinciaActual !== '' && distritos.isPending}
        invalido={p.invalido}
        disabled={p.disabled || provinciaActual === ''}
        onChange={(v) =>
          p.onChange(v, {
            departamento: nombre(regiones.data, regionActual),
            provincia: nombre(provincias.data, provinciaActual),
            distrito: nombre(distritos.data, v),
          })
        }
      />
    </div>
  )
}

function Lista(p: {
  id: string
  etiqueta: string
  opciones: Lugar[] | undefined
  valor: string
  cargando: boolean
  invalido: boolean
  disabled?: boolean
  onChange: (v: string) => void
}) {
  // Mientras cargan, el valor guardado se muestra con su código para no dejar la lista vacía.
  const opciones = p.opciones ?? (p.valor ? [{ id: p.valor, nombre: p.valor }] : [])
  return (
    <Select value={p.valor} onValueChange={p.onChange} disabled={p.disabled || p.cargando}>
      <SelectTrigger id={p.id} className="w-full" aria-label={p.etiqueta} aria-invalid={p.invalido}>
        <SelectValue placeholder={p.cargando ? 'Cargando…' : p.etiqueta} />
      </SelectTrigger>
      <SelectContent>
        {opciones.map((o) => (
          <SelectItem key={o.id} value={o.id}>
            {o.nombre}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  )
}
