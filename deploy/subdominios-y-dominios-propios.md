# Subdominios por empresa y dominios propios

Pasos para quien administra el servidor. **No se han hecho en el servidor.** Siguen las reglas del servidor compartido (no tocar los otros sistemas, `nginx -t` antes de recargar, nada de `apt upgrade` sin confirmar).

Hay dos niveles:

| Nivel | Ejemplo | Estado en el código | Qué falta en el servidor |
| --- | --- | --- | --- |
| 1 · Subdominio por empresa | `barberia-lopez.citaspro360.com` | Encendido | DNS comodín, certificado comodín, `server_name` comodín y variables |
| 2 · Dominio propio | `reservas.barberialopez.pe` | Listo pero apagado: es un complemento (`dominio-propio`) que nace **inactivo** y no está en ningún plan | Emisión de certificados por dominio (Caddy con «ask», o certbot por dominio) |

## Variables

`apps/api/.env`:

```
FRONTEND_URL=https://citaspro360.com
TENANT_ROOT_DOMAIN=citaspro360.com
TENANT_DOMAIN_CNAME=citaspro360.com
CORS_ALLOWED_ORIGINS=https://citaspro360.com,https://www.citaspro360.com
CORS_ALLOWED_PATTERNS=#^https://[a-z0-9-]+\.citaspro360\.com$#
SANCTUM_STATEFUL_DOMAINS=citaspro360.com,*.citaspro360.com
SESSION_DOMAIN=.citaspro360.com
```

- `TENANT_ROOT_DOMAIN` es el dominio padre. Si se deja vacío se toma el de `FRONTEND_URL`.
- `TENANT_RESERVED_SUBDOMAINS` (opcional) suma palabras a la lista fija que ninguna empresa puede usar (`www`, `api`, `app`, `staging`, `admin`, `cms`, `mail`, `blog`, etc., en `App\Support\TenantSites::RESERVED`).
- `TENANT_DOMAIN_CNAME` es a dónde apunta el CNAME del dominio propio de cada empresa. Vacío: el dominio padre.
- Los orígenes de los subdominios y de los dominios propios **verificados** se aceptan solos en CORS (middleware `AllowTenantSiteOrigins`); el patrón de `CORS_ALLOWED_PATTERNS` queda como respaldo.
- El panel entra con token (no con cookie), así que `SESSION_DOMAIN` y `SANCTUM_STATEFUL_DOMAINS` no cambian el ingreso de hoy; se dejan bien puestos para no romper nada si algún día se usa sesión por cookie.

`apps/web/.env.production`:

```
NEXT_PUBLIC_SITE_URL=https://citaspro360.com
TENANT_ROOT_DOMAIN=citaspro360.com
```

Después de cambiar variables: `php artisan config:cache` en la API y volver a compilar la web (lo hace `deploy/actualizar.sh`).

**Staging:** con `TENANT_ROOT_DOMAIN=staging.citaspro360.com` los subdominios serían `empresa.staging.citaspro360.com` y necesitan su propio comodín. Si no se quiere eso, basta no crear el DNS comodín de staging: la página por ruta sigue funcionando.

## Nivel 1 · Subdominio por empresa

### DNS comodín

En el proveedor del dominio, además de los registros de `citaspro360.com` y `www`:

```
*.citaspro360.com.   A   <IP del servidor>
```

Los subdominios con nombre propio (`staging`, `api`, etc.) siguen con su registro: un registro explícito gana sobre el comodín.

### Certificado comodín por DNS-01

Un certificado `*.citaspro360.com` **no se puede validar por HTTP-01** (el de webroot que usa hoy el sitio). Se valida con un registro TXT en el DNS, así que certbot necesita el complemento del proveedor de DNS y una clave de su API. Ejemplo con Cloudflare:

```
sudo apt install python3-certbot-dns-cloudflare
sudo install -m 600 /dev/null /etc/letsencrypt/cloudflare.ini
# dentro: dns_cloudflare_api_token = <token con permiso Zone:DNS:Edit solo de citaspro360.com>
sudo certbot certonly --dns-cloudflare --dns-cloudflare-credentials /etc/letsencrypt/cloudflare.ini \
  -d citaspro360.com -d '*.citaspro360.com' --cert-name citaspro360-comodin
```

La renovación la hace el mismo temporizador de certbot (`systemctl list-timers | grep certbot`); probar con `sudo certbot renew --dry-run`. Si el DNS está en un proveedor sin complemento de certbot, la alternativa es `acme.sh` con su `dns_api`, o mover solo la zona DNS a Cloudflare (gratis).

