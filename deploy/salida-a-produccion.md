# Lista de verificación para la salida a producción

Se revisa antes de abrir el sistema a la primera empresa real (historia QA-9 del kit). Cada punto dice cómo comprobarlo. Las marcadas **[Dirección]** son decisiones del negocio que el equipo técnico no puede tomar: quedan **pendientes** hasta que la dirección responda.

## 1. Decisiones abiertas (docs/14 del kit)

| Punto | Estado |
|---|---|
| **[Dirección]** A-06: precios finales de los planes y complementos (se cambian en Consola → Planes, sin tocar código) | Pendiente |
| **[Dirección]** A-08: videollamada (enlace fijo por profesional o proveedor integrado) | Pendiente |
| **[Dirección]** A-09: calendario (solo salida iCal o dos vías) | Pendiente |
| **[Dirección]** A-10: plazos de conservación de fichas por rubro | Pendiente |
| **[Dirección]** A-11: qué se migra de otros sistemas. El sistema ya trae la herramienta (Empresa → Traer tus datos de otro sistema: clientes, servicios, profesionales, citas, saldos y puntos) | Pendiente la decisión; herramienta lista |
| **[Dirección]** A-12: marca blanca y dominio propio por empresa | Pendiente |
| **[Dirección]** Dónde se aloja producción (docs/14 dice AWS São Paulo; desde el 2026-12-18 corre en el servidor nuevo, 109.199.110.100, con el dominio citaspro360.com; licoria solo redirige) y, por tanto, el flujo transfronterizo de datos a declarar ante la ANPD | Pendiente |
| **[Dirección]** Qué clientes ve recepción, oferta para quedarse (50/30 %), complementos o plan a medida, roles Marketing y Almacén, precio anual | Pendiente (se deja el comportamiento actual) |

## 2. Documentos legales

| Punto | Estado |
|---|---|
| **[Dirección]** Contrato de servicio que diga que la plataforma es encargada del tratamiento y cada empresa es titular de su banco de datos | Pendiente |
| **[Dirección]** Política de privacidad de la plataforma y términos de uso revisados por un abogado (la web comercial ya tiene páginas en `/legal`) | Pendiente |
| **[Dirección]** Procedimiento de respuesta a incidentes de datos personales: quién decide, plazo y aviso a las empresas | Pendiente (ver `Documentación/Avances/Datos personales - evidencia 2026-12-01.md`) |
| Libro de Reclamaciones de la plataforma y de cada empresa | Hecho en el sistema |

## 3. Servidor y configuración

| Punto | Cómo se comprueba |
|---|---|
| `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY` propia | `php8.4 artisan about` en el servidor. **Hoy el servidor real tiene `APP_ENV=staging`**: antes de cambiarlo, poner en el `.env` `SECURITY_HSTS=true`, `PAYMENTS_SIMULATION=false` y `WHATSAPP_SIMULATE=false` para que nada dependa de esa palabra |
| `.env` y `APP_KEY` guardados fuera del servidor | Seguir «Guardar las claves fuera del servidor», más abajo, y anotar la fecha |
| Nginx no guarda lo que se escribe en los buscadores | Aplicado el 2026-12-28: `deploy/nginx/registro-sin-busquedas.md` |
| HTTPS con certificado vigente y renovación automática | `certbot certificates` |
| Correo de la plataforma configurado y probado | Consola → Integraciones → probar |
| Integraciones con claves reales solo en producción; en staging, modo simulado | Consola y Configuración de cada empresa |
| Programador de tareas (cron) corriendo | `crontab -l -u citas` muestra `schedule:run` |
| Copia diaria fuera del servidor (almacenamiento tipo S3) | Lista en el código: base completa minuto a minuto y respaldos de cada empresa y de la plataforma, con sus archivos. **[Dirección]** contratar el almacenamiento; falta guardar sus claves en la consola y correr `instalar.sh` (ver `deploy/aislamiento-y-colas.md`, punto 3). Se comprueba en Consola → Respaldos, que muestra la última copia subida |
| Disco y copias cifrados en reposo | Lo confirma quien administra el servidor |
| Alertas de caída (monitor externo a `/api/modules`) y de errores (Consola → Errores del sistema; Sentry opcional con `SENTRY_DSN`) | Probar apagando la web en staging |

### Guardar las claves fuera del servidor

**Por qué.** La copia que se guarda fuera del servidor va cifrada, y las llaves para abrirla están *dentro* del servidor. Si el servidor se pierde y nadie tiene esas llaves, la copia existe pero no se puede abrir: se pierde todo. Es como guardar una caja fuerte en otra casa y dejar la única llave en la casa que se quemó.

**Qué hay que guardar.** Son tres archivos y no se repiten entre sí:

