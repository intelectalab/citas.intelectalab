# Entorno de pruebas previas (staging) y despliegue automático

Esta guía deja todo listo para que GitHub despliegue solo. **Mientras no se creen los secretos, el flujo no hace nada** (termina en verde y dice qué falta). Nada de esto se ha encendido todavía.

## Cómo funciona

| Qué pasa | Qué hace GitHub (`.github/workflows/despliegue.yml`) |
|---|---|
| Se sube algo a la rama `staging` | Despliega en staging, corre los recorridos en el navegador contra staging, mide la carga (k6) y la velocidad de la web con Lighthouse (ver abajo). |
| Se crea una etiqueta que empieza con `v` (por ejemplo `v1.0.0`) | Despliega en producción **después de que alguien lo apruebe** en GitHub. |
| Botón «Run workflow» en Actions | Permite elegir staging o producción a mano. |

Cada despliegue corre en el servidor `deploy/desplegar.sh`, que hace lo mismo que el `actualizar.sh` de siempre:

1. Copia de la base (`pg_dump`) en `/var/backups/<base>/` y guarda junto a ella qué versión del código había.
2. Trae el código de la versión exacta que se aprobó.
3. API: `composer install --no-dev`, `artisan migrate --force`, `artisan optimize:clear`.
4. Web: `npm ci`, `npm run build` y reinicio del servicio de supervisor.
5. Comprueba que `<url>/api/modules` responda.

Si cualquier paso falla, **vuelve solo al código anterior** y reconstruye la web. Si alguna migración ya había corrido, la copia del paso 1 queda lista para `deploy/vuelta-atras.sh`.

## Secretos que hay que crear en GitHub

GitHub → el repositorio → Settings → Secrets and variables → Actions.

### Secretos (pestaña «Secrets»)

| Nombre exacto | Qué va | Obligatorio |
|---|---|---|
| `STAGING_SSH_HOST` | Dirección del servidor de staging (por ejemplo la IP del VPS) | Sí, para staging |
| `STAGING_SSH_USER` | Usuario con el que GitHub entra por SSH | Sí, para staging |
| `STAGING_SSH_KEY` | Llave privada SSH (una nueva, solo para despliegues) | Sí, para staging |
| `STAGING_SSH_KNOWN_HOSTS` | Huella del servidor: salida de `ssh-keyscan -H <servidor>` | Sí, para staging |
| `STAGING_SSH_PORT` | Puerto SSH si no es 22 | No |
| `STAGING_CARGA_EMAIL` | Correo de una cuenta de prueba en staging para medir agenda y cobro | No |
| `STAGING_CARGA_PASSWORD` | Su contraseña | No |
| `STAGING_BASIC_AUTH` | `usuario:contraseña` del candado de nginx de staging, para que Lighthouse pueda entrar | Solo si staging tiene `auth_basic` en la web |
| `PROD_SSH_HOST` | Dirección del servidor de producción | Sí, para producción |
| `PROD_SSH_USER` | Usuario SSH de producción | Sí, para producción |
| `PROD_SSH_KEY` | Llave privada SSH de producción | Sí, para producción |
| `PROD_SSH_KNOWN_HOSTS` | Huella del servidor de producción | Sí, para producción |
| `PROD_SSH_PORT` | Puerto SSH si no es 22 | No |

### Variables (pestaña «Variables»)

| Nombre exacto | Valor por defecto si no se crea | Para qué |
|---|---|---|
| `STAGING_URL` | (ninguno) | Dirección de staging, por ejemplo `https://staging.citaspro360.com`. Sin ella no se corren recorridos ni carga. |
| `STAGING_API_URL` | `<STAGING_URL>/api` | Solo si la API está en otro dominio. |
| `STAGING_APP_DIR` | `/var/www/citas-staging` | Carpeta del sistema en el servidor. |
| `STAGING_APP_USER` | `citas` | Usuario que corre PHP y la web. |
| `STAGING_DB_NAME` | `citas_staging` | Base de datos de staging (debe terminar en `_staging`). |
| `STAGING_WEB_SERVICE` | `citas-web-staging` | Programa de supervisor de la web. |
| `STAGING_PHP_BIN` | `php8.4` | PHP que usa el sistema. |
| `STAGING_CARGA_SLUG` | `bella-aura` | Empresa de muestra con la que se mide la carga. |
| `PROD_URL` | (ninguno) | Dirección de producción. |
| `PROD_APP_DIR` | `/var/www/citas` | |
| `PROD_APP_USER` | `citas` | |
| `PROD_DB_NAME` | `citas` | |
| `PROD_WEB_SERVICE` | `citas-web` | |
| `PROD_HABILITADO` | (ninguno) | Escribir `si` **solo después** de crear el entorno `produccion` con aprobación (abajo). Sin esto, producción nunca se despliega. |