### Nginx

En el `server` del sitio:

```
server_name citaspro360.com www.citaspro360.com *.citaspro360.com;
ssl_certificate     /etc/letsencrypt/live/citaspro360-comodin/fullchain.pem;
ssl_certificate_key /etc/letsencrypt/live/citaspro360-comodin/privkey.pem;
```

En el `location /` que pasa a Next, mantener el host original, porque la web decide la empresa por él:

```
proxy_set_header Host $host;
proxy_set_header X-Forwarded-Host $host;
proxy_set_header X-Forwarded-Proto $scheme;
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
```

La última línea le dice a la web quién visita, para que cada persona tenga su propio cupo de consultas (ver `staging.md`).

`/api` sigue igual: la API vive en el dominio principal y cada subdominio la llama desde el navegador.

### Cómo comprobar

- `curl -sI https://<subdominio-de-una-empresa>.citaspro360.com/` responde 200 y muestra su página de reservas.
- `curl -s "https://citaspro360.com/api/public/sites?host=<subdominio>.citaspro360.com"` devuelve el `slug` de la empresa.
- `https://nadie.citaspro360.com/` da 404 y `https://www.citaspro360.com/` sigue mostrando el sitio comercial.

## Nivel 2 · Dominio propio de la empresa

### Cómo funciona en el sistema

1. La empresa escribe su dominio en **Configuración → Página de reservas → Dirección de tu página**. Se guarda en `tenant_domains` con una clave al azar.
2. La empresa crea dos registros donde compró el dominio:
   - `TXT  _reservas-verificacion.<su dominio>  reservas-verificacion=<clave>` (prueba que es suyo).
   - `CNAME  <su dominio>  <TENANT_DOMAIN_CNAME>` (hace que llegue a nuestro servidor).
3. Pulsa **Comprobar**: la API consulta el DNS y deja escrito qué falta. El dominio solo se activa cuando el TXT coincide; sin TXT nadie puede reclamar un dominio ajeno.
4. Desde ahí el dominio abre la página de reservas de esa empresa y pasa a ser su dirección principal para Google.

### Encenderlo

En la consola de la plataforma: **Complementos → Dominio propio**, ponerle precio y activarlo; o sumar el módulo **Dominio propio** al plan Empresarial. **No encenderlo hasta tener resuelta la emisión de certificados**, porque sin certificado el dominio abre con error de seguridad.

### Certificados por dominio: el punto «ask»

`GET /api/tls/ask?domain=<host>` responde **200** solo para el dominio principal, `www`, los subdominios de empresas activas y los dominios propios **verificados** de empresas que tienen el complemento; para todo lo demás, **404**. Sirve para que el servidor emita certificados solo a quien corresponde y no se pueda agotar el límite de Let's Encrypt con dominios inventados.

**Opción recomendada: Caddy delante, solo para dominios propios.** Nginx sigue atendiendo `citaspro360.com` y sus subdominios. Caddy escucha en 443 para el resto de nombres y pasa todo a nginx por dentro:

```
{
    on_demand_tls {
        ask http://127.0.0.1/api/tls/ask
    }
}

https:// {
    tls {
        on_demand
    }
    reverse_proxy 127.0.0.1:8080 {
        header_up Host {host}
        header_up X-Forwarded-Host {host}
        header_up X-Forwarded-Proto https
    }
}
```

Con dos programas en el mismo 443 hace falta que uno reparta: lo más simple es que **Caddy tome el 443** y pase a nginx (en `127.0.0.1:8080`) también `citaspro360.com` y sus subdominios con el certificado comodín, o que nginx use `ssl_preread` (módulo `stream`) para mandar a Caddy los nombres que no son de `citaspro360.com`. Decidirlo con quien administra el servidor compartido, porque toca los otros sistemas.

**Opción sin Caddy: certbot por dominio.** Una tarea cada 10 minutos que lista los dominios verificados y, para cada uno sin certificado, corre `certbot certonly --webroot` y agrega su `server` a nginx. Es más trabajo de mantener (un archivo por dominio) y por eso no es la recomendada.

### Operación continua

- Cada dominio es un certificado más que se renueva cada 60-90 días. Caddy lo hace solo; con certbot, el temporizador de siempre.
- Si una empresa quita el dominio o deja de pagar el complemento, el «ask» responde 404 y no se renueva; la página deja de abrir en ese dominio y sigue en su subdominio.
- Revisar una vez al mes los registros de Caddy (o `certbot certificates`) por renovaciones fallidas: casi siempre es una empresa que cambió su DNS.
