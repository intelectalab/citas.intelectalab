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
| **[Dirección]** Dónde se aloja producción (docs/14 dice AWS São Paulo; hoy corre en el servidor licoria) y, por tanto, el flujo transfronterizo de datos a declarar ante la ANPD | Pendiente |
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
| `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY` propia | `php8.4 artisan about` en el servidor |
| HTTPS con certificado vigente y renovación automática | `certbot certificates` |
| Correo de la plataforma configurado y probado | Consola → Integraciones → probar |
| Integraciones con claves reales solo en producción; en staging, modo simulado | Consola y Configuración de cada empresa |
| Programador de tareas (cron) corriendo | `crontab -l -u citas` muestra `schedule:run` |
| Copia diaria de la base fuera del servidor (otro disco o almacenamiento externo) | **[Dirección]** decidir dónde; hoy `actualizar.sh`/`desplegar.sh` copian solo al desplegar, en el mismo servidor |
| Disco y copias cifrados en reposo | Lo confirma quien administra el servidor |
| Alertas de caída (monitor externo a `/api/modules`) y de errores (Consola → Errores del sistema; Sentry opcional con `SENTRY_DSN`) | Probar apagando la web en staging |

## 4. Despliegue y vuelta atrás

| Punto | Estado |
|---|---|
| Flujo de GitHub `despliegue.yml` con staging automático y producción con aprobación | Listo en el repositorio; falta crear secretos (ver `deploy/staging.md`) |
| Entorno staging en `staging.citas.intelectalab.com` | Guía lista; falta montarlo |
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