### Aprobación manual para producción

GitHub → Settings → Environments → New environment → `produccion` → «Required reviewers»: elegir quién aprueba. Opcional: «Deployment branches and tags» → solo etiquetas `v*`. Crear también el entorno `staging` (sin aprobación).

## Montar staging en el servidor (subdominio `staging`)

Pasos para quien administra el servidor. **No se han hecho.** Siguen las reglas del servidor compartido (no tocar los otros sistemas, `nginx -t` antes de recargar).

1. DNS: registro `A` de `staging.citaspro360.com` hacia el servidor.
2. Copia del código: `git clone` del repositorio en `/var/www/citas-staging` (dueño `citas`), rama `staging`.
3. Base: `createdb -O citas citas_staging` (PostgreSQL). Solo datos de muestra: `php8.4 artisan migrate --force` y `php8.4 artisan db:seed --force`. **Nunca copiar ahí datos reales de clientes.**
4. `apps/api/.env`: copiar el de producción y cambiar `APP_URL`, `FRONTEND_URL`, `DB_DATABASE=citas_staging`, `APP_ENV=staging`, correo en modo de prueba y todas las integraciones en modo simulado (sin claves reales).
5. `apps/web/.env.production`: `NEXT_PUBLIC_API_URL=https://staging.citaspro360.com/api`, `NEXT_PUBLIC_SITE_URL=https://staging.citaspro360.com` y `HIDE_FROM_SEARCH_ENGINES=true` (ver «Que Google no muestre staging»).
6. Web en otro puerto (por ejemplo 3101) con su propio programa de supervisor:

```ini
[program:citas-web-staging]
directory=/var/www/citas-staging/apps/web
command=/usr/bin/npm run start -- -p 3101
user=citas
autostart=true
autorestart=true
environment=NODE_ENV="production"
stdout_logfile=/var/log/citas-web-staging.log
redirect_stderr=true
```

7. Nginx: copiar `citas.conf` como `citas-staging.conf`, cambiar `server_name`, la carpeta `root` de la API (`/var/www/citas-staging/apps/api/public`) y el `proxy_pass` a `127.0.0.1:3101`. Certificado con certbot por webroot (como el sitio actual). Proteger staging con usuario y contraseña de nginx (`auth_basic`) para que no lo indexe Google, **excepto** `/api` si se quiere correr los recorridos desde GitHub.
8. Llave de despliegue: generar una llave nueva (`ssh-keygen -t ed25519 -f despliegue`), poner la pública en `~/.ssh/authorized_keys` del usuario que usará GitHub y la privada en el secreto `STAGING_SSH_KEY`.
9. Cron del programador de tareas de staging en el crontab de `citas` (igual que producción, con la carpeta de staging).

### Que Google no muestre staging

En `apps/web/.env.production` **de staging**:

```
HIDE_FROM_SEARCH_ENGINES=true
```

Después, reiniciar la web (`supervisorctl restart citas-web-staging`). Hace dos cosas: `robots.txt` responde `Disallow: /` y todas las páginas llevan la cabecera `X-Robots-Tag: noindex, nofollow`.

- Viene apagada: sin la variable, el sitio se comporta como siempre. Valores que la encienden: `true`, `1`, `si`.
- **Nunca ponerla en el servidor real.** Todo el sitio, también las fichas y las páginas de reservas de las empresas, desaparecería de Google.
- No depende de `APP_ENV`, a propósito: el servidor real funciona hoy con `APP_ENV=staging`.
- Con la variable encendida, Lighthouse baja la nota de SEO. Es lo esperado.

