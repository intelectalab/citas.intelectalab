#!/bin/bash
set -e
psql -v ON_ERROR_STOP=1 --username postgres --dbname postgres -v pass="$CITAS_DB_PASSWORD" <<'SQL'
CREATE ROLE citas LOGIN PASSWORD :'pass';
CREATE DATABASE citas OWNER citas;
SQL

if [ -n "${CITAS_APP_DB_PASSWORD:-}" ]; then
  psql -v ON_ERROR_STOP=1 --username postgres --dbname citas \
    -v app="${CITAS_APP_DB_USER:-app_user}" -v pass="$CITAS_APP_DB_PASSWORD" -v owner=citas \
    -f /docker-entrypoint-initdb.d/rol-app.psql
fi
