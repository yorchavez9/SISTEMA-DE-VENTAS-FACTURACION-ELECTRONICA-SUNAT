import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { DownloadIcon, FileSpreadsheetIcon, Loader2Icon } from 'lucide-react'
import { http } from '@/lib/http'
import { mensajeError } from '@/lib/errors'
import { useSesion } from '@/features/auth/sesion-context'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldDescription, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'

type Recurso = 'productos' | 'terceros' | 'stock'

interface Resultado {
  creados: number
  actualizados: number
  omitidos: number
  aplicado: boolean
  total_errores: number
  errores: { fila: number; mensajes: string[] }[]
  columnas_ignoradas: string[]
}

const importaciones = {
  enviar: async (recurso: Recurso, archivo: File, simular: boolean, actualizar: boolean) => {
    const fd = new FormData()
    fd.append('archivo', archivo)
    fd.append('simular', simular ? '1' : '0')
    fd.append('actualizar', actualizar ? '1' : '0')
    return (await http.post<{ data: Resultado }>(`/importaciones/${recurso}`, fd)).data.data
  },
  plantilla: async (recurso: Recurso) => (await http.get<Blob>(`/importaciones/${recurso}/plantilla`, { responseType: 'blob' })).data,
}

/** Botón y diálogo de importación. Se muestra solo si el usuario puede crear registros del módulo. */
export function BotonImportar({ recurso, titulo, queryKey }: { recurso: Recurso; titulo: string; queryKey: readonly unknown[] }) {
  const { puede } = useSesion()
  const [abierto, setAbierto] = useState(false)
  if (!puede(recurso === 'stock' ? 'inventario.ajustar' : `${recurso}.crear`)) return null

  return (
    <>
      <Button variant="outline" onClick={() => setAbierto(true)}>
        <FileSpreadsheetIcon />
        Importar Excel
      </Button>
      {abierto && <ImportarDialog recurso={recurso} titulo={titulo} queryKey={queryKey} onCerrar={() => setAbierto(false)} />}
    </>
  )
}

function ImportarDialog({
  recurso,
  titulo,
  queryKey,
  onCerrar,
}: {
  recurso: Recurso
  titulo: string
  queryKey: readonly unknown[]
  onCerrar: () => void
}) {
  const { puede } = useSesion()
  const queryClient = useQueryClient()
  const [archivo, setArchivo] = useState<File | null>(null)
  const [actualizar, setActualizar] = useState(false)

  const plantilla = useMutation({
    mutationFn: () => importaciones.plantilla(recurso),
    onSuccess: (blob) => {
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = `plantilla-${recurso}.xlsx`
      a.click()
      setTimeout(() => URL.revokeObjectURL(url), 1000)
    },
    onError: () => toast.error('No se pudo descargar la plantilla.'),
  })
  const revision = useMutation({ mutationFn: (f: File) => importaciones.enviar(recurso, f, true, actualizar) })
  const importar = useMutation({
    mutationFn: (f: File) => importaciones.enviar(recurso, f, false, actualizar),
    onSuccess: async (r) => {
      if (!r.aplicado) return // los datos cambiaron desde la revisión: se muestran los errores
      await queryClient.invalidateQueries({ queryKey })
      toast.success(`Importación terminada: ${r.creados} nuevos y ${r.actualizados} actualizados.`)
      onCerrar()
    },
  })

  const ocupado = revision.isPending || importar.isPending
  const error = importar.error ?? revision.error
  const r = importar.data ?? revision.data
  const cambios = r ? r.creados + r.actualizados : 0
  // Cualquier cambio obliga a revisar de nuevo.
  const reiniciar = () => {
    revision.reset()
    importar.reset()
  }

  return (
    <Dialog open onOpenChange={(v) => !v && !ocupado && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>{titulo}</DialogTitle>
          <DialogDescription>Use la plantilla: la hoja «Instrucciones» explica cada columna. Máximo 1000 filas.</DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">
          <Button variant="secondary" className="justify-self-start" onClick={() => plantilla.mutate()} disabled={plantilla.isPending}>
            {plantilla.isPending ? <Loader2Icon className="animate-spin" /> : <DownloadIcon />}
            Descargar plantilla
          </Button>
          <Field>
            <FieldLabel htmlFor="archivo-importar">Archivo Excel (.xlsx)</FieldLabel>
            <Input
              id="archivo-importar"
              type="file"
              accept=".xlsx"
              disabled={ocupado}
              onChange={(e) => {
                setArchivo(e.target.files?.[0] ?? null)
                reiniciar()
              }}
            />
            <FieldDescription>Si corrige el archivo en Excel, guárdelo y vuelva a seleccionarlo.</FieldDescription>
          </Field>
          {recurso !== 'stock' && puede(`${recurso}.editar`) && (
            <Field orientation="horizontal">
              <Checkbox
                id="actualizar-existentes"
                checked={actualizar}
                disabled={ocupado}
                onCheckedChange={(v) => {
                  setActualizar(v === true)
                  reiniciar()
                }}
              />
              <FieldLabel htmlFor="actualizar-existentes" className="font-normal">
                Actualizar los que ya existen (las celdas vacías no cambian nada)
              </FieldLabel>
            </Field>
          )}

          {error && (
            <Alert variant="destructive">
              <AlertDescription>{mensajeError(error, 'No se pudo leer el archivo. Selecciónelo de nuevo.')}</AlertDescription>
            </Alert>
          )}
          {!error && r && (
            <>
              <Alert variant={r.total_errores > 0 ? 'destructive' : 'default'}>
                <AlertTitle>
                  {r.total_errores > 0 ? `${r.total_errores} fila(s) con errores. No se importó nada.` : cambios > 0 ? 'Archivo correcto' : 'No hay nada que importar'}
                </AlertTitle>
                <AlertDescription>
                  {r.creados} nuevos · {r.actualizados} por actualizar · {r.omitidos} ya existen y se omiten
                  {r.columnas_ignoradas.length > 0 && <span className="block">Columnas ignoradas: {r.columnas_ignoradas.join(', ')}</span>}
                </AlertDescription>
              </Alert>
              {r.errores.length > 0 && (
                <div className="max-h-60 overflow-y-auto rounded-lg border">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead className="w-16">Fila</TableHead>
                        <TableHead>Qué corregir</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {r.errores.map((e) => (
                        <TableRow key={e.fila}>
                          <TableCell className="align-top tabular-nums">{e.fila}</TableCell>
                          <TableCell className="whitespace-normal">{e.mensajes.join(' ')}</TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              )}
            </>
          )}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onCerrar} disabled={ocupado}>
            Cancelar
          </Button>
          {!error && r && r.total_errores === 0 && cambios > 0 ? (
            <Button onClick={() => archivo && importar.mutate(archivo)} disabled={ocupado}>
              {importar.isPending && <Loader2Icon className="animate-spin" />}
              Importar {cambios}
            </Button>
          ) : (
            <Button
              onClick={() => {
                if (!archivo) return
                importar.reset()
                revision.mutate(archivo)
              }}
              disabled={!archivo || ocupado}
            >
              {revision.isPending && <Loader2Icon className="animate-spin" />}
              Revisar archivo
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