Comprobar:

```bash
curl -s https://staging.citaspro360.com/robots.txt
curl -sI https://staging.citaspro360.com/ | grep -i x-robots-tag
```

En el sitio real, el segundo comando no debe mostrar nada.

### Cupo de consultas por visitante (nginx)

Las fichas y el buscador piden los datos a la API desde el servidor web. Para que cada visitante tenga su propio cupo, nginx debe decirle a la web quién visita. En el `location /` que pasa a Next, en staging y en el sitio real:

```
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
```

La web usa solo la última dirección, la que agrega nginx, y la API acepta ese dato solo si la consulta sale del mismo servidor. Sin esa línea, un visitante podría escribir la dirección que quiera. Si algún día la web y la API pasan a servidores distintos, el cupo vuelve a ser uno solo para toda la web y hay que revisar `VisitorIp.php`.

### Velocidad de la web (Lighthouse CI)

Tras cada despliegue a staging, el trabajo «Velocidad de la web en staging» mide la portada, `/precios` y `/rubros` como un celular de gama media (3 pasadas, se toma la del medio). Los umbrales están en `.lighthouserc.yml` y, si alguno se pasa, el flujo queda en rojo:

| Métrica del kit (SEO-04) | Qué mide Lighthouse en laboratorio | Límite |
|---|---|---|
| LCP < 2,5 s | Largest Contentful Paint | 2 500 ms |
| CLS < 0,1 | Cumulative Layout Shift | 0,1 |
| INP < 200 ms | Total Blocking Time (TBT) | 200 ms |

INP solo se mide con personas reales tocando la página; en una prueba automática no hay toques, por eso Lighthouse usa TBT, que mide lo mismo de fondo: cuánto rato el navegador queda ocupado y no podría responder. Google recomienda TBT ≤ 200 ms como equivalente de laboratorio. El INP real se ve después en Search Console (Core Web Vitals) con visitas de verdad.

Si falta la variable `STAGING_URL`, el trabajo no mide nada y deja un aviso amarillo; no pone el flujo en rojo. Los informes completos quedan como artefacto `lighthouse-staging` (30 días).

La velocidad también se mide sin staging: el flujo `recorridos.yml` la revisa en una copia temporal después de los recorridos (informe `informe-velocidad`). En una computadora, desde la carpeta `e2e`: `node run.mjs --solo-velocidad`.

Para medir staging desde una computadora (carpeta del repositorio):

```powershell
npx --yes @lhci/cli@0.17 autorun --config=.lighthouserc.yml --collect.url=https://staging.citaspro360.com/ --collect.url=https://staging.citaspro360.com/precios
```

### Recorridos contra staging desde una computadora

```bash
# en el servidor de staging (por SSH), crea las cuentas de prueba:
cd /var/www/citas-staging/apps/api && sudo -u citas -H env E2E_STAGING=si php8.4 ../../e2e/support/prepare.php > /tmp/data.json
# en tu computadora, copia ese archivo a e2e/.cache/data.json y luego, dentro de la carpeta e2e:
BASE_URL=https://staging.citaspro360.com node run.mjs --remote
```

`prepare.php` cambia la contraseña de las cuentas de muestra y abre el horario del día de la barbería de muestra: por eso solo acepta bases que terminen en `_test`, `_demo` o `_staging` (esta última solo con `E2E_STAGING=si`).

## Vuelta atrás (probada en local)

- Solo el código: `CONFIRMAR=si bash deploy/vuelta-atras.sh /var/backups/citas/citas_<fecha>.dump --solo-codigo`
- Código y base: `CONFIRMAR=si bash deploy/vuelta-atras.sh /var/backups/citas/citas_<fecha>.dump` (antes guarda una copia de cómo estaba).
- Simulacro de restauración en una base aparte: `sudo -u postgres bash deploy/simulacro-restauracion.sh citas` (crea `citas_simulacro`, compara tabla por tabla y la borra; `BACKUP_DIR` elige dónde guarda la copia).
