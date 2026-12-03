#!/bin/bash
set -euo pipefail

ORIGEN="${1:-}"
PRUEBA="${2:-${ORIGEN}_simulacro}"
CARPETA="${BACKUP_DIR:-./copias}"
PG_DUMP="${PG_DUMP:-pg_dump}"
PG_RESTORE="${PG_RESTORE:-pg_restore}"
PSQL="${PSQL:-psql}"

if [ -z "$ORIGEN" ]; then
  echo "Uso: simulacro-restauracion.sh <base_origen> [base_de_prueba]"
  echo "Usa PGHOST, PGPORT, PGUSER y PGPASSWORD para conectarse."
  exit 1
fi

case "$PRUEBA" in
  *_simulacro|*_restaurada|*_test) ;;
  *) echo "La base de prueba debe terminar en _simulacro, _restaurada o _test: $PRUEBA no se toca."; exit 1 ;;
esac

if [ "$PRUEBA" = "$ORIGEN" ]; then
  echo "La base de prueba no puede ser la misma que la de origen."
  exit 1
fi

mkdir -p "$CARPETA"
COPIA="$CARPETA/${ORIGEN}_$(date +%F_%H%M%S).dump"
INICIO=$(date +%s)

echo "== 1. Copia de $ORIGEN"
"$PG_DUMP" -F c -d "$ORIGEN" -f "$COPIA"
echo "   $(du -h "$COPIA" | cut -f1) en $COPIA"

echo "== 2. Base vacía $PRUEBA"
"$PSQL" -d postgres -v ON_ERROR_STOP=1 -q -c "DROP DATABASE IF EXISTS $PRUEBA WITH (FORCE)" -c "CREATE DATABASE $PRUEBA"

echo "== 3. Restaurar la copia en $PRUEBA"
"$PG_RESTORE" --no-owner --no-acl -d "$PRUEBA" "$COPIA"

echo "== 4. Comparar filas por tabla"
CONTAR="SELECT string_agg(t || '=' || n, E'\n' ORDER BY t) FROM (SELECT c.relname AS t, (xpath('/row/n/text()', query_to_xml(format('SELECT count(*) AS n FROM %I.%I', n.nspname, c.relname), false, true, '')))[1]::text AS n FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind IN ('r','p') AND n.nspname = 'public') x"
A=$("$PSQL" -d "$ORIGEN" -At -c "$CONTAR")
B=$("$PSQL" -d "$PRUEBA" -At -c "$CONTAR")
TABLAS=$(printf '%s\n' "$A" | grep -c '=' || true)
FILAS=$(printf '%s\n' "$A" | awk -F= '{s+=$2} END {print s+0}')

if [ "$A" = "$B" ]; then
  echo "   Iguales: $TABLAS tablas, $FILAS filas."
  RESULTADO=0
else
  echo "   Distintas:"
  diff <(printf '%s\n' "$A") <(printf '%s\n' "$B") || true
  RESULTADO=1
fi

MIG_A=$("$PSQL" -d "$ORIGEN" -At -c "SELECT count(*) FROM migrations" 2>/dev/null || echo "-")
MIG_B=$("$PSQL" -d "$PRUEBA" -At -c "SELECT count(*) FROM migrations" 2>/dev/null || echo "-")
echo "   Migraciones: origen $MIG_A, restaurada $MIG_B"

if [ "${CONSERVAR:-}" != "si" ]; then
  "$PSQL" -d postgres -q -c "DROP DATABASE IF EXISTS $PRUEBA WITH (FORCE)"
  echo "== 5. Base de prueba borrada (CONSERVAR=si para dejarla)"
fi

echo "== Tardó $(( $(date +%s) - INICIO )) s. Resultado: $([ $RESULTADO = 0 ] && echo correcto || echo con diferencias)"
exit $RESULTADO
