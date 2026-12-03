# ErpSaas: guía de desarrollo

Sistema de citas, ventas y gestión para negocios de servicios. Un solo repositorio con tres partes:

| Carpeta | Qué es |
|---|---|
| `apps/api` | API en Laravel 12 (PHP 8.3 o más nuevo) con PostgreSQL 17 |
| `apps/web` | Web en Next.js 16, React 19, TypeScript y Tailwind 4 |
| `packages/contracts` | Contratos de la API (OpenAPI) y los tipos de TypeScript que salen de ellos |
| `e2e` | Recorridos de pantalla con Playwright |

## Lo que necesitas instalado

- Docker (para la base de datos, Redis, el correo de pruebas y el almacenamiento de archivos)
- PHP 8.3 o más nuevo con las extensiones `pdo_pgsql`, `pgsql`, `mbstring`, `intl`, `gd`, `zip` y `bcmath`
- Composer 2
- Node.js 22 y npm

## Primera vez

Todo se escribe en una terminal, dentro de la carpeta del proyecto.

```bash
npm run docker          # levanta PostgreSQL, Redis, Mailpit y MinIO
npm run setup           # instala lo de la web y lo de la API
cd apps/api
cp .env.example .env    # en Windows: copy .env.example .env
php artisan key:generate
php artisan migrate --seed
cd ../..
npm run dev             # API, web, colas y tareas programadas a la vez
```

Queda así:

| Qué | Dirección |
|---|---|
| Web | http://localhost:3000 |
| API | http://localhost:8000/api |
| Correo de pruebas (Mailpit) | http://localhost:8026 |
| Archivos (consola de MinIO) | http://localhost:9001 (usuario `erpsaas`, clave `erpsaas-local-123`) |

## Servicios de Docker

`docker-compose.yml` trae:

- **postgres** (puerto 5432): base `erp_saas`, usuario `postgres`, clave `postgrespassword`. Las extensiones `pgcrypto`, `citext` y `btree_gist` las instala `php artisan migrate`.
- **redis** (puerto 6380 en su computadora).
- **mailpit** (SMTP en 1026, pantalla en 8026): atrapa todos los correos; ninguno sale a internet.
- **minio** (API S3 en 9010, consola en 9011) y **minio-bucket**, que crea el balde `erp-saas` la primera vez.

### Usar el correo de pruebas

En `apps/api/.env`:

```
MAIL_MAILER=smtp
MAIL_HOST=127.0.0.1
MAIL_PORT=1026
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_SCHEME=null
```

Los correos se ven en http://localhost:8026.

### Usar el almacenamiento S3 local

En `apps/api/.env`:

```
FILESYSTEM_DISK=s3
AWS_ACCESS_KEY_ID=erpsaas
AWS_SECRET_ACCESS_KEY=erpsaas-local-123
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=erp-saas
AWS_ENDPOINT=http://127.0.0.1:9010
AWS_USE_PATH_STYLE_ENDPOINT=true
AWS_URL=http://127.0.0.1:9010/erp-saas
```

Para producción se usan las mismas variables con los datos del proveedor:

- **Amazon S3**: `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION` (por ejemplo `us-east-1`), `AWS_BUCKET`; deja `AWS_ENDPOINT` vacío y `AWS_USE_PATH_STYLE_ENDPOINT=false`.
- **Cloudflare R2**: `AWS_ACCESS_KEY_ID` y `AWS_SECRET_ACCESS_KEY` (del token de R2), `AWS_DEFAULT_REGION=auto`, `AWS_BUCKET`, `AWS_ENDPOINT=https://<id-de-cuenta>.r2.cloudflarestorage.com`, `AWS_USE_PATH_STYLE_ENDPOINT=true`.

## Comandos desde la raíz

| Comando | Qué hace |
|---|---|
| `npm run dev` | Arranca API, web, el trabajador de colas y las tareas programadas |
| `npm run docker` / `npm run docker:down` | Levanta o detiene los servicios de Docker |
| `npm run migrate` | Aplica las migraciones en la base de `.env` |
| `npm run test` | Pruebas de la API (Pest) y revisión de tipos de la web |
| `npm run contracts` | Vuelve a generar los tipos desde los contratos OpenAPI |
| `npm run contracts:check` | Falla si los tipos no están al día con los contratos (lo corre la integración continua) |

## Contratos y tipos

- `apps/api/openapi/openapi.yaml`: contrato de la API pública `/api/v1` (lo publica la API en su documentación).
- `packages/contracts/openapi/panel.yaml`: contrato de las respuestas que usa el panel, empezando por errores del sistema, colas y el formato común de error.
- `npm run contracts` genera `packages/contracts/src/api-v1.ts` y `packages/contracts/src/panel.ts`. La web los usa con `import type { PanelSchemas } from '@/types/panel'`.

Al cambiar una respuesta del panel: actualiza `panel.yaml`, corre `npm run contracts` y usa el tipo nuevo en la pantalla. Si se olvida, la integración continua falla.

## Formato de los errores de la API

Toda respuesta de error trae, además de `message` (y `errors` en la validación, como siempre):

```json
{
  "message": "Esa cita necesita al menos 2 horas de anticipación.",
  "error": {
    "code": "RULE_VIOLATION",
    "message": "Esa cita necesita al menos 2 horas de anticipación.",
    "rule": "booking.min_notice",
    "request_id": "0b6c0f0e-..."
  }
}
```

Cada respuesta lleva la cabecera `X-Request-Id`. El mismo identificador queda en los registros, en la consola (Errores del sistema) y en el aviso por correo o Sentry.

## Colas y tareas programadas

Colas: `default`, `messages`, `invoices`, `webhooks` y `reports`. Cada trabajo se reintenta hasta 5 veces, esperando 30 s, 2 min, 10 min y 30 min. Los que fallan del todo aparecen en la consola, en **Trabajos en segundo plano**, con botón para reintentar o quitar.

- Sin `QUEUE_SUPERVISED=true` los trabajos se hacen al terminar cada respuesta, como hasta ahora, y no hace falta ningún proceso aparte.
- Con `QUEUE_SUPERVISED=true` (y `QUEUE_CONNECTION=database` o `redis`) hay que tener encendidos los trabajadores. En un servidor Linux con Supervisor, un programa por cola da a cada una su propia concurrencia, por ejemplo:

```
[program:citas-cola-mensajes]
command=php8.4 /var/www/citas/apps/api/artisan queue:work --queue=messages --tries=5 --sleep=3
numprocs=2
process_name=%(program_name)s_%(process_num)02d
user=citas
autorestart=true

[program:citas-cola-general]
command=php8.4 /var/www/citas/apps/api/artisan queue:work --queue=invoices,webhooks,reports,default --tries=5 --sleep=3
numprocs=1
process_name=%(program_name)s_%(process_num)02d
user=citas
autorestart=true
```

Las tareas programadas necesitan `php artisan schedule:run` cada minuto (cron) o `php artisan schedule:work` en desarrollo.

## Monitoreo de errores

- Aviso por correo a los administradores de la plataforma: se configura en la consola, en Errores del sistema → Avisos y Sentry.
- Sentry: pega el DSN en esa misma pantalla, o pon `SENTRY_DSN=https://<clave>@<org>.ingest.sentry.io/<proyecto>` en `apps/api/.env`. Sin DSN no se envía nada.

## Pruebas

```bash
cd apps/api
php vendor/bin/pest
```

Las pruebas solo corren en una base cuyo nombre termina en `_test` (por defecto `erp_saas_test`, se crea sola).
