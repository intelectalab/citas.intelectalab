#!/bin/bash
set -euo pipefail

R="${APP_DIR:-/var/www/citas}"
U="${APP_USER:-citas}"
DB="${DB_NAME:-citas}"
WEB="${WEB_SERVICE:-citas-web}"
PHP="${PHP_BIN:-php8.4}"
COPIAS="${BACKUP_DIR:-/var/backups/$DB}"
AS="sudo -u $U -H"

if [ "$(grep -E '^DB_PORT=' "$R/apps/api/.env" | cut -d= -f2)" = "5433" ]; then
  PG_DUMP="docker exec -u postgres citas-postgres-1 pg_dump"
  PG_RESTORE="docker exec -i -u postgres citas-postgres-1 pg_restore"
else
  PG_DUMP="sudo -u postgres pg_dump"
  PG_RESTORE="sudo -u postgres pg_restore"
fi

COPIA="${1:-}"
if [ -z "$COPIA" ]; then
  COPIA=$(ls -t "$COPIAS"/*.dump 2>/dev/null | head -n 1 || true)
fi

if [ -z "$COPIA" ] || [ ! -f "$COPIA" ]; then
  echo "No hay copia para volver. Uso: vuelta-atras.sh [/ruta/a/la/copia.dump] [--solo-codigo]"
  exit 1
fi

COMMIT_FILE="${COPIA%.dump}.commit"
if [ ! -f "$COMMIT_FILE" ]; then
  echo "La copia $COPIA no dice a qué versión del código corresponde ($COMMIT_FILE)."
  exit 1
fi
COMMIT=$(cat "$COMMIT_FILE")

echo "Se volverá al código $COMMIT"
[ "${2:-}" = "--solo-codigo" ] || echo "y se restaurará la base $DB desde $COPIA"
if [ "${CONFIRMAR:-}" != "si" ]; then
  echo "Para seguir, vuelve a correrlo con CONFIRMAR=si delante."
  exit 1
fi

echo "== 1. Código"
cd "$R"
$AS git fetch --quiet origin || true
$AS git checkout --quiet --detach "$COMMIT"

if [ "${2:-}" != "--solo-codigo" ]; then
  echo "== 2. Copia de seguridad de cómo está ahora"
  $PG_DUMP -F c "$DB" > "$COPIAS/${DB}_antes-de-volver_$(date +%F_%H%M%S).dump"
  echo "== 3. Restaurar la base"
  supervisorctl stop "$WEB" || true
  $PG_RESTORE --clean --if-exists --no-owner --role="$U" -d "$DB" < "$COPIA"
fi

echo "== 4. API y web"
cd "$R/apps/api"
$AS $PHP /usr/local/bin/composer install --no-dev --optimize-autoloader --no-interaction --quiet
$AS $PHP artisan optimize:clear >/dev/null
cd "$R/apps/web"
$AS npm ci --no-audit --no-fund --loglevel=error
$AS npm run build
supervisorctl restart "$WEB"

echo "== Listo: el sistema quedó en $COMMIT"
