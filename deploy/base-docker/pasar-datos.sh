#!/bin/bash
set -Eeuo pipefail

MODO="${1:-}"
C="${CONTENEDOR:-citas-postgres-1}"
DB="${DB_NAME:-citas}"
API="${API_DIR:-/var/www/citas/apps/api}"
ENVF="$API/.env"
COPIAS="${BACKUP_DIR:-/var/backups/citas}"
PHP="${PHP_BIN:-php8.4}"
PUERTO_NUEVO="${PUERTO:-5433}"
AS="sudo -u citas -H"
F=$(date +%F_%H%M)

CONTAR="SELECT string_agg(t || '=' || n, E'\n' ORDER BY t) FROM (SELECT c.relname AS t, (xpath('/row/n/text()', query_to_xml(format('SELECT count(*) AS n FROM %I.%I', n.nspname, c.relname), false, true, '')))[1]::text AS n FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind IN ('r','p') AND n.nspname = 'public') x"

vieja() { sudo -u postgres psql -d "$DB" -v ON_ERROR_STOP=1 -At "$@"; }
nueva() { local base="$1"; shift; docker exec -i -u postgres "$C" psql -d "$base" -v ON_ERROR_STOP=1 -At "$@"; }

restaurar() {
  docker exec -i -u postgres "$C" pg_restore --no-owner --role=citas --exit-on-error -d "$1" < "$2"
}

comparar() {
  local a b
  a=$(vieja -c "$CONTAR")
  b=$(nueva "$1" -c "$CONTAR")
  if [ "$a" = "$b" ]; then
    echo "   Iguales: $(printf '%s\n' "$a" | grep -c '=') tablas, $(printf '%s\n' "$a" | awk -F= '{s+=$2} END {print s+0}') filas."
    return 0
  fi
  echo "   Distintas (vieja < > nueva):"
  diff <(printf '%s\n' "$a") <(printf '%s\n' "$b") || true
  return 1
}

previas() {
  [ "$(grep -E '^DB_PORT=' "$ENVF" | cut -d= -f2)" = "5432" ] || { echo "El .env de la API no dice DB_PORT=5432: ¿ya se hizo el corte?"; exit 1; }
  [ "$(docker inspect -f '{{.State.Health.Status}}' "$C" 2>/dev/null)" = "healthy" ] || { echo "El contenedor $C no está encendido y sano."; exit 1; }
  docker exec -u postgres "$C" pgbackrest --stanza=citas check >/dev/null || { echo "pgbackrest check falla: arreglar la copia continua antes de pasar datos."; exit 1; }
  mkdir -p "$COPIAS"
}

ensayo() {
  previas
  local copia="$COPIAS/${DB}_ensayo-docker_$F.dump"
  echo "== 1. Copia de la base vieja (sin cortar el servicio)"
  sudo -u postgres pg_dump -F c "$DB" > "$copia"
  echo "== 2. Restaurarla en ${DB}_ensayo dentro del contenedor"
  nueva postgres -q -c "DROP DATABASE IF EXISTS ${DB}_ensayo WITH (FORCE)" -c "CREATE DATABASE ${DB}_ensayo OWNER citas"
  restaurar "${DB}_ensayo" "$copia"
  echo "== 3. Comparar filas (con el sistema en uso pueden variar unas pocas)"
  comparar "${DB}_ensayo" || true
  echo "== 4. Borrar el ensayo"
  nueva postgres -q -c "DROP DATABASE ${DB}_ensayo WITH (FORCE)"
  rm -f "$copia"
  echo "== Ensayo terminado. La base vieja y el sistema no se tocaron."
}

ENV_CAMBIADO=""
CRON_PAUSADO=""
CRON_COPIA="$COPIAS/crontab-citas_antes-de-docker_$F.txt"
ENV_COPIA="$COPIAS/env-antes-de-docker_$F"

deshacer() {
  echo
  echo "!! Algo falló. Se vuelve a la base vieja."
  [ -n "$ENV_CAMBIADO" ] && cp "$ENV_COPIA" "$ENVF" && echo "   .env restaurado (DB_PORT=5432)"
  [ -n "$CRON_PAUSADO" ] && crontab -u citas "$CRON_COPIA" && echo "   Cron de citas encendido otra vez"
  $AS "$PHP" "$API/artisan" up || true
  echo "   Sistema abierto otra vez con la base vieja. La base nueva quedó como estaba para revisarla."
}

