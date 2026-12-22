import { useState } from "react";
import { Link, useSearchParams } from "react-router";
import { PlusIcon } from "lucide-react";
import {
  ESTADOS_GUIA,
  guiasApi,
  guiasKeys,
  MOTIVOS,
  type EstadoGuia,
  type Guia,
} from "./api";
import { GuiaDialog } from "./GuiaDialog";
import { useSesion } from "@/features/auth/sesion-context";
import { DataTable, type DataTableColumn } from "@/components/shared/DataTable";
import { PageHeader } from "@/components/shared/PageHeader";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { formatFecha } from "@/lib/format";

export function GuiasPage() {
  const { puede } = useSesion();
  const [params, setParams] = useSearchParams();
  const ver = Number(params.get("ver")) || null;
  const [estado, setEstado] = useState("todos");

  const columnas: DataTableColumn<Guia>[] = [
    {
      header: "Guía",
      cell: ({ row: { original: g } }) => (
        <div className="grid leading-tight">
          <span className="font-medium">{g.numero}</span>
          <span className="text-muted-foreground text-xs">
            {MOTIVOS[g.cod_traslado]}
          </span>
        </div>
      ),
    },
    {
      header: "Destinatario",
      cell: ({ row: { original: g } }) => (
        <div className="grid leading-tight">
          <span>{g.destinatario_nombre}</span>
          <span className="text-muted-foreground text-xs">
            {g.destinatario_num_doc}
            {g.comprobante && ` · ${g.comprobante.numero}`}
          </span>
        </div>
      ),
    },
    {
      id: "traslado",
      header: "Traslado",
      sortKey: "fecha_traslado",
      cell: ({ row }) => formatFecha(row.original.fecha_traslado),
    },
    {
      id: "partida",
      header: "Partida",
      cell: ({ row }) => row.original.almacen.nombre,
    },
    {
      id: "estado",
      header: "SUNAT",
      cell: ({ row }) => (
        <Badge variant={ESTADOS_GUIA[row.original.sunat_estado].variante}>
          {ESTADOS_GUIA[row.original.sunat_estado].titulo}
        </Badge>
      ),
    },
    {
      id: "acciones",
      header: "",
      cell: ({ row }) => (
        <Button
          variant="outline"
          size="sm"
          onClick={() =>
            setParams({ ver: String(row.original.id) }, { replace: true })
          }
        >
          Ver
        </Button>
      ),
    },
  ];

  return (
    <>
      <PageHeader
        titulo="Guías de remisión"
        descripcion="Acompañan el traslado de bienes. No mueven stock: lo mueve la venta o la transferencia."
        acciones={
          puede("guias.crear") && (
            <Button asChild>
              <Link to="/ventas/guias/nueva">
                <PlusIcon />
                Nueva guía
              </Link>
            </Button>
          )
        }
      />
      <DataTable
        queryKey={guiasKeys.lista}
        fetcher={guiasApi.listar}
        columns={columnas}
        defaultSort="-id"
        buscador="Buscar por número (T001-5) o destinatario…"
        filtros={{ sunat_estado: estado === "todos" ? undefined : estado }}
        vacio="Todavía no hay guías."
        toolbar={
          <Select value={estado} onValueChange={setEstado}>
            <SelectTrigger className="w-40" aria-label="Estado en SUNAT">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="todos">Todos</SelectItem>
              {(Object.keys(ESTADOS_GUIA) as EstadoGuia[]).map((e) => (
                <SelectItem key={e} value={e}>
                  {ESTADOS_GUIA[e].titulo}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        }
      />
      {ver && (
        <GuiaDialog
          key={ver}
          id={ver}
          onCerrar={() => setParams({}, { replace: true })}
        />
      )}
    </>
  );
}
