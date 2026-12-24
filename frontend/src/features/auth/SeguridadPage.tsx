import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CopyIcon, Loader2Icon, ShieldCheckIcon } from 'lucide-react'
import { toast } from 'sonner'
import { dosPasosApi } from './api'
import { PageHeader } from '@/components/shared/PageHeader'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldDescription, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { mensajeError } from '@/lib/errors'

const CLAVE = ['dos-pasos'] as const

type Accion = 'activar' | 'codigos' | 'desactivar'

export function SeguridadPage() {
  const qc = useQueryClient()
  const { data, isPending, error } = useQuery({ queryKey: CLAVE, queryFn: dosPasosApi.estado })
  const [accion, setAccion] = useState<Accion | null>(null)
  const [qr, setQr] = useState<{ qr: string; secreto: string } | null>(null)
  const [codigos, setCodigos] = useState<string[] | null>(null)

  // La sesión dice si hay dos pasos: el panel de plataforma lo exige.
  const refrescar = () => Promise.all([qc.invalidateQueries({ queryKey: CLAVE }), qc.invalidateQueries({ queryKey: ['sesion'] })])

  return (
    <div className="grid max-w-2xl gap-6">
      <PageHeader titulo="Verificación en dos pasos" descripcion="Además de la contraseña, al iniciar sesión se pide un código de su teléfono." />
      {isPending ? (
        <Skeleton className="h-40" />
      ) : error ? (
        <Alert variant="destructive">
          <AlertDescription>{mensajeError(error)}</AlertDescription>
        </Alert>
      ) : (
        <Card>
          <CardHeader>
            <CardTitle className="flex items-center gap-2">
              <ShieldCheckIcon className="size-5" />
              Estado
              {data.activo ? <Badge>Activa</Badge> : <Badge variant="outline">Desactivada</Badge>}
            </CardTitle>
            <CardDescription>
              {data.activo
                ? `Le quedan ${data.codigos_restantes} códigos de recuperación sin usar.`
                : 'Use una aplicación como Google Authenticator o Microsoft Authenticator. Recomendada para administradores.'}
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-wrap gap-2">
            {data.activo ? (
              <>
                <Button variant="outline" onClick={() => setAccion('codigos')}>
                  Nuevos códigos de recuperación
                </Button>
                <Button variant="destructive" onClick={() => setAccion('desactivar')}>
                  Desactivar
                </Button>
              </>
            ) : (
              <Button onClick={() => setAccion('activar')}>Activar</Button>
            )}
          </CardContent>
        </Card>
      )}

      {accion && (
        <ContrasenaDialog
          accion={accion}
          onCerrar={() => setAccion(null)}
          onListo={async (password, codigo) => {
            if (accion === 'activar') setQr(await dosPasosApi.activar(password))
            else if (accion === 'codigos') setCodigos(await dosPasosApi.codigos(password, codigo))
            else {
              await dosPasosApi.desactivar(password, codigo)
              toast.success('Verificación en dos pasos desactivada.')
              refrescar()
            }
            setAccion(null)
          }}
        />
      )}
      {qr && (
        <ConfirmarDialog
          qr={qr}
          onCerrar={() => setQr(null)}
          onListo={(c) => {
            setQr(null)
            setCodigos(c)
            refrescar()
          }}
        />
      )}
      {codigos && (
        <CodigosDialog
          codigos={codigos}
          onCerrar={() => {
            setCodigos(null)
            refrescar()
          }}
        />
      )}
    </div>
  )
}

const TITULOS: Record<Accion, string> = { activar: 'Activar', codigos: 'Nuevos códigos de recuperación', desactivar: 'Desactivar' }

