#!/bin/bash
set -e
R=/var/www/citas
AS="sudo -u citas -H"
FECHA=$(date +%F_%H%M)

if [ "$(grep -E '^DB_PORT=' $R/apps/api/.env | cut -d= -f2)" = "5433" ]; then
  PG_DUMP="docker exec -u postgres citas-postgres-1 pg_dump"
  PSQL="docker exec -u postgres citas-postgres-1 psql"
else
  PG_DUMP="sudo -u postgres pg_dump"
  PSQL="sudo -u postgres psql"
fi

echo "== 1. Copia de la base"
mkdir -p /var/backups/citas
$PG_DUMP -F c citas > /var/backups/citas/citas_$FECHA.dump
$AS git -C $R rev-parse HEAD > /var/backups/citas/citas_$FECHA.commit
ls -t /var/backups/citas/citas_2*.dump | tail -n +15 | xargs -r rm -f
ls -t /var/backups/citas/citas_2*.commit 2>/dev/null | tail -n +15 | xargs -r rm -f
echo "Guardada en /var/backups/citas/citas_$FECHA.dump"
if $PSQL -lqt | cut -d'|' -f1 | grep -qw citas_cms; then
  $PG_DUMP -F c citas_cms > /var/backups/citas/citas_cms_$FECHA.dump
  ls -t /var/backups/citas/citas_cms_*.dump | tail -n +15 | xargs -r rm -f
  [ -d $R/apps/web/media ] && tar -czf /var/backups/citas/media_$FECHA.tar.gz -C $R/apps/web media
  ls -t /var/backups/citas/media_*.tar.gz 2>/dev/null | tail -n +15 | xargs -r rm -f
  echo "Gestor de contenidos guardado en /var/backups/citas/citas_cms_$FECHA.dump"
fi

echo "== 2. Código nuevo"
cd $R
$AS git pull --ff-only

echo "== 3. API"
cd $R/apps/api
$AS php8.4 /usr/local/bin/composer install --no-dev --optimize-autoloader --no-interaction --quiet
$AS php8.4 artisan migrate --force
$AS php8.4 artisan plataforma:clave || echo "!! Las cuentas de la plataforma siguen con la contraseña de prueba: pon PLATFORM_ADMIN_PASSWORD en el .env o corre php8.4 artisan plataforma:clave"
$AS php8.4 artisan optimize:clear >/dev/null

echo "== 4. Web"
cd $R/apps/web
$AS npm ci --no-audit --no-fund --loglevel=error
$AS npm run build
supervisorctl restart citas-web

echo "== Listo"
cd $R && $AS git log --oneline -1
