#!/usr/bin/env bash
# Respaldo diario: base de datos + archivos de las empresas. Uso: respaldo.sh /carpeta/destino [dias_a_conservar]
# Las credenciales de MySQL se leen de ~/.my.cnf ([client] user=... password=...), nunca de la línea de comandos.
# Otro archivo de credenciales: RESPALDO_MY_CNF=/ruta/archivo.cnf respaldo.sh ...
set -euo pipefail

DESTINO="${1:?Indique la carpeta destino}"
DIAS="${2:-30}"
BACKEND="$(cd "$(dirname "$0")/.." && pwd)"
BASE="$(grep -E '^DB_DATABASE=' "$BACKEND/.env" | cut -d= -f2- | tr -d '"')"
FECHA="$(date +%Y%m%d-%H%M%S)"

OPCIONES=()
if [ -n "${RESPALDO_MY_CNF:-}" ]; then OPCIONES+=("--defaults-extra-file=$RESPALDO_MY_CNF"); fi

umask 077
mkdir -p "$DESTINO"
BD="$DESTINO/bd-$FECHA.sql.gz"
ARCHIVOS="$DESTINO/archivos-$FECHA.tar.gz"
# Se escribe en .tmp y solo se renombra si todo salió bien: un respaldo a medias nunca parece válido.
trap 'rm -f "$BD.tmp" "$ARCHIVOS.tmp"' EXIT

# --single-transaction: copia coherente sin bloquear las ventas en curso.
mysqldump "${OPCIONES[@]}" --single-transaction --routines --triggers --no-tablespaces "$BASE" | gzip > "$BD.tmp"
tar -czf "$ARCHIVOS.tmp" -C "$BACKEND/storage/app" .
gzip -t "$BD.tmp"
mv "$BD.tmp" "$BD"
mv "$ARCHIVOS.tmp" "$ARCHIVOS"

find "$DESTINO" -maxdepth 1 -type f \( -name 'bd-*.sql.gz' -o -name 'archivos-*.tar.gz' \) -mtime +"$DIAS" -delete
echo "$(date '+%F %T') respaldo listo: bd-$FECHA.sql.gz, archivos-$FECHA.tar.gz"
