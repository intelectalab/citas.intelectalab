#!/bin/bash
set -uo pipefail

C="${CONTENEDOR:-citas-postgres-1}"
EST="${ESTADO_DIR:-/var/www/citas-db/estado}"
API="${API_DIR:-/var/www/citas/apps/api}"
PHP="${PHP_BIN:-php8.4}"
MODO="${1:-auto}"
HORA=$(TZ=America/Lima date +%H)
DIA=$(TZ=America/Lima date +%u)
HOY=$(TZ=America/Lima date +%F)

mkdir -p "$EST"

pgb() {
  docker exec -u postgres "$C" pgbackrest --stanza=citas "$@"
}

anotar() {
  echo "$(date -Is) $*"
}

hay_s3() {
  docker exec "$C" printenv PGBACKREST_REPO2_TYPE >/dev/null 2>&1
}

copiar() {
  local tipo="$1" falla=0
  anotar "Copia $tipo en este servidor: empieza"
  if pgb --repo=1 --type="$tipo" backup; then
    rm -f "$EST/copia-fallo"
    anotar "Copia $tipo en este servidor: lista"
  else
    echo "$HOY" > "$EST/copia-fallo"
    anotar "Copia $tipo en este servidor: FALLÓ"
    falla=1
  fi
  if hay_s3; then
    anotar "Copia $tipo fuera del servidor: empieza"
    if pgb --repo=2 --type="$tipo" backup; then
      rm -f "$EST/copia-s3-fallo"
      anotar "Copia $tipo fuera del servidor: lista"
    else
      echo "$HOY" > "$EST/copia-s3-fallo"
      anotar "Copia $tipo fuera del servidor: FALLÓ"
      falla=1
    fi
  fi
  return $falla
}

ultima_copia_horas() {
  local stop
  stop=$(pgb --repo="${1:-1}" info --output=json 2>/dev/null | grep -o '"stop":[0-9]*' | tail -n 1 | cut -d: -f2)
  [ -n "$stop" ] || { echo 9999; return; }
  echo $(( ( $(date +%s) - stop ) / 3600 ))
}

avisar() {
  local texto="$1"
  if [ "$(cat "$EST/aviso-enviado" 2>/dev/null)" = "$HOY" ]; then
    return
  fi
  if sudo -u citas -H "$PHP" "$API/artisan" pitr:aviso "$texto"; then
    echo "$HOY" > "$EST/aviso-enviado"
    anotar "Aviso enviado por correo"
  else
    anotar "No se pudo enviar el aviso por correo"
  fi
}

revisar() {
  local problema=""
  if ! pgb check; then
    problema="la copia de los cambios minuto a minuto no se está guardando (pgbackrest check falló)"
  elif [ -f "$EST/copia-fallo" ]; then
    problema="la copia de la noche del $(cat "$EST/copia-fallo") falló"
  elif [ "$(ultima_copia_horas 1)" -gt 48 ]; then
    problema="la última copia completa o de diferencias tiene más de 48 horas"
  elif hay_s3 && [ -f "$EST/copia-s3-fallo" ]; then
    problema="la copia de la noche del $(cat "$EST/copia-s3-fallo") no llegó fuera del servidor (S3)"
  elif hay_s3 && [ "$(ultima_copia_horas 2)" -gt 48 ]; then
    problema="la última copia fuera del servidor (S3) tiene más de 48 horas"
  fi

  if [ -z "$problema" ]; then
    echo 0 > "$EST/fallas-seguidas"
    anotar "Revisión: todo bien"
    return 0
  fi

  local n
  n=$(( $(cat "$EST/fallas-seguidas" 2>/dev/null || echo 0) + 1 ))
  echo "$n" > "$EST/fallas-seguidas"
  anotar "Revisión: FALLA ($n día(s) seguidos): $problema"
  if [ "$n" -ge 2 ]; then
    avisar "En el servidor, $problema. Lleva $n días seguidos. Revisar /var/log/citas-pitr.log."
  fi
  return 1
}

case "$MODO" in
  auto)
    if [ "$HORA" = "02" ]; then
      if [ "$DIA" = "7" ]; then copiar full; else copiar diff; fi
    elif [ "$HORA" = "09" ]; then
      revisar
    fi
    ;;
  completa) copiar full ;;
  diferencias) copiar diff ;;
  revisar) revisar ;;
  info) pgb info ;;
  *)
    echo "Uso: copia.sh [auto|completa|diferencias|revisar|info]"
    exit 1
    ;;
esac
