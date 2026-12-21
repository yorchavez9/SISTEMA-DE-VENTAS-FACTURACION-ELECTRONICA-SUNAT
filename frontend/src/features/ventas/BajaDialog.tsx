import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { ventasApi, ventasKeys, type Comprobante } from './api'
import { CampoTexto } from '@/components/shared/Campos'
import { FormDialog } from '@/components/shared/FormDialog'

const schema = z.object({ motivo: z.string().trim().min(3, 'Explique el motivo.').max(100) })

export function BajaDialog({ c, onCerrar }: { c: Comprobante; onCerrar: () => void }) {
  const form = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema), defaultValues: { motivo: '' } })
  return (
    <FormDialog
      form={form}
      queryKey={ventasKeys.todo}
      titulo={`Dar de baja ${c.numero}`}
      descripcion="Se pedirá a SUNAT que lo anule y no se puede deshacer. El stock vuelve cuando SUNAT acepte la baja; después podrá registrar la devolución del dinero."
      onCerrar={onCerrar}
      guardar={(v) => ventasApi.baja(c.id, v.motivo)}
    >
      <CampoTexto control={form.control} name="motivo" label="Motivo (se envía a SUNAT)" maxLength={100} autoFocus className="sm:col-span-2" />
    </FormDialog>
  )
}
