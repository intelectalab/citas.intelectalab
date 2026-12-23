# Aislamiento y colas (Actualización 2.0, correcciones 2 y 4)

Pasos para el servidor, en orden. Desde el 2026-12-18 el servidor es el nuevo (109.199.110.100); licoria solo redirige y ahí ya no se despliega. Cada script se puede correr más de una vez. Todos van en el servidor, como el usuario de siempre con `sudo`, desde la copia del código:

```bash
ssh root@109.199.110.100
cd /var/www/citas/deploy/base-docker
```

Antes: actualizar el código con `deploy/actualizar.sh` (trae `predis`, el comando `db:aislamiento` y `colas:revisar`).

## 1. La aplicación entra con un rol sin poder sobre las tablas

```bash
sudo ./rol-app.sh
```

Qué hace:

1. Crea la clave de `app_user` en `/home/citas/.citas-app-db-password` (solo la lee `citas`).
2. Crea o ajusta el rol `app_user` en la base `citas` del contenedor: `LOGIN NOSUPERUSER NOBYPASSRLS`, dueño de nada, solo `SELECT/INSERT/UPDATE/DELETE` en las tablas y `USAGE` en las secuencias, y lo mismo para las tablas que creen las migraciones futuras (`ALTER DEFAULT PRIVILEGES FOR ROLE citas`). El SQL está en `initdb/rol-app.psql`.
3. Prueba entrando como `app_user` que no puede `ALTER TABLE ... DISABLE ROW LEVEL SECURITY` ni `DROP POLICY`. Si pudiera, se detiene sin cambiar nada.
4. Cambia `apps/api/.env`: `DB_USERNAME=app_user` y su clave; el rol anterior (`citas`) pasa a `DB_MIGRATE_USERNAME` y `DB_MIGRATE_PASSWORD`, que usan solo `migrate`, `db:seed`, `db:demo` y `schema:dump`. Guarda el `.env` anterior como `.env.antes-de-app_user`.
5. Corre `php8.4 artisan db:aislamiento`. Si la revisión falla, vuelve al `.env` anterior.

Para revisarlo después: `cd /var/www/citas/apps/api && sudo -u citas php8.4 artisan db:aislamiento`.

Para deshacerlo: `sudo cp -p /var/www/citas/apps/api/.env.antes-de-app_user /var/www/citas/apps/api/.env` y `sudo -u citas php8.4 artisan optimize:clear`.

En una instalación nueva (`instalar.sh` con base vacía), `initdb/10-citas.sh` ya crea `app_user` si el `.env` de la base trae `CITAS_APP_DB_PASSWORD` (`rol-app.sh` lo anota).

## 2. Colas en Redis, con una cola de prioridad alta

```bash
sudo ./colas.sh
```

Qué hace:

1. Anota `REDIS_PASSWORD` y `REDIS_PUERTO=6390` en `/var/www/citas-db/.env`.
2. Enciende Redis en Docker (`docker compose --profile colas up -d redis`), solo en `127.0.0.1:6390`, con clave, guardado en disco (`appendonly`) y 256 MB como máximo.
3. En `apps/api/.env`: `QUEUE_CONNECTION=redis`, `QUEUE_SUPERVISED=true`, `REDIS_CLIENT=predis` (no hace falta instalar nada en PHP), `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_PREFIX=citas_`. Guarda el anterior como `.env.antes-de-redis`.
4. (Solo donde los trabajadores corren con Supervisor. En el servidor nuevo son los servicios `cola-alta`, `cola-mensajes` y `cola-general` de `/var/www/citas-app`, en Docker.) Instala `deploy/supervisor/citas-colas.conf` en `/etc/supervisor/conf.d/` y aparta (renombra con `.antes-de-redis`) cualquier archivo que ya tuviera programas `citas-cola-*`. Solo recarga esos programas; no reinicia los de otros sistemas.
5. Termina los trabajos que quedaban en la cola vieja de la base de datos.

Colas y trabajadores:

| Cola | Qué lleva | La atiende |
|---|---|---|
| `high` (Comprobantes y pagos) | Envío de boletas y facturas al proveedor, comprobantes de los planes a SUNAT, reintento de avisos de pago de Culqi, Mercado Pago e Izipay | `citas-cola-alta` (solo esta), y primero `citas-cola-general` y, al final, `citas-cola-mensajes` |
| `messages` | Mensajes y recordatorios | `citas-cola-mensajes` (2) |
| `default`, `webhooks`, `reports` | General, avisos a otros sistemas, reportes y respaldos | `citas-cola-general` |

La consola de la plataforma (Trabajos en segundo plano) lee Redis. Para revisarlo: `cd /var/www/citas/apps/api && sudo -u citas php8.4 artisan colas:revisar`.

Horizon no se instala: se descartó el 2026-12-15. Las colas se ven, se reintentan y se borran en la consola de la plataforma (ver INF-01 en `docs/desviaciones-del-kit.md`).

## 3. Copia de la base fuera del servidor

Ya está hecha en código. Falta solo guardar las claves S3 en la consola (Integraciones → almacenamiento de respaldos) y volver a correr `sudo ./instalar.sh`, que crea `s3.env` para la copia continua.

Con las claves:

- Cada noche (`copia.sh`, por cron) la copia completa o de diferencias de toda la base se guarda en este servidor **y en S3** (`--repo=2`, cifrada). Antes solo iba a este servidor; a S3 llegaban solo los cambios minuto a minuto, que sin una copia completa allá no alcanzan para restaurar.
- La revisión de las 9 a. m. avisa por correo si la copia de S3 falló o tiene más de 48 horas.
- Además, cada noche (`tenants:backup`) los respaldos de cada empresa y de la plataforma suben al mismo S3 (30 días), con sus archivos: fichas, logos, fotos, comprobantes de pago, WhatsApp, soporte e imágenes del blog y del sitio.
- Antes de confiar en esas copias, guardar las claves fuera del servidor: «Guardar las claves fuera del servidor» en `deploy/salida-a-produccion.md`.

`actualizar.sh` y `desplegar.sh` siguen guardando su copia de antes de actualizar solo en este servidor: es para volver atrás rápido, no la copia de seguridad diaria. `desplegar.sh` ahora copia la base del contenedor (antes copiaba la base vieja). Los dos reinician los trabajadores de la cola al final (`queue:restart`).
