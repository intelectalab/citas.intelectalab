#!/bin/bash
set -e
psql -v ON_ERROR_STOP=1 --username postgres --dbname postgres -v pass="$CITAS_DB_PASSWORD" <<'SQL'
CREATE ROLE citas LOGIN PASSWORD :'pass';
CREATE DATABASE citas OWNER citas;
SQL
