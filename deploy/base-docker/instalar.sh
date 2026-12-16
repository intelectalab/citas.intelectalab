#!/bin/bash
set -euo pipefail

ORIGEN="$(cd "$(dirname "$0")" && pwd)"
DIR="${BASE_DIR:-/var/www/citas-db}"
PITR="${PITR_DIR:-/var/backups/citas/pitr}"
CLAVE_CITAS="${CLAVE_CITAS:-/home/citas/.citas-db-password}"
C=citas-postgres-1

echo "== 1. Archivos en $DIR"
mkdir -p "$DIR/initdb" "$DIR/estado"
cp "$ORIGEN"/{Dockerfile,docker-compose.yml,pgbackrest.conf,copia.sh,pasar-datos.sh,volver-a-un-minuto.sh,rol-app.sh,s3.env.ejemplo} "$DIR/"
cp "$ORIGEN/initdb/10-citas.sh" "$ORIGEN/initdb/rol-app.psql" "$DIR/initdb/"
chmod 700 "$DIR" "$DIR/estado"
chmod 755 "$DIR"/*.sh "$DIR/initdb/10-citas.sh"

if [ ! -f "$DIR/.env" ]; then
  [ -r "$CLAVE_CITAS" ] || { echo "No encuentro $CLAVE_CITAS"; exit 1; }
  CITAS=$(tr -d '\r\n' < "$CLAVE_CITAS")
  case "$CITAS" in *"'"*) echo "La contraseña de citas tiene una comilla simple; cambiarla antes."; exit 1 ;; esac
  umask 077
  {
    echo "POSTGRES_PASSWORD='$(openssl rand -hex 24)'"
    echo "CITAS_DB_PASSWORD='$CITAS'"
    echo "PITR_DIAS=14"
    echo "PUERTO=5433"
    echo "PITR_DIR=$PITR"
  } > "$DIR/.env"
  echo "   .env creado (contraseñas no se muestran)"
else
  echo "   .env ya existía: se deja igual"
fi

if [ ! -f "$DIR/s3.env" ]; then
  DIAS=$(grep -E '^PITR_DIAS=' "$DIR/.env" | cut -d= -f2)
  if S3=$(sudo -u citas -H php8.4 /var/www/citas/apps/api/artisan pitr:s3-env --dias="${DIAS:-14}" 2>/dev/null); then
    (umask 077; { printf '%s\n' "$S3"; echo "PGBACKREST_REPO2_CIPHER_PASS=$(openssl rand -hex 32)"; } > "$DIR/s3.env")
    echo "   Copia fuera del servidor: encendida, con las claves de Respaldos de la consola."
    echo "   IMPORTANTE: guardar fuera del servidor la línea PGBACKREST_REPO2_CIPHER_PASS de $DIR/s3.env."
    echo "   Sin ella, la copia del S3 no se puede abrir si se pierde el servidor."
  else
    echo "   Copia fuera del servidor: apagada (la consola no tiene claves en Respaldos o el código del servidor aún no trae el comando). Después de actualizar y guardar las claves, volver a correr este script."
  fi
fi

echo "== 2. Carpeta de la copia continua: $PITR"
mkdir -p "$PITR"
chown 2999:2999 "$PITR"
chmod 700 "$PITR"

echo "== 3. Construir y encender el contenedor"
cd "$DIR"
docker compose build --pull
docker compose up -d
for _ in $(seq 1 30); do
  [ "$(docker inspect -f '{{.State.Health.Status}}' "$C")" = "healthy" ] && break
  sleep 2
done
[ "$(docker inspect -f '{{.State.Health.Status}}' "$C")" = "healthy" ] || { echo "El contenedor no quedó sano: docker logs $C"; exit 1; }

echo "== 4. Copia continua"
docker exec -u postgres "$C" pgbackrest --stanza=citas stanza-create
docker exec -u postgres "$C" pgbackrest --stanza=citas check

echo "== 5. Tareas programadas (/etc/cron.d/citas-pitr)"
install -m 644 "$ORIGEN/citas-pitr.cron" /etc/cron.d/citas-pitr

echo "== 6. PHP de citas: un pedido trabado se corta a la hora"
POOL=""
if [ "${LIMITE_PHP:-}" = "si" ]; then
  POOL=$(grep -l '^\[citas\]' /etc/php/8.4/fpm/pool.d/*.conf | head -n 1)
fi
if [ -z "$POOL" ]; then
  echo "   No se tocó PHP-FPM (para hacerlo: LIMITE_PHP=si; recarga PHP 8.4 de todos los sistemas un instante)."
elif grep -q '^request_terminate_timeout' "$POOL"; then
  echo "   Ya tenía: $(grep '^request_terminate_timeout' "$POOL")"
else
  cp -p "$POOL" "/var/backups/citas/$(basename "$POOL").antes-de-docker"
  echo 'request_terminate_timeout = 3600' >> "$POOL"
  if php-fpm8.4 -t 2>/dev/null; then
    systemctl reload php8.4-fpm
    echo "   Listo en $POOL (copia previa en /var/backups/citas)."
  else
    cp -p "/var/backups/citas/$(basename "$POOL").antes-de-docker" "$POOL"
    echo "   PHP-FPM no aceptó el cambio: se dejó como estaba."
  fi
fi

echo "== Listo. La API sigue usando la base vieja hasta correr pasar-datos.sh corte."
docker stats --no-stream --format '   Memoria del contenedor: {{.MemUsage}}' "$C"
