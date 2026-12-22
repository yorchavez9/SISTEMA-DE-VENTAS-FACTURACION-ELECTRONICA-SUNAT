import { useState, type ComponentProps, type ReactNode } from 'react'
import { EyeIcon, EyeOffIcon } from 'lucide-react'
import { Controller, type Control, type FieldPath, type FieldValues } from 'react-hook-form'
import { Checkbox } from '@/components/ui/checkbox'
import { Field, FieldContent, FieldDescription, FieldError, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group'
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group'
import { Switch } from '@/components/ui/switch'
import { cn } from '@/lib/utils'
import { placeholderPara } from '@/lib/placeholder'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'

interface Base<T extends FieldValues> {
  control: Control<T>
  name: FieldPath<T>
  label: string
  descripcion?: ReactNode
  className?: string
}

export interface Opcion {
  value: string
  label: string
}

/**
 * Campo de texto. Sin placeholder explícito usa uno por defecto según la etiqueta; con `icono` lo muestra al inicio,
 * y una contraseña tiene botón para verla mientras se escribe.
 */
export function CampoTexto<T extends FieldValues>({
  control,
  name,
  label,
  descripcion,
  className,
  icono,
  extra,
  ...input
}: Base<T> & { icono?: ReactNode; /** Junto a la etiqueta, a la derecha (p. ej. un enlace). */ extra?: ReactNode } & Omit<
    ComponentProps<typeof Input>,
    'name' | 'value' | 'onChange' | 'className'
  >) {
  const [visible, setVisible] = useState(false)
  const clave = input.type === 'password'
  const placeholder = input.placeholder ?? placeholderPara(label, input.type, input.inputMode)
  return (
    <Controller
      control={control}
      name={name}
      render={({ field, fieldState }) => (
        <Field data-invalid={fieldState.invalid} className={className}>
          {extra ? (
            <div className="flex items-center justify-between gap-2">
              <FieldLabel htmlFor={name}>{label}</FieldLabel>
              {extra}
            </div>
          ) : (
            <FieldLabel htmlFor={name}>{label}</FieldLabel>
          )}
          {icono || clave ? (
            <InputGroup>
              {icono && <InputGroupAddon>{icono}</InputGroupAddon>}
              <InputGroupInput
                {...input}
                {...field}
                id={name}
                type={clave && visible ? 'text' : input.type}
                placeholder={placeholder}
                value={field.value ?? ''}
                aria-invalid={fieldState.invalid}
              />
              {clave && (
                <InputGroupAddon align="inline-end">
                  <InputGroupButton
                    size="icon-xs"
                    aria-label={visible ? 'Ocultar contraseña' : 'Mostrar contraseña'}
                    aria-pressed={visible}
                    onClick={() => setVisible((v) => !v)}
                  >
                    {visible ? <EyeOffIcon /> : <EyeIcon />}
                  </InputGroupButton>
                </InputGroupAddon>
              )}
            </InputGroup>
          ) : (
            <Input {...input} {...field} id={name} placeholder={placeholder} value={field.value ?? ''} aria-invalid={fieldState.invalid} />
          )}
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
          <Select
            value={field.value ?? ''}
            onValueChange={(v) => {
              field.onChange(v)
              alCambiar?.(v)
            }}
            disabled={disabled}
          >
            <SelectTrigger id={name} className="w-full" aria-invalid={fieldState.invalid}>
              <SelectValue placeholder="Seleccione una opción" />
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

/** Activación: etiqueta y explicación a la izquierda, interruptor a la derecha. Toda la fila es clicable. */
export function CampoSwitch<T extends FieldValues>({ control, name, label, descripcion, className, disabled }: Base<T> & { disabled?: boolean }) {
  return (
    <Controller
      control={control}
      name={name}
      render={({ field, fieldState }) => (
        <Field orientation="horizontal" data-invalid={fieldState.invalid} className={cn('items-center justify-between gap-6', className)}>
          <FieldContent>
            <FieldLabel htmlFor={name}>{label}</FieldLabel>
            {descripcion && <FieldDescription>{descripcion}</FieldDescription>}
            <FieldError errors={[fieldState.error]} />
          </FieldContent>
          <Switch
            id={name}
            checked={!!field.value}
            onCheckedChange={field.onChange}
            onBlur={field.onBlur}
            disabled={disabled}
            aria-invalid={fieldState.invalid}
          />
        </Field>
      )}
    />
  )
}

/** Contraseñas, claves y tokens: ocultos por defecto, con botón para verlos mientras se escriben. */
export function CampoSecreto<T extends FieldValues>({ control, name, label, descripcion, className, placeholder }: Base<T> & { placeholder?: string }) {
  const [visible, setVisible] = useState(false)
  return (
    <Controller
      control={control}
      name={name}
      render={({ field, fieldState }) => (
        <Field data-invalid={fieldState.invalid} className={className}>
          <FieldLabel htmlFor={name}>{label}</FieldLabel>
          <InputGroup>
            <InputGroupInput
              {...field}
              id={name}
              value={field.value ?? ''}
              type={visible ? 'text' : 'password'}
              autoComplete="new-password"
              spellCheck={false}
              placeholder={placeholder ?? '••••••••'}
              aria-invalid={fieldState.invalid}
            />
            <InputGroupAddon align="inline-end">
              <InputGroupButton size="icon-xs" aria-label={visible ? 'Ocultar' : 'Mostrar'} aria-pressed={visible} onClick={() => setVisible((v) => !v)}>
                {visible ? <EyeOffIcon /> : <EyeIcon />}
              </InputGroupButton>
            </InputGroupAddon>
          </InputGroup>
          {descripcion && <FieldDescription>{descripcion}</FieldDescription>}
          <FieldError errors={[fieldState.error]} />
        </Field>
      )}
    />
  )
}

export interface OpcionDescrita extends Opcion {
  descripcion?: string
}

/** Elección entre pocas alternativas, cada una con su explicación. Más clara que un select cuando el usuario debe entender la diferencia. */
export function CampoOpciones<T extends FieldValues>({
  control,
  name,
  label,
  descripcion,
  className,
  opciones,
  disabled,
  alElegir,
}: Base<T> & { opciones: OpcionDescrita[]; disabled?: boolean; alElegir?: (valor: string) => boolean | void }) {
  return (
    <Controller
      control={control}
      name={name}
      render={({ field, fieldState }) => (
        <Field data-invalid={fieldState.invalid} className={className}>
          <FieldLabel id={`${name}-label`}>{label}</FieldLabel>
          {descripcion && <FieldDescription>{descripcion}</FieldDescription>}
          <RadioGroup
            aria-labelledby={`${name}-label`}
            value={field.value ?? ''}
            disabled={disabled}
            onValueChange={(v) => {
              // alElegir puede devolver false para pedir confirmación antes de aplicar el cambio.
              if (alElegir?.(v) === false) return
              field.onChange(v)
            }}
            className="grid gap-2 sm:grid-cols-2"
          >
            {opciones.map((o) => (
              <label
                key={o.value}
                className={cn(
                  'panel flex cursor-pointer items-start gap-3 rounded-lg p-3.5 transition-colors',
                  field.value === o.value ? 'bg-primary/8 text-foreground' : 'hover:bg-accent',
                  disabled && 'cursor-not-allowed opacity-60',
                )}
              >
                <RadioGroupItem value={o.value} className="mt-0.5" />
                <span className="grid gap-0.5">
                  <span className="text-sm font-medium">{o.label}</span>
                  {o.descripcion && <span className="text-muted-foreground text-xs leading-relaxed">{o.descripcion}</span>}
                </span>
              </label>
            ))}
          </RadioGroup>
          <FieldError errors={[fieldState.error]} />
        </Field>
      )}
    />
  )
}
