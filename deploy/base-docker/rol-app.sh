#!/bin/bash
set -euo pipefail

ORIGEN="$(cd "$(dirname "$0")" && pwd)"
C="${CONTENEDOR:-citas-postgres-1}"
DB="${DB_NAME:-citas}"
DUENO="${DUENO:-citas}"
ROL="${ROL_APP:-app_user}"
R="${APP_DIR:-/var/www/citas}"
U="${APP_USER:-citas}"
PHP="${PHP_BIN:-php8.4}"
BASE_DIR="${BASE_DIR:-/var/www/citas-db}"
CLAVE="${CLAVE_APP:-/home/$U/.citas-app-db-password}"
ENV_API="$R/apps/api/.env"
AS="sudo -u $U -H"
SQL="$ORIGEN/initdb/rol-app.psql"
[ -f "$SQL" ] || SQL="$BASE_DIR/initdb/rol-app.psql"

[ "$(id -u)" = "0" ] || { echo "Correrlo con sudo."; exit 1; }
[ -f "$SQL" ] || { echo "No encuentro rol-app.psql."; exit 1; }
[ -f "$ENV_API" ] || { echo "No encuentro $ENV_API."; exit 1; }
docker inspect "$C" >/dev/null 2>&1 || { echo "No está el contenedor $C."; exit 1; }

valor() { grep -E "^$1=" "$ENV_API" | tail -n 1 | cut -d= -f2- | sed -e "s/^['\"]//" -e "s/['\"]$//"; }
poner() {
  NOMBRE="$1" DATO="$2" awk 'BEGIN { n = ENVIRON["NOMBRE"]; d = "\047" ENVIRON["DATO"] "\047"; hecho = 0 }
    index($0, n "=") == 1 { print n "=" d; hecho = 1; next }
    { print }
    END { if (!hecho) print n "=" d }' "$ENV_API" > "$ENV_API.nuevo"
  cat "$ENV_API.nuevo" > "$ENV_API"
  rm -f "$ENV_API.nuevo"
}

echo "== 1. Clave del rol $ROL"
if [ ! -s "$CLAVE" ]; then
  (umask 077; openssl rand -hex 24 > "$CLAVE")
  chown "$U:$U" "$CLAVE"
  echo "   Clave nueva guardada en $CLAVE"
else
  echo "   Se usa la clave que ya estaba en $CLAVE"
fi
PASS=$(tr -d '\r\n' < "$CLAVE")

echo "== 2. Crear o ajustar el rol $ROL en la base $DB (se puede correr varias veces)"
docker exec -i -u postgres "$C" psql -v ON_ERROR_STOP=1 -q -d "$DB" -v app="$ROL" -v pass="$PASS" -v owner="$DUENO" -f - < "$SQL"

if [ -f "$BASE_DIR/.env" ] && ! grep -q '^CITAS_APP_DB_PASSWORD=' "$BASE_DIR/.env"; then
  echo "CITAS_APP_DB_PASSWORD='$PASS'" >> "$BASE_DIR/.env"
  cp "$ORIGEN/initdb/rol-app.psql" "$BASE_DIR/initdb/" 2>/dev/null || true
  echo "   Anotado en $BASE_DIR/.env para cuando se cree una base nueva"
fi

echo "== 3. Prueba directa: el rol $ROL no puede apagar la protección"
PRUEBA=$(docker exec -i -e PGPASSWORD="$PASS" "$C" psql -h 127.0.0.1 -U "$ROL" -d "$DB" -v ON_ERROR_STOP=0 -At 2>&1 <<'SQL' || true
select 'rol=' || current_user || ' super=' || rolsuper || ' bypass=' || rolbypassrls from pg_roles where rolname = current_user;
begin;
set local lock_timeout = '2s';
alter table customers disable row level security;
rollback;
begin;
set local lock_timeout = '2s';
drop policy tenant_isolation on customers;
rollback;
SQL
)
echo "$PRUEBA" | sed 's/^/   /'
if [ "$(echo "$PRUEBA" | grep -c 'must be owner\|debe ser dueño')" -lt 2 ]; then
  echo "!! El rol $ROL pudo tocar la protección o no pudo entrar. No se cambia la aplicación."
  exit 1
fi

echo "== 4. La aplicación pasa a entrar con $ROL"
if [ "$(valor DB_USERNAME)" = "$ROL" ]; then
  echo "   Ya entraba con $ROL"
else
  cp -p "$ENV_API" "$ENV_API.antes-de-$ROL"
  VIEJO_USUARIO=$(valor DB_USERNAME)
  VIEJA_CLAVE=$(valor DB_PASSWORD)
  poner DB_MIGRATE_USERNAME "$VIEJO_USUARIO"
  poner DB_MIGRATE_PASSWORD "$VIEJA_CLAVE"
  poner DB_USERNAME "$ROL"
  poner DB_PASSWORD "$PASS"
  echo "   Copia del .env anterior: $ENV_API.antes-de-$ROL"
  echo "   Las migraciones siguen con $VIEJO_USUARIO (DB_MIGRATE_USERNAME)"
fi

cd "$R/apps/api"
$AS "$PHP" artisan optimize:clear >/dev/null
if ! $AS "$PHP" artisan db:aislamiento; then
  echo "!! La revisión falló: se vuelve al .env anterior."
  [ -f "$ENV_API.antes-de-$ROL" ] && cp -p "$ENV_API.antes-de-$ROL" "$ENV_API"
  $AS "$PHP" artisan optimize:clear >/dev/null
  exit 1
fi
$AS "$PHP" artisan migrate:status >/dev/null && echo "   Las migraciones entran con el rol dueño"

echo "== 5. Reiniciar los trabajadores de la cola para que tomen el rol nuevo"
for P in citas-cola-alta citas-cola-mensajes citas-cola-general; do
  supervisorctl restart "$P:*" >/dev/null 2>&1 && echo "   $P reiniciado"
done
true
echo "== Listo"