/** Las acciones sobre la verificación en dos pasos piden la contraseña actual. */
function ContrasenaDialog({
  accion,
  onCerrar,
  onListo,
}: {
  accion: Accion
  onCerrar: () => void
  onListo: (password: string, codigo: string) => Promise<void>
}) {
  const [password, setPassword] = useState('')
  const [codigo, setCodigo] = useState('')
  // Quitar o renovar la protección pide también el código: con la sesión y la contraseña robadas no basta.
  const pideCodigo = accion !== 'activar'
  const m = useMutation({ mutationFn: () => onListo(password, codigo.trim()), onError: (e) => toast.error(mensajeError(e)) })
  return (
    <Dialog open onOpenChange={(o) => !o && onCerrar()}>
      <DialogContent className="sm:max-w-sm">
        <DialogHeader>
          <DialogTitle>{TITULOS[accion]}</DialogTitle>
          <DialogDescription>
            {accion === 'codigos' ? 'Los códigos anteriores dejarán de servir. ' : accion === 'desactivar' ? 'Bastará la contraseña para entrar. ' : ''}Confirme
            con su contraseña{pideCodigo ? ' y el código de su aplicación' : ''}.
          </DialogDescription>
        </DialogHeader>
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault()
            m.mutate()
          }}
        >
          <Field>
            <FieldLabel htmlFor="password-dos-pasos">Contraseña</FieldLabel>
            <Input
              placeholder="Su contraseña actual"
              id="password-dos-pasos"
              type="password"
              autoComplete="current-password"
              autoFocus
              value={password}
              onChange={(e) => setPassword(e.target.value)}
            />
          </Field>
          {pideCodigo && (
            <Field>
              <FieldLabel htmlFor="codigo-dos-pasos">Código de su aplicación</FieldLabel>
              <Input
                placeholder="6 dígitos o un código de recuperación"
                id="codigo-dos-pasos"
                autoComplete="one-time-code"
                inputMode="text"
                value={codigo}
                onChange={(e) => setCodigo(e.target.value)}
              />
            </Field>
          )}
          <DialogFooter>
            <Button
              type="submit"
              variant={accion === 'desactivar' ? 'destructive' : 'default'}
              disabled={m.isPending || password === '' || (pideCodigo && codigo.trim() === '')}
            >
              {m.isPending && <Loader2Icon className="animate-spin" />}
              Continuar
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

function ConfirmarDialog({ qr, onCerrar, onListo }: { qr: { qr: string; secreto: string }; onCerrar: () => void; onListo: (codigos: string[]) => void }) {
  const [codigo, setCodigo] = useState('')
  const m = useMutation({
    mutationFn: () => dosPasosApi.confirmar(codigo.replace(/\s/g, '')),
    onSuccess: onListo,
    onError: (e) => toast.error(mensajeError(e)),
  })
  return (
    <Dialog open onOpenChange={(o) => !o && onCerrar()}>
      <DialogContent className="sm:max-w-sm">
        <DialogHeader>
          <DialogTitle>Escanee el código QR</DialogTitle>
          <DialogDescription>Con su aplicación de autenticación. Luego ingrese el código de 6 dígitos que muestra.</DialogDescription>
        </DialogHeader>
        <img
          src={`data:image/svg+xml;base64,${btoa(qr.qr)}`}
          alt="Código QR para la aplicación de autenticación"
          className="mx-auto size-48 rounded-md bg-white p-2"
        />
        <p className="text-muted-foreground text-center text-xs">
          ¿No puede escanear? Ingrese esta clave: <span className="text-foreground font-mono break-all">{qr.secreto}</span>
        </p>
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault()
            m.mutate()
          }}
        >
          <Field>
            <FieldLabel htmlFor="confirmar-dos-pasos">Código</FieldLabel>
            <Input
              placeholder="123456"
              id="confirmar-dos-pasos"
              inputMode="numeric"
              autoComplete="one-time-code"
              maxLength={7}
              autoFocus
              value={codigo}
              onChange={(e) => setCodigo(e.target.value)}
            />
            <FieldDescription>Hasta confirmar, el inicio de sesión no cambia.</FieldDescription>
          </Field>
          <Button type="submit" disabled={m.isPending || codigo.trim() === ''}>
            {m.isPending && <Loader2Icon className="animate-spin" />}
            Confirmar y activar
          </Button>
        </form>
      </DialogContent>
    </Dialog>
  )
}

function CodigosDialog({ codigos, onCerrar }: { codigos: string[]; onCerrar: () => void }) {
  const copiar = async () => {
    await navigator.clipboard.writeText(codigos.join('\n'))
    toast.success('Códigos copiados.')
  }
  return (
    <Dialog open onOpenChange={(o) => !o && onCerrar()}>
      <DialogContent className="sm:max-w-sm" onInteractOutside={(e) => e.preventDefault()}>
        <DialogHeader>
          <DialogTitle>Códigos de recuperación</DialogTitle>
          <DialogDescription>
            Guárdelos en un lugar seguro. Sirven para entrar si pierde el teléfono; cada uno, una vez. No se volverán a mostrar.
          </DialogDescription>
        </DialogHeader>
        <ul className="bg-muted grid grid-cols-2 gap-x-4 gap-y-1 rounded-md p-3 font-mono text-sm">
          {codigos.map((c) => (
            <li key={c}>{c}</li>
          ))}
        </ul>
        <DialogFooter>
          <Button variant="outline" onClick={copiar}>
            <CopyIcon />
            Copiar
          </Button>
          <Button onClick={onCerrar}>Ya los guardé</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