| Archivo en el servidor | Qué tiene | Sin él |
|---|---|---|
| `/var/www/citas/apps/api/.env` | `APP_KEY` y las demás claves de la aplicación | No se abren los respaldos de las empresas ni de la plataforma, ni las claves de pasarelas, correo y WhatsApp guardadas en la base |
| `/var/www/citas-db/s3.env` (aparece al encender la copia externa) | `PGBACKREST_REPO2_CIPHER_PASS` | No se abre la copia continua de la base completa |
| `/var/www/citas-db/.env` | Claves de la base y de Redis | Se pueden crear otras; guardarlo ahorra tiempo |

**Dónde.** En un gestor de contraseñas (Bitwarden, 1Password, KeePass) como nota segura o archivo adjunto, con acceso para dos personas de confianza. Además, la línea `APP_KEY` impresa en un sobre cerrado, fuera de la oficina. **Nunca** en el mismo almacenamiento de las copias, en GitHub, por correo ni por WhatsApp.

**Cómo.**

1. Abrir los archivos por SSH, desde la computadora de quien administra el servidor (109.199.110.100):

```bash
sudo less /var/www/citas/apps/api/.env
```

2. Copiar todo el contenido al gestor de contraseñas, con el nombre «CitasPro360 · .env de la API» y la fecha. Repetir con los otros dos archivos. No dejar copias sueltas en el escritorio ni en Descargas.
3. Repetirlo **cada vez que cambie** una clave. Si se cambia `APP_KEY`, la anterior se guarda también y se pone en `APP_PREVIOUS_KEYS`: las copias hechas con ella la necesitan 30 días más.

**Cómo comprobar que lo guardado es lo correcto.** Se compara una huella, no la clave. La huella no sirve para abrir nada.

1. En el servidor:

```bash
sudo grep '^APP_KEY=' /var/www/citas/apps/api/.env | cut -d= -f2- | tr -d '"\r\n' | sha256sum
```

2. En la computadora, en PowerShell. Pide la clave guardada (la que empieza con `base64:`) sin mostrarla:

```powershell
$k = Read-Host 'APP_KEY guardada' -AsSecureString; $t = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($k)); ([BitConverter]::ToString([Security.Cryptography.SHA256]::Create().ComputeHash([Text.Encoding]::UTF8.GetBytes($t))) -replace '-').ToLower(); Remove-Variable k, t
```

3. Las dos huellas deben ser iguales. Si no lo son, se copió mal: volver a guardarla.

**La prueba de verdad**, una vez cada tres meses y en una instalación aparte con la base vacía (nunca en el servidor real, porque restaurar cambia los datos). Primero solo mirar la lista:

```bash
php8.4 artisan backups:restore-from-copy --list
```

La columna «Se abre con» dice qué clave abre cada copia. La columna «Archivos» debe decir «cifrados»: si dice «sin cifrar (copia antigua)», se subió antes de que se cifraran los archivos y el respaldo de la noche la cifra. Después se restaura una copia con `--id=<número>` y `--key=<clave guardada>`, y se revisa que abran una ficha con foto y el logo. Anotar aquí la fecha.

| Fecha | Qué se hizo | Quién |
|---|---|---|
| | | |

## 4. Despliegue y vuelta atrás

| Punto | Estado |
|---|---|
| Flujo de GitHub `despliegue.yml` con staging automático y producción con aprobación | Listo en el repositorio; falta crear secretos (ver `deploy/staging.md`) |
| Entorno staging en `staging.citaspro360.com` | Guía lista; falta montarlo |
| Vuelta atrás automática si un despliegue falla | `deploy/desplegar.sh` |
| Vuelta atrás manual a una copia | `deploy/vuelta-atras.sh` |
| **Simulacro de restauración** | Hecho en local el 2026-12-01 con `deploy/simulacro-restauracion.sh` sobre una base de muestra: 172 tablas y 16 118 filas iguales tras restaurar, 88 migraciones, en 33 s. Repetirlo en el servidor con la base real una vez al mes y anotar la fecha aquí. |

## 5. Calidad

| Punto | Cómo se comprueba |
|---|---|
| Pruebas de la API en verde | GitHub → Actions → Pruebas |
| Recorridos en el navegador en verde (escritorio y celular, por rubro) | GitHub → Actions → Recorridos; contra staging, `despliegue.yml` |
| Línea base de carga anotada y vigilada | `carga/k6.js` en cada despliegue a staging; resultados en `Documentación/Avances/2026-12-01-calidad-y-salida-a-produccion.md` |
| Revisión de seguridad sin hallazgos críticos ni altos | Informe de la sesión de seguridad |
| Protección de la rama principal (no se fusiona con pruebas en rojo) | **[Dirección]** activarla en GitHub → Settings → Branches |

## 6. El día de la salida

1. Avisar a la empresa la hora (fuera del horario de atención).
2. Crear la etiqueta `vX.Y.Z` y aprobar el despliegue en GitHub (o correr `deploy/desplegar.sh` a mano).
3. Revisar que entra el dueño, que la agenda carga, que la reserva pública funciona y que llega un correo de prueba.
4. Migrar sus datos en este orden: clientes, servicios, profesionales, citas, saldos. Revisar el informe de lo rechazado con la empresa.
5. Dejar anotado en este archivo la fecha, la versión y quién aprobó.