corte() {
  previas
  [ "$(nueva "$DB" -c "select count(*) from pg_class where relnamespace = 'public'::regnamespace")" = "0" ] \
    || { echo "La base $DB del contenedor ya tiene tablas. Revisar antes de seguir (no se hizo nada)."; exit 1; }
  if [ "${CONFIRMAR:-}" != "si" ]; then
    echo "Esto cierra el sistema unos minutos. Para seguir: CONFIRMAR=si $0 corte"
    exit 1
  fi

  cd "$API"
  trap deshacer ERR
  local copia="$COPIAS/${DB}_antes-de-docker_$F.dump"

  echo "== 1. Cerrar el sistema"
  $AS "$PHP" artisan down --retry=60

  echo "== 2. Pausar el cron de citas"
  crontab -u citas -l > "$CRON_COPIA"
  sed 's|^\([^#].*artisan schedule:run.*\)$|#PAUSA-DOCKER \1|' "$CRON_COPIA" | crontab -u citas -
  CRON_PAUSADO=1
  for _ in $(seq 1 24); do
    pgrep -u citas -f 'artisan schedule' >/dev/null || break
    sleep 5
  done
  if pgrep -u citas -f 'artisan schedule' >/dev/null; then
    echo "Una tarea programada sigue corriendo después de 2 minutos."
    false
  fi

  echo "== 3. Copia de la base vieja"
  sudo -u postgres pg_dump -F c "$DB" > "$copia"
  echo "   $(du -h "$copia" | cut -f1) en $copia"

  echo "== 4. Restaurar en el contenedor"
  restaurar "$DB" "$copia"

  echo "== 5. Comparar filas"
  comparar "$DB"

  echo "== 6. La API pasa al puerto $PUERTO_NUEVO"
  cp -p "$ENVF" "$ENV_COPIA"
  sed -i "s/^DB_PORT=5432$/DB_PORT=$PUERTO_NUEVO/" "$ENVF"
  ENV_CAMBIADO=1
  $AS "$PHP" artisan optimize:clear >/dev/null
  local version
  version=$($AS "$PHP" artisan tinker --execute='echo DB::selectOne("select current_setting(\x27server_version_num\x27) as v")->v;' | tail -n 1)
  case "$version" in
    17*) echo "   La API ya habla con PostgreSQL $version" ;;
    *) echo "   La API no llegó a la base nueva (respondió: $version)"; false ;;
  esac

  echo "== 7. Migraciones pendientes"
  $AS "$PHP" artisan migrate --force

  echo "== 8. Encender el cron y abrir el sistema"
  crontab -u citas "$CRON_COPIA"
  CRON_PAUSADO=""
  $AS "$PHP" artisan up
  trap - ERR

  echo "== 9. Primera copia completa"
  docker exec -u postgres "$C" pgbackrest --stanza=citas --type=full backup || echo "   La copia completa falló: correrla de nuevo con /var/www/citas-db/copia.sh completa"

  echo "== 10. La base vieja cambia de nombre a ${DB}_antes_docker (nadie la usa por error)"
  if sudo -u postgres psql -d postgres -v ON_ERROR_STOP=1 -q -c "ALTER DATABASE $DB RENAME TO ${DB}_antes_docker"; then
    echo "   Hecho. Un actualizar.sh viejo ya no puede sacar copia de la base equivocada: se detiene en el paso 1."
  else
    echo "   No se pudo (alguien seguía conectado). No afecta al sistema; repetirlo más tarde."
  fi

  echo
  echo "== Listo. La base vieja sigue en el PostgreSQL del servidor, sin uso, como ${DB}_antes_docker."
  echo "   Para volver atrás:"
  echo "     sudo -u postgres psql -c \"ALTER DATABASE ${DB}_antes_docker RENAME TO $DB\""
  echo "     cp $ENV_COPIA $ENVF"
}

case "$MODO" in
  ensayo) ensayo ;;
  corte) corte ;;
  *)
    echo "Uso: pasar-datos.sh ensayo        (prueba sin cortar nada)"
    echo "     CONFIRMAR=si pasar-datos.sh corte"
    exit 1
    ;;
esac
