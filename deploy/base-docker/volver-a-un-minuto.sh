#!/bin/bash
set -euo pipefail

DIR="${BASE_DIR:-/var/www/citas-db}"
PITR="${PITR_DIR:-/var/backups/citas/pitr}"
IMG="${IMAGEN:-citas-postgres:17}"
PR="${PRUEBA:-citas-pitr-prueba}"
VOL="${PR//-/_}_datos"
PUERTO="${PUERTO_PRUEBA:-5434}"
REPO="${REPO:-1}"

if [ "${1:-}" = "--borrar" ]; then
  docker rm -f "$PR" >/dev/null 2>&1 || true
  docker volume rm "$VOL" >/dev/null 2>&1 || true
  echo "Base de prueba borrada."
  exit 0
fi

HORA="${1:-}"
if [ -z "$HORA" ]; then
  echo "Uso: volver-a-un-minuto.sh \"AAAA-MM-DD HH:MM\"   (hora de Lima)"
  echo "     volver-a-un-minuto.sh --borrar"
  exit 1
fi

case "$HORA" in
  *[+-][0-9][0-9]|*[+-][0-9][0-9]:[0-9][0-9]) OBJETIVO="$HORA" ;;
  *:[0-9][0-9]:[0-9][0-9]) OBJETIVO="$HORA-05" ;;
  *) OBJETIVO="$HORA:00-05" ;;
esac

ENVS=()
[ -f "$DIR/s3.env" ] && ENVS=(--env-file "$DIR/s3.env")

echo "== 1. Base de prueba vacía ($PR)"
docker rm -f "$PR" >/dev/null 2>&1 || true
docker volume rm "$VOL" >/dev/null 2>&1 || true
docker volume create "$VOL" >/dev/null

echo "== 2. Recuperar la base como estaba el $OBJETIVO"
docker run --rm -u postgres "${ENVS[@]}" \
  -v "$VOL:/var/lib/postgresql/data" \
  -v "$PITR:/var/lib/pgbackrest:ro" \
  -v "$DIR/pgbackrest.conf:/etc/pgbackrest/pgbackrest.conf:ro" \
  "$IMG" pgbackrest --stanza=citas --repo="$REPO" --type=time "--target=$OBJETIVO" --target-action=promote restore

echo "== 3. Encenderla en 127.0.0.1:$PUERTO (sin guardar nada en la copia)"
docker run -d --name "$PR" -u postgres "${ENVS[@]}" --memory 512m \
  -v "$VOL:/var/lib/postgresql/data" \
  -v "$PITR:/var/lib/pgbackrest:ro" \
  -v "$DIR/pgbackrest.conf:/etc/pgbackrest/pgbackrest.conf:ro" \
  -p "127.0.0.1:$PUERTO:5432" \
  "$IMG" postgres -c archive_mode=off -c shared_buffers=64MB >/dev/null

for _ in $(seq 1 90); do
  if [ "$(docker exec -u postgres "$PR" psql -Atc 'select pg_is_in_recovery()' 2>/dev/null)" = "f" ]; then
    LISTA=1
    break
  fi
  if [ "$(docker inspect -f '{{.State.Running}}' "$PR" 2>/dev/null)" = "false" ]; then
    if docker logs "$PR" 2>&1 | grep -q 'recovery ended before configured recovery target'; then
      echo "La hora $OBJETIVO es más reciente que lo último guardado en la copia."
      echo "La cinta se guarda cada 5 minutos: elija una hora anterior o espere unos minutos y vuelva a intentarlo."
    else
      echo "La base de prueba se apagó. Mire: docker logs $PR"
    fi
    exit 1
  fi
  sleep 2
done

if [ -z "${LISTA:-}" ]; then
  echo "La base de prueba no terminó de recuperarse. Mire: docker logs $PR"
  exit 1
fi

echo "== Lista"
docker exec -u postgres "$PR" psql -d citas -Atc "select 'Último cambio guardado en la cinta: ' || coalesce(pg_last_xact_replay_timestamp() at time zone 'America/Lima', null)::text" 2>/dev/null || true
if [ -n "${CONSULTA:-}" ]; then
  docker exec -u postgres "$PR" psql -d citas -c "$CONSULTA"
fi
echo "Para mirar los datos:  docker exec -it $PR psql -U postgres -d citas"
echo "Al terminar:           $0 --borrar"
