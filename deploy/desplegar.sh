#!/bin/bash
set -euo pipefail

R="${APP_DIR:-/var/www/citas}"
U="${APP_USER:-citas}"
DB="${DB_NAME:-citas}"
WEB="${WEB_SERVICE:-citas-web}"
PHP="${PHP_BIN:-php8.4}"
REF="${DEPLOY_REF:-}"
SALUD="${HEALTH_URL:-}"
COPIAS="${BACKUP_DIR:-/var/backups/$DB}"
GUARDAR="${KEEP_BACKUPS:-14}"
AS="sudo -u $U -H"
FECHA=$(date +%F_%H%M%S)

if [ ! -d "$R/.git" ]; then
  echo "No existe $R o no es una copia de git. No se hace nada."
  exit 1
fi

if [ "$(grep -E '^DB_PORT=' "$R/apps/api/.env" | cut -d= -f2 | tr -d "'\"")" = "5433" ]; then
  PG_DUMP="docker exec -u postgres citas-postgres-1 pg_dump"
else
  PG_DUMP="sudo -u postgres pg_dump"
fi

cd "$R"
ANTES=$($AS git rev-parse HEAD)
echo "== Versión actual: $ANTES"

volver() {
  echo "!! Falló el despliegue: se vuelve a $ANTES"
  cd "$R"
  $AS git checkout --quiet "$ANTES"
  cd "$R/apps/api"
  $AS $PHP /usr/local/bin/composer install --no-dev --optimize-autoloader --no-interaction --quiet || true
  $AS $PHP artisan optimize:clear >/dev/null || true
  cd "$R/apps/web"
  $AS npm ci --no-audit --no-fund --loglevel=error || true
  $AS npm run build || true
  supervisorctl restart "$WEB" || true
  echo "!! Código devuelto a $ANTES. Si alguna migración ya corrió, la copia está en $COPIAS/${DB}_$FECHA.dump (ver deploy/vuelta-atras.sh)."
  exit 1
}

echo "== 1. Copia de la base $DB"
mkdir -p "$COPIAS"
$PG_DUMP -F c "$DB" > "$COPIAS/${DB}_$FECHA.dump"
ls -t "$COPIAS"/*.dump | tail -n +$((GUARDAR + 1)) | xargs -r rm -f
echo "$ANTES" > "$COPIAS/${DB}_$FECHA.commit"
echo "Guardada en $COPIAS/${DB}_$FECHA.dump"

trap volver ERR

echo "== 2. Código nuevo"
$AS git fetch --quiet --tags origin
if [ -n "$REF" ]; then
  $AS git checkout --quiet --detach "$REF"
else
  $AS git pull --ff-only --quiet
fi
echo "Ahora en $($AS git rev-parse --short HEAD)"

echo "== 3. API"
cd "$R/apps/api"
$AS $PHP /usr/local/bin/composer install --no-dev --optimize-autoloader --no-interaction --quiet
$AS $PHP artisan migrate --force
$AS $PHP artisan plataforma:clave || echo "!! Las cuentas de la plataforma siguen con la contraseña de prueba: pon PLATFORM_ADMIN_PASSWORD en el .env o corre php artisan plataforma:clave"
$AS $PHP artisan optimize:clear >/dev/null
$AS $PHP artisan queue:restart >/dev/null || true

echo "== 4. Web"
cd "$R/apps/web"
$AS npm ci --no-audit --no-fund --loglevel=error
$AS npm run build
supervisorctl restart "$WEB"

if [[ "$SALUD" == http* ]]; then
  echo "== 5. Comprobación"
  for i in $(seq 1 30); do
    if curl -fsS -o /dev/null "$SALUD"; then
      echo "Responde $SALUD"
      break
    fi
    if [ "$i" = 30 ]; then
      echo "No respondió $SALUD"
      false
    fi
    sleep 2
  done
fi

trap - ERR
echo "== Listo"
cd "$R" && $AS git log --oneline -1
