import { useState } from "react";
import { Link } from "react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { FileDownIcon, Loader2Icon } from "lucide-react";
import {
  enCursoGuia,
  ESTADOS_GUIA,
  guiasApi,
  guiasKeys,
  MOTIVOS,
  PUBLICO,
  type GuiaDetalle,
} from "./api";
import { abrirEnPestana, guardarArchivo } from "@/features/ventas/api";
import { useSesion } from "@/features/auth/sesion-context";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Skeleton } from "@/components/ui/skeleton";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import { mensajeError } from "@/lib/errors";
import { formatCantidad, formatFecha } from "@/lib/format";

/** Detalle de una guía: mientras espera a SUNAT se vuelve a consultar (el servidor pregunta por el ticket). */
export function GuiaDialog({
  id,
  onCerrar,
}: {
  id: number;
  onCerrar: () => void;
}) {
  const { puede } = useSesion();
  const qc = useQueryClient();
  const [bajando, setBajando] = useState<string | null>(null);
  const q = useQuery({
    queryKey: guiasKeys.detalle(id),
    queryFn: () => guiasApi.ver(id),
    staleTime: 0,
    refetchInterval: ({ state }) =>
      state.data && enCursoGuia(state.data) && state.dataUpdateCount < 40
        ? 4000
        : false,
  });
  const g = q.data;
  const accion = useMutation({
    mutationFn: (que: "reintentar" | "descartar") =>
      que === "reintentar" ? guiasApi.reintentar(id) : guiasApi.descartar(id),
    onSuccess: (_, que) => {
      toast.success(
        que === "reintentar" ? "Guía enviada de nuevo." : "Guía descartada.",
      );
      void qc.invalidateQueries({ queryKey: guiasKeys.todo });
    },
    onError: (e) => toast.error(mensajeError(e)),
  });

  const bajar = async (archivo: "pdf" | "xml" | "cdr") => {
    if (!g) return;
    setBajando(archivo);
    try {
      if (archivo === "pdf")
        await abrirEnPestana(() => guiasApi.archivo(g.id, "pdf"));
      else
        guardarArchivo(
          await guiasApi.archivo(g.id, archivo),
          archivo === "cdr" ? `R-${g.numero}.zip` : `${g.numero}.xml`,
        );
    } catch (e) {
      toast.error(mensajeError(e));
    } finally {
      setBajando(null);
    }
  };

  const estado = g ? ESTADOS_GUIA[g.sunat_estado] : null;
  return (
    <Dialog open onOpenChange={(v) => !v && onCerrar()}>
      <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            {g ? `Guía ${g.numero}` : "Guía de remisión"}
            {estado && (
              <Badge variant={estado.variante} className="gap-1.5">
                {g && enCursoGuia(g) && (
                  <Loader2Icon className="size-3 animate-spin" />
                )}
                {estado.titulo}
              </Badge>
            )}
          </DialogTitle>
          <DialogDescription>
            {g
              ? `${MOTIVOS[g.cod_traslado]} · ${g.destinatario_nombre}`
              : "Cargando…"}
          </DialogDescription>
        </DialogHeader>
        {q.error ? (
          <Alert variant="destructive">
            <AlertDescription>{mensajeError(q.error)}</AlertDescription>
          </Alert>
        ) : !g ? (
          <Skeleton className="h-48" />
        ) : (
          <div className="grid min-w-0 gap-4 text-sm">
            {(g.envio_error || g.sunat_estado === "rechazado") && (
              <Alert variant="destructive">
                <AlertDescription>
                  {g.envio_error ?? g.sunat_mensaje ?? "SUNAT rechazó la guía."}
                </AlertDescription>
              </Alert>
            )}
            {g.sunat_estado === "aceptado" && g.sunat_mensaje && (
              <p className="text-muted-foreground">{g.sunat_mensaje}</p>
            )}

            <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-2">
              <Dato titulo="Traslado">{`${formatFecha(g.fecha_traslado)} · ${g.mod_traslado === PUBLICO ? "Transporte público" : "Transporte privado"}`}</Dato>
              <Dato titulo="Destinatario">{`${g.destinatario_num_doc} · ${g.destinatario_nombre}`}</Dato>
              <Dato titulo="Partida">{`${g.partida_direccion} (${g.partida_ubigeo})`}</Dato>
              <Dato titulo="Llegada">{`${g.llegada_direccion} (${g.llegada_ubigeo})`}</Dato>
              <Dato titulo="Peso">{`${formatCantidad(g.peso_total)} ${g.und_peso_total === "TNE" ? "t" : "kg"}${g.num_bultos ? ` · ${g.num_bultos} bultos` : ""}`}</Dato>
              <Dato
                titulo={
                  g.mod_traslado === PUBLICO ? "Transportista" : "Vehículo"
                }
              >
                {g.mod_traslado === PUBLICO
                  ? `${g.transportista?.num_doc} · ${g.transportista?.razon_social}`
                  : g.vehiculo_m1l
                    ? "Vehículo menor (M1 o L)"
                    : `${[g.vehiculo?.placa, ...(g.vehiculo?.secundarias ?? [])].join(", ")} · ${(g.conductores ?? []).map((c) => `${c.nombres} ${c.apellidos}`).join(", ")}`}
              </Dato>
              {g.comprobante && (
                <Dato titulo="Venta">
                  {puede("ventas.ver") ? (
                    <Link
                      to={`/ventas/comprobantes?ver=${g.comprobante.id}`}
                      className="underline-offset-4 hover:underline"
                    >
                      {g.comprobante.numero}
                    </Link>
                  ) : (
                    g.comprobante.numero
                  )}
                </Dato>
              )}
              {g.usuario && (
                <Dato titulo="Emitida por">{`${g.usuario.name} · ${formatFecha(g.fecha_emision)}`}</Dato>
              )}
            </dl>

            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Producto</TableHead>
                  <TableHead className="text-right">Cantidad</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {g.items.map((i) => (
                  <TableRow key={i.id}>
                    <TableCell className="whitespace-normal">
                      {i.descripcion}
                      <span className="text-muted-foreground block font-mono text-xs">
                        {i.codigo}
                      </span>
                    </TableCell>
                    <TableCell className="text-right tabular-nums">{`${formatCantidad(i.cantidad)} ${i.unidad}`}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>

            <Acciones
              g={g}
              bajando={bajando}
              bajar={bajar}
              accion={accion.mutate}
              ocupado={accion.isPending}
            />
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}

function Dato({
  titulo,
  children,
}: {
  titulo: string;
  children: React.ReactNode;
}) {
  return (
    <div className="grid min-w-0 gap-0.5">
      <dt className="text-muted-foreground text-xs">{titulo}</dt>
      <dd className="break-words">{children}</dd>
    </div>
  );
}

function Acciones({
  g,
  bajando,
  bajar,
  accion,
  ocupado,
}: {
  g: GuiaDetalle;
  bajando: string | null;
  bajar: (a: "pdf" | "xml" | "cdr") => void;
  accion: (a: "reintentar" | "descartar") => void;
  ocupado: boolean;
}) {
  const { puede } = useSesion();
  const sinEnviar =
    g.api_id === null &&
    (g.sunat_estado === "error" || g.sunat_estado === "por_enviar");
  const descartable =
    (sinEnviar && g.enviado_at === null) || g.sunat_estado === "rechazado";
  return (
    <div className="flex flex-wrap justify-end gap-2">
      {puede("guias.anular") && descartable && (
        <Button
          variant="outline"
          size="sm"
          disabled={ocupado}
          onClick={() => accion("descartar")}
        >
          Descartar
        </Button>
      )}
      {puede("guias.crear") && sinEnviar && (
        <Button
          variant="outline"
          size="sm"
          disabled={ocupado}
          onClick={() => accion("reintentar")}
        >
          Reintentar envío
        </Button>
      )}
      {g.api_id !== null && (
        <>
          {g.sunat_estado === "aceptado" && (
            <>
              <Button
                variant="ghost"
                size="sm"
                disabled={bajando !== null}
                onClick={() => bajar("xml")}
              >
                XML
              </Button>
              <Button
                variant="ghost"
                size="sm"
                disabled={bajando !== null}
                onClick={() => bajar("cdr")}
              >
                CDR
              </Button>
            </>
          )}
          <Button
            size="sm"
            disabled={bajando !== null}
            onClick={() => bajar("pdf")}
          >
            {bajando === "pdf" ? (
              <Loader2Icon className="animate-spin" />
            ) : (
              <FileDownIcon />
            )}
            PDF
          </Button>
        </>
      )}
    </div>
  );
}
