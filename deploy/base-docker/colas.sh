#!/bin/bash
set -euo pipefail

ORIGEN="$(cd "$(dirname "$0")" && pwd)"
DIR="${BASE_DIR:-/var/www/citas-db}"
R="${APP_DIR:-/var/www/citas}"
U="${APP_USER:-citas}"
PHP="${PHP_BIN:-php8.4}"
ENV_API="$R/apps/api/.env"
CONF_ORIGEN="$ORIGEN/../supervisor/citas-colas.conf"
[ -f "$CONF_ORIGEN" ] || CONF_ORIGEN="$R/deploy/supervisor/citas-colas.conf"
CONF=/etc/supervisor/conf.d/citas-colas.conf
AS="sudo -u $U -H"
C=citas-redis-1

[ "$(id -u)" = "0" ] || { echo "Correrlo con sudo."; exit 1; }
[ -f "$ENV_API" ] || { echo "No encuentro $ENV_API."; exit 1; }
[ -f "$DIR/.env" ] || { echo "Falta $DIR/.env: primero instalar.sh."; exit 1; }
[ -f "$CONF_ORIGEN" ] || { echo "No encuentro citas-colas.conf."; exit 1; }

valor() { grep -E "^$1=" "$2" | tail -n 1 | cut -d= -f2- | sed -e "s/^['\"]//" -e "s/['\"]$//"; }
poner() {
  NOMBRE="$1" DATO="$2" awk 'BEGIN { n = ENVIRON["NOMBRE"]; d = "\047" ENVIRON["DATO"] "\047"; hecho = 0 }
    index($0, n "=") == 1 { print n "=" d; hecho = 1; next }
    { print }
    END { if (!hecho) print n "=" d }' "$ENV_API" > "$ENV_API.nuevo"
  cat "$ENV_API.nuevo" > "$ENV_API"
  rm -f "$ENV_API.nuevo"
}

echo "== 1. Clave y puerto de Redis en $DIR/.env"
grep -q '^REDIS_PASSWORD=' "$DIR/.env" || echo "REDIS_PASSWORD='$(openssl rand -hex 24)'" >> "$DIR/.env"
grep -q '^REDIS_PUERTO=' "$DIR/.env" || echo "REDIS_PUERTO=6390" >> "$DIR/.env"
CLAVE=$(valor REDIS_PASSWORD "$DIR/.env")
PUERTO=$(valor REDIS_PUERTO "$DIR/.env")
cp "$ORIGEN/docker-compose.yml" "$DIR/docker-compose.yml"

echo "== 2. Encender Redis (solo escucha en 127.0.0.1:$PUERTO)"
cd "$DIR"
docker compose --profile colas up -d redis
for _ in $(seq 1 30); do
  [ "$(docker inspect -f '{{.State.Health.Status}}' "$C" 2>/dev/null)" = "healthy" ] && break
  sleep 2
done
[ "$(docker inspect -f '{{.State.Health.Status}}' "$C")" = "healthy" ] || { echo "Redis no quedó sano: docker logs $C"; exit 1; }

echo "== 3. La aplicación usa Redis para las colas"
if [ "$(valor QUEUE_CONNECTION "$ENV_API")" != "redis" ]; then
  cp -p "$ENV_API" "$ENV_API.antes-de-redis"
  echo "   Copia del .env anterior: $ENV_API.antes-de-redis"
fi
poner REDIS_CLIENT predis
poner REDIS_HOST 127.0.0.1
poner REDIS_PORT "$PUERTO"
poner REDIS_PASSWORD "$CLAVE"
poner REDIS_PREFIX citas_
poner QUEUE_CONNECTION redis
poner QUEUE_SUPERVISED true
cd "$R/apps/api"
$AS "$PHP" artisan optimize:clear >/dev/null
$AS "$PHP" artisan colas:revisar

echo "== 4. Trabajadores de Supervisor ($CONF)"
for f in /etc/supervisor/conf.d/*.conf; do
  [ "$f" = "$CONF" ] && continue
  if grep -q '^\[program:citas-cola-' "$f"; then
    mv "$f" "$f.antes-de-redis"
    echo "   Se apartó $f (tenía las colas viejas): queda como $f.antes-de-redis"
  fi
done
install -m 644 "$CONF_ORIGEN" "$CONF"
supervisorctl reread
supervisorctl update
for P in citas-cola-alta citas-cola-mensajes citas-cola-general; do
  supervisorctl restart "$P:*" >/dev/null && echo "   $P encendido"
done

echo "== 5. Terminar los trabajos que quedaron en la cola vieja (base de datos)"
$AS "$PHP" artisan queue:work database --queue=high,invoices,default,messages,webhooks,reports --stop-when-empty --tries=5 || true

echo "== Listo. La consola (Trabajos en segundo plano) ya lee las colas de Redis."
