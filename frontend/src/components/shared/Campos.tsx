import type { ComponentProps } from 'react'
import { Controller, type Control, type FieldPath, type FieldValues } from 'react-hook-form'
import { Checkbox } from '@/components/ui/checkbox'
import { Field, FieldContent, FieldDescription, FieldError, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'

interface Base<T extends FieldValues> {
  control: Control<T>
  name: FieldPath<T>
  label: string
  descripcion?: string
  className?: string
}

export interface Opcion {
  value: string
  label: string
}

export function CampoTexto<T extends FieldValues>({
  control,
  name,
  label,
  descripcion,
  className,
  ...input
}: Base<T> & Omit<ComponentProps<typeof Input>, 'name' | 'value' | 'onChange' | 'className'>) {
  return (
    <Controller
      control={control}
      name={name}
      render={({ field, fieldState }) => (
        <Field data-invalid={fieldState.invalid} className={className}>
          <FieldLabel htmlFor={name}>{label}</FieldLabel>
          <Input {...input} {...field} id={name} value={field.value ?? ''} aria-invalid={fieldState.invalid} />
          {descripcion && <FieldDescription>{descripcion}</FieldDescription>}
          <FieldError errors={[fieldState.error]} />
        </Field>
      )}
    />
  )
}

/** El valor del formulario es siempre string. */
export function CampoSelect<T extends FieldValues>({
  control,
  name,
  label,
  descripcion,
  className,
  opciones,
  disabled,
  alCambiar,
}: Base<T> & { opciones: Opcion[]; disabled?: boolean; alCambiar?: (valor: string) => void }) {
  return (
    <Controller
      control={control}
      name={name}
      render={({ field, fieldState }) => (
        <Field data-invalid={fieldState.invalid} className={className}>
          <FieldLabel htmlFor={name}>{label}</FieldLabel>
          <Select value={field.value ?? ''} onValueChange={(v) => {
              field.onChange(v)
              alCambiar?.(v)
            }}
            disabled={disabled}>
            <SelectTrigger id={name} className="w-full" aria-invalid={fieldState.invalid}>
              <SelectValue placeholder="Seleccione" />
            </SelectTrigger>
            <SelectContent>
              {opciones.map((o) => (
                <SelectItem key={o.value} value={o.value}>
                  {o.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          {descripcion && <FieldDescription>{descripcion}</FieldDescription>}
          <FieldError errors={[fieldState.error]} />
        </Field>
      )}
    />
  )
}

export function CampoCheck<T extends FieldValues>({ control, name, label, descripcion, className }: Base<T>) {
  return (
    <Controller
      control={control}
      name={name}
      render={({ field, fieldState }) => (
        <Field orientation="horizontal" data-invalid={fieldState.invalid} className={className}>
          <Checkbox id={name} checked={!!field.value} onCheckedChange={(v) => field.onChange(v === true)} />
          <FieldContent>
            <FieldLabel htmlFor={name} className="font-normal">
              {label}
            </FieldLabel>
            {descripcion && <FieldDescription>{descripcion}</FieldDescription>}
            <FieldError errors={[fieldState.error]} />
          </FieldContent>
        </Field>
      )}
    />
  )
}

/** Archivo único; el valor del formulario es File | undefined. */
export function CampoArchivo<T extends FieldValues>({ control, name, label, descripcion, className, accept }: Base<T> & { accept: string }) {
  return (
    <Controller
      control={control}
      name={name}
      render={({ field: { onChange, onBlur, ref }, fieldState }) => (
        <Field data-invalid={fieldState.invalid} className={className}>
          <FieldLabel htmlFor={name}>{label}</FieldLabel>
          <Input id={name} type="file" accept={accept} ref={ref} onBlur={onBlur} onChange={(e) => onChange(e.target.files?.[0])} />
          {descripcion && <FieldDescription>{descripcion}</FieldDescription>}
          <FieldError errors={[fieldState.error]} />
        </Field>
      )}
    />
  )
}
