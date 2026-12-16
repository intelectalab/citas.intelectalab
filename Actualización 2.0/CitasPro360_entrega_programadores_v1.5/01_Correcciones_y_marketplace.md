# CitasPro360 · Correcciones v1.4 y camino al marketplace

Dec 11, 2026 · @GSCREATIVAS

## Alcance

Este documento lista las diferencias entre lo especificado en el kit v1.4 y lo que hoy está en el repositorio `intelectalab/citas.intelectalab`, y lo que hay que hacer con cada una. Va dirigido al equipo de desarrollo.

El avance general es bueno: de las cuatro correcciones críticas del briefing, tres están resueltas con pruebas reales (RLS, Nubefact, idempotencia), y la mayoría de los 12 epics tiene código funcionando, con 692 rutas de API, \~172 tablas y cerca de 1 800 casos de prueba. Lo que queda son dos cosas de naturaleza distinta:

1. **Un hueco de alcance real** en los rubros, que afecta al producto y al sitio comercial. Es lo único bloqueante.
2. **Decisiones de arquitectura que el equipo tomó distinto a lo especificado** (DDD con Actions, Horizon, TanStack Query, PHPStan 8). Funcionan, pero no coinciden con el kit. Hay que decidir explícitamente si se alinean o se aceptan.

No se pide reescribir nada que ya funciona. No se pide tocar los módulos que el equipo construyó por encima del backlog (inventario, fidelización, POS, caja, comisiones, presupuestos, clases, encuestas, respaldos, migración de datos): quedan como están.

## Decisión bloqueante: la lista definitiva de rubros

Hoy circulan **tres listas distintas de rubros** y ninguna coincide con otra. Nada de RUB ni de SEO debe avanzar hasta que haya una sola lista aprobada, porque de ella dependen los seeds, el onboarding, las landings por rubro y el sitemap.

En el repositorio hay **16 rubros**: 10 en `apps/api/database/seeders/sql/essential.sql` y 6 que agrega la migración `2026_11_24_000102_rubros_que_faltaban_del_kit.php` desde `apps/api/database/data/rubros-del-kit.json`.

| Rubro en el código | Slug | En los 13 del briefing |
| --- | --- | --- |
| Salón de belleza y spa | `salon` | El briefing los separa en dos rubros: Salón de belleza y Spa y bienestar |
| Barbería | `barber` | Sí |
| Uñas, pestañas y cejas | `nails` | Sí |
| Estudio de tatuajes y piercing | `tattoo` | Sí |
| Fisioterapia y rehabilitación | `physio` | Sí |
| Consultorio de nutrición | `nutrition` | Sí |
| Podología | `podiatry` | Sí |
| Terapia infantil | `kids_therapy` | Sí |
| Veterinaria y grooming | `vet` | El briefing los separa en dos rubros: Veterinaria y Grooming |
| Baño y peluquería canina | `grooming` | Sí (Peluquería canina) |
| Centro de estética / medicina estética | `aesthetics` | No figura |
| Clínica dental | `dental` | No figura |
| Consultorio médico | `medical` | **El briefing pide eliminarlo** |
| Psicología y terapias | `psychology` | No figura |
| Estudio de yoga, pilates o funcional | `fitness` | **El briefing pide eliminarlo** (gimnasio) |
| Otro rubro (genérico) | `generic` | No figura, pero el backlog lo asume |

Falta por completo **Adiestramiento canino**, que sí está en los 13 del briefing.

### Qué hay que resolver antes de programar

- **¿Se eliminan `medical` y `fitness`?** El briefing lo pide, pero son rubros con demanda real en Perú y el equipo ya les hizo plantillas de servicios y reglas. Eliminarlos obliga a decidir qué pasa con una empresa que ya esté registrada con ese rubro.
- **¿Se quedan `aesthetics`, `dental` y `psychology`?** No están en los 13 del briefing, pero sí en el sitio comercial y en los seeds. Si se quedan, la lista final no son 13 rubros sino más, y hay que reescribir la sección del briefing.
- **¿Se parten `salon` y `vet`?** Partirlos da los 13 del briefing, pero duplica plantillas de servicios que hoy conviven bien en un solo rubro.
- **¿Peluquería canina y Grooming son el mismo rubro?** En el briefing figuran como dos rubros distintos del Grupo 3. En la práctica es el mismo servicio, y en el código ya están unificados en `grooming`.

La recomendación técnica es **cerrar la lista sobre lo que ya existe en el código** y actualizar el briefing, en lugar de eliminar rubros que ya tienen plantillas y reglas. Pero es una decisión comercial, no técnica: la toma la dirección.

## Inconsistencias del propio paquete v1.4

Tres errores están en los archivos de entrega, no en el código. Conviene corregirlos antes de repartir tareas, porque hoy el equipo recibe instrucciones que se contradicen entre sí.

**1. Los dos CSV de backlog no coinciden.** `AGENDA360_backlog_correcciones_v1.4.csv` trae 85 historias en 12 epics, que es lo que anuncia el briefing. `AGENDA360_backlog_v1.4.csv` trae 91, porque suma el épico SEO con 6 historias. El briefing nombra solo el primero, pero la sección 7 describe el épico SEO como obligatorio. Hay que dejar un único CSV de 91 historias en 13 epics y actualizar la tabla de «Referencia de tareas» del briefing.

**2. La historia SEO-03 usa la lista antigua de rubros.** Enumera estos slugs para el sitemap: `salon-spa`, `barberia`, `estetica`, `clinica-dental`, `consultorio-medico`, `fisioterapia`, `psicologia`, `fitness`, `veterinaria`, `peluqueria-canina`, `hotel-mascotas`, `guarderia-mascotas`. Contradice la sección «Rubros finales (13 en 3 grupos)» del mismo briefing: incluye los dos rubros que esa sección pide eliminar, omite `nails`, `tattoo`, `nutrition`, `podiatry` y `kids_therapy`, e inventa dos que no existen en ninguna parte del sistema (`hotel-mascotas` y `guarderia-mascotas`). Esta historia se reescribe cuando se cierre la lista de rubros.

**3. El sitemap ya no necesita una lista fija.** `apps/web/src/app/sitemap.ts` genera las URL de rubro leyendo `business_types` del endpoint `/web/sitemap`. Es la solución correcta y hace innecesario enumerar slugs en la historia. El mismo criterio aplica al onboarding y a las landings: todo cuelga del catálogo de rubros en base de datos. **Consecuencia práctica: corregir la lista de rubros es un cambio de catálogo, no de 13 páginas.**

## Corrección 1 · Rubros (RUB-01, RUB-08, RUB-09)

Se ejecuta solo después de que la dirección cierre la lista. Dos puntos técnicos a tener en cuenta antes de empezar:

- **No borrar rubros, desactivarlos.** La tabla `business_types` ya tiene columna `status` con valores `active` / `inactive`, y `BusinessTypeController` la respeta. Retirar un rubro es ponerlo en `inactive`: desaparece del registro y del sitio comercial, y las empresas que ya lo usan siguen funcionando. Un `DELETE` rompería esas empresas y sus plantillas.
- **Falta el concepto de grupo.** `business_types` no tiene columna de grupo: solo `sort_order` y `status`. Los «3 grupos» que piden el briefing y la historia RUB-09 no se pueden representar hoy. Hay que agregar la columna antes de tocar el selector.

### Tareas

- [ ] Agregar columna `group` a `business_types` (migración nueva) con los grupos aprobados, y poblarla para todos los rubros existentes.
- [ ] Exponer `group` en `BusinessTypeController` y en el endpoint `/web/business-types` que consume el sitio.
- [ ] Poner en `inactive` los rubros que la dirección decida retirar. No borrar filas, no borrar plantillas.
- [ ] Agregar los rubros que falten según la lista aprobada, con plantilla de servicios, duraciones y reglas por defecto, siguiendo el formato de `apps/api/database/data/rubros-del-kit.json`.
- [ ] Agrupar el selector de rubro del registro por los grupos aprobados, y verificar que al elegir un rubro se apliquen su plantilla y sus reglas.
- [ ] Revisar que cada rubro nuevo o modificado tenga valores por defecto en las reglas que le corresponden. El catálogo de `RuleCatalog` ya tiene 99 reglas, más de las 73 del kit, así que el trabajo es de cobertura por rubro, no de agregar reglas.
- [ ] Crear o completar la entrada de la colección `rubros-landing` en Payload CMS para cada rubro activo: título, descripción, beneficios, imágenes, testimonios, CTA y campos SEO.
- [ ] Actualizar el recorrido de Playwright `e2e/tests/rubros.spec.ts` y `rubros-mas.spec.ts` con la lista final.

### Criterios de aceptación

- El selector del registro muestra exactamente los rubros activos, agrupados, y ninguno inactivo.
- `/rubros` y `/rubros/{slug}` responden 200 para cada rubro activo y 404 para los retirados.
- `/sitemap.xml` lista una URL por rubro activo, sin slugs muertos.
- Una empresa registrada con un rubro luego desactivado sigue entrando, viendo su agenda y reservando.

## Corrección 2 · Endurecer el aislamiento (ARQ-01)

El RLS está bien implementado: `app_rls_protect_all()` recorre toda tabla con `tenant_id` y le aplica `ENABLE` más `FORCE ROW LEVEL SECURITY` con la política `tenant_isolation`, y hay una prueba que verifica que ninguna tabla se quede fuera. Esto está mejor que lo que pedía el kit, porque la protección no depende de mantener a mano una lista de 86 tablas.

Quedan dos cabos sueltos, los dos de configuración, no de código.

**1. El rol de la aplicación es dueño de la base.** `deploy/base-docker/initdb/10-citas.sh` crea un solo rol, `citas`, y lo hace `OWNER` de la base. El briefing pedía un rol `app_user` sin `BYPASSRLS`. El `FORCE RLS` cubre el riesgo principal (un dueño sin `FORCE` ignora las políticas), pero ese mismo rol todavía puede alterar o eliminar las políticas. Las pruebas sí usan un rol correcto (`erp_app_test`, con `NOBYPASSRLS`), así que el patrón ya está probado en el proyecto.

- [ ] Crear en producción un rol `app_user` con `LOGIN NOSUPERUSER NOBYPASSRLS`, dueño de nada, con permisos solo de `SELECT/INSERT/UPDATE/DELETE` sobre las tablas y `USAGE` sobre las secuencias.
- [ ] Cambiar `DB_USERNAME` de la aplicación a ese rol. Dejar el rol `citas` solo para migraciones y mantenimiento.
- [ ] Verificar en el servidor que la conexión de la aplicación no puede hacer `ALTER TABLE ... DISABLE ROW LEVEL SECURITY` ni `DROP POLICY`.

**2. El bypass de plataforma se activa desde la aplicación.** `Rls::platform()` fija una variable de sesión de PostgreSQL que la función `app_rls_bypass()` lee para saltarse la política. Es un patrón razonable para la consola de la plataforma y las tareas programadas, pero significa que un error en esa capa abre el aislamiento entero. No hay que reemplazarlo, sino acotarlo:

- [ ] Dejar documentado en el código el inventario de lugares que llaman a `Rls::platform()` y por qué cada uno lo necesita.
- [ ] Agregar una prueba que falle si una ruta de tenant (no de plataforma) deja el bypass activo al terminar la petición.
- [ ] Registrar en el audit log cada activación del bypass, con el usuario y la ruta.

## Corrección 3 · Desviaciones de arquitectura (ARQ-04, ARQ-08, ARQ-09)

Estas tres no son errores: el equipo resolvió lo mismo de otra manera. Pedir ahora el refactor completo cuesta semanas y no agrega funcionalidad. La decisión es si se alinean con el kit o se acepta formalmente lo que hay y se actualiza la documentación.

| Historia | Lo que pide el kit | Lo que hay | Recomendación |
| --- | --- | --- | --- |
| ARQ-04 | Lógica en `app/Domain/<Módulo>/Actions/` | No existe `app/Domain`. La lógica está en 121 controladores y 191 clases de `app/Support` que funcionan como capa de servicios | Aceptar lo que hay y actualizar `docs/01-arquitectura.md`. La separación existe, solo con otros nombres de carpeta |
| ARQ-08 | Enums PHP: `AppointmentStatus`, `InvoiceType`, `SubscriptionStatus`, `DunningStep` | No hay ningún `enum` declarado en el proyecto; se usan constantes y cadenas | Hacerlo. Es acotado y da valor real: los estados de cita viajan hoy como cadenas sueltas y PHPStan no puede verificarlos |
| ARQ-09 | PHPStan nivel 8 | Nivel 5, con un baseline de 5 179 líneas | Subir por etapas, no de golpe |

### Si se decide alinear ARQ-08 y ARQ-09

- [ ] Crear los cuatro enums PHP y tipar con ellos las firmas de métodos y las propiedades de modelo, empezando por `AppointmentStatus` (7 estados), que es el de mayor uso.
- [ ] Subir PHPStan a nivel 6, regenerar baseline, y dejarlo en verde en CI. Luego nivel 7, luego 8, una historia por nivel.
- [ ] En cada nivel, no ampliar el baseline: los errores nuevos se corrigen, no se silencian. El baseline solo puede encogerse.

### Si se decide aceptar ARQ-04

- [ ] Reescribir `docs/01-arquitectura.md` describiendo la estructura real (`app/Support` como capa de servicios, controladores delgados) y retirar la exigencia de `app/Domain/<Módulo>/Actions/` del kit.
- [ ] Dejar escrita la convención que sí se exige de ahora en adelante, para que el código nuevo no vuelva a meter lógica en los controladores.

## Corrección 4 · Infraestructura (INF-01, INF-02, INF-06)

**Colas y Horizon.** El kit pide Laravel Horizon con Redis. El proyecto no instala `laravel/horizon` y `config/queue.php` tiene `QUEUE_CONNECTION=database` por defecto; el equipo construyó en su lugar una consola propia de trabajos y trabajos fallidos, con Supervisor. Funciona, y para el volumen actual la cola en base de datos aguanta. El problema aparece con los trabajos de facturación y pagos, que el kit pide en una cola de prioridad alta: con el driver de base de datos, cada worker hace polling con bloqueos sobre una tabla que también está bajo RLS.

- [ ] Decidir si se instala Horizon o se mantiene la consola propia. Si se mantiene, retirar INF-01 del backlog y documentar la alternativa.
- [ ] Pasar la conexión de colas a Redis en producción (`QUEUE_CONNECTION=redis`), que es lo que pide INF-02 y es independiente de Horizon. Redis ya está en `docker-compose.yml`.
- [ ] Separar colas por prioridad y garantizar que facturación y pagos usen la de prioridad alta.

**Hosting.** El kit fija AWS São Paulo (`sa-east-1`) y la historia INF-06 pide buckets S3 y CloudFront. Hoy el sistema corre en un servidor propio llamado `licoria`, y `deploy/salida-a-produccion.md` ya marca la decisión como pendiente de dirección. No es un descuido del equipo: es una decisión abierta que además arrastra el flujo transfronterizo de datos personales a declarar ante la ANPD.

- [ ] La dirección decide dónde se aloja producción. Hasta entonces, INF-06 queda bloqueada, no retrasada.
- [ ] Independientemente de la decisión: resolver la copia diaria de la base **fuera del servidor**. Hoy `actualizar.sh` y `desplegar.sh` copian al mismo servidor, lo que no protege de una pérdida del disco. Esto sí es urgente y no depende del hosting definitivo.
- [ ] Crear los secretos de GitHub que faltan para que `despliegue.yml` funcione, y montar el entorno `staging.citas.intelectalab.com`. El flujo ya está escrito; solo falta la configuración (ver `deploy/staging.md`).

## Corrección 5 · Frontend (FE-01, FE-02, FE-05)

`apps/web/package.json` no incluye `@tanstack/react-query`, `react-hook-form` ni `zod`. El frontend usa `axios` con hooks propios y validación manual, sobre Next.js 16.4.6 y React 19.2.9, con 129 páginas. Lo que sí está hecho: TypeScript en `strict: true` (FE-04) y `packages/contracts` con tipos generados del OpenAPI y `contract:check` bloqueante en CI (FE-03), que es la parte de mayor valor del epic.

Migrar 129 páginas a TanStack Query y Zod es un trabajo grande con riesgo de regresión y cero funcionalidad nueva. La recomendación es no migrar en bloque:

- [ ] Decidir si FE-01 y FE-02 siguen siendo obligatorias. Si se mantienen, aplicarlas **solo al código nuevo** y a los formularios críticos, no a todo el dashboard.
- [ ] Si se aplican, empezar por los tres formularios donde un error cuesta dinero: reserva de cita, cobro y emisión de comprobante. Ahí Zod aporta validación compartida con el backend vía `packages/contracts`.
- [ ] Si se descartan, retirar FE-01 y FE-02 del backlog y documentar el patrón real (axios más hooks propios) para que el equipo no mezcle dos estilos.

**Duplicidad de controladores (FE-05).** `SaleController` y `SalesController` siguen los dos en `app/Http/Controllers/Api/`, y los dos están ruteados en `routes/api.php`. La historia pedía eliminar uno. Al revisarlos, no son un duplicado accidental: `SaleController` maneja el cobro desde una cita (`/appointments/{appointment}/sale`, `/charge`, `/invoice`) y `SalesController` el CRUD de ventas (`/sales`, `void`, `refunds`, `approveRefund`). La responsabilidad está separada; lo que confunde son los nombres.

- [ ] Renombrar para que el nombre diga qué hace cada uno: por ejemplo `AppointmentSaleController` y `SalesController`. Es un cambio de nombre de clase y de los `use` en `routes/api.php`, sin tocar rutas ni frontend.
- [ ] Marcar FE-05 como resuelta con esa aclaración, en lugar de dejarla abierta como si hubiera código duplicado.

## Corrección 6 · SEO (SEO-04, SEO-05) y el panel de Payload

De las seis historias del épico SEO, cuatro están hechas: metadatos por página, JSON-LD en seis rutas, `sitemap.ts` dinámico, `robots.ts` y el panel SEO vía `@payloadcms/plugin-seo`. Faltan dos piezas concretas:

- [ ] **SEO-05, `/llms.txt`.** No existe el archivo. Crear `apps/web/public/llms.txt` con la estructura que indica el briefing: descripción del producto, casos de uso por rubro, planes y precios en soles, y FAQs respondidas directamente. Se escribe cuando esté cerrada la lista de rubros, porque incluye el listado.
- [ ] **SEO-05, atributo `speakable`.** Agregarlo al JSON-LD de `Organization`.
- [ ] **SEO-04, Lighthouse CI.** No existe `.lighthouserc.yml` ni paso de Lighthouse en los tres flujos de `.github/workflows/`. Agregarlo con los umbrales del briefing (LCP < 2,5 s, CLS < 0,1, INP < 200 ms) y hacerlo fallar el build por debajo del umbral. Corre contra staging, que es donde ya corren Playwright y k6.

**Desviación menor a documentar, no a corregir.** El briefing dice que el panel de Payload va en `/admin`. En el código está en `/cms`, y su API en `/cms-api`. Cambiarlo no aporta nada y rompe los enlaces que ya use el equipo de marketing: lo correcto es actualizar el briefing y la historia WEB-09.

También conviene saber que la estructura de colecciones difiere de la del briefing, y la del código es mejor: `landing-home` está implementada como *global* de Payload (una sola entrada, que es lo que corresponde a una página única) en lugar de colección, y se agregaron `Posts` y `BlogCategories` para el blog, que la historia WEB-05 dejaba sin resolver.

## Corrección 7 · Subdominios y dominios propios (ARQ-03, SUS-01)

El kit da por hecho que cada empresa vive en su propio subdominio: ARQ-03 dice que el tenant se resuelve desde el subdominio en `TenantMiddleware`, y SUS-01 habla de un subdominio autogenerado al registrarse. **En el código no existe nada de eso.** La palabra `subdomain` no aparece en ninguna parte del repositorio. La empresa se resuelve desde el usuario autenticado en `SetTenantContext`, y la página pública va por ruta: `/reservar/{slug}`.

No es un error. Un solo dominio con rutas es más simple de operar, de certificar y de desplegar, y para un SaaS que recién arranca es la decisión correcta. Pero hay que dejarla escrita, porque el kit promete otra cosa y porque la decisión A-12, «marca blanca y dominio propio por empresa», sigue pendiente de dirección.

### El dominio actual no está escrito en el código

`citas.intelectalab.com` sale del nombre del repositorio, no del kit: el briefing no nombra ningún dominio. Aparece en solo cuatro archivos, todos de despliegue o documentación (`openapi.yaml`, `deploy/staging.md`, `deploy/salida-a-produccion.md`, `e2e/run.mjs`). La función `siteUrl()` lo resuelve en este orden: la URL guardada en la configuración de la plataforma, luego `NEXT_PUBLIC_SITE_URL`, luego el `host` de la petición, y por último `localhost`.

**Consecuencia: cambiar el dominio comercial hoy cuesta muy poco.** Una variable de entorno, un valor en la consola y tres archivos de documentación. La decisión ya está tomada y está en la Corrección 9.

### Sí se pueden ofrecer subdominios y dominios propios

El sistema ya tiene las tres piezas que lo hacen posible: `slug` único por empresa, marca blanca por empresa (`/branding`, con logo, portal y política de privacidad propios) y CORS con patrones configurables (`CORS_ALLOWED_PATTERNS`) además de `SANCTUM_STATEFUL_DOMAINS`. Lo que falta es la resolución por host y la operación de certificados. Son dos niveles, y conviene no confundirlos:

**Nivel 1 · subdominio por empresa** (`barberia-lopez.citaspro360.com`)

- [ ] Registro DNS comodín `*.<dominio>` apuntando al servidor, y certificado TLS comodín renovado por DNS-01 (el comodín no se valida por HTTP-01).
- [ ] Resolver la empresa desde el `host` en `SetTenantContext` cuando el subdominio no sea uno reservado (`www`, `api`, `app`, `staging`).
- [ ] Columna `subdomain` en `tenants`, generada del nombre al registrarse, editable una sola vez y con lista de palabras reservadas.
- [ ] Agregar el patrón comodín a `CORS_ALLOWED_PATTERNS` y a `SANCTUM_STATEFUL_DOMAINS`, y fijar `SESSION_DOMAIN` al dominio padre para que la sesión sirva en todos los subdominios.
- [ ] Canonical en las páginas públicas: una misma empresa alcanzable por ruta y por subdominio es contenido duplicado para Google.

**Nivel 2 · dominio propio del cliente** (`reservas.barberialopez.pe`)

- [ ] Tabla `tenant_domains` con el dominio, su estado de verificación y cuál es el principal.
- [ ] Verificación por registro TXT antes de activar, para que nadie reclame un dominio ajeno.
- [ ] Emisión y renovación automática de certificado por dominio. Esto es trabajo de operación continua, no una tarea que se cierra: cada dominio nuevo es un certificado más que renovar y vigilar.
- [ ] Instrucciones de CNAME en la consola de la empresa, con diagnóstico de por qué un dominio todavía no resuelve.
- [ ] Decidir el plan desde el que se ofrece. El dominio propio es un argumento de venta claro para el plan Empresarial.

### Qué recomiendo

El nivel 1 vale la pena cuando haya marca comercial definida, y es barato. El nivel 2 conviene posponerlo: suma una carga de operación permanente, y además **compite con el marketplace**. Un negocio con dominio propio no aporta tráfico ni autoridad al marketplace; uno que vive dentro del dominio de la plataforma, sí. Si el marketplace es la apuesta, el dominio propio debe quedar como complemento de plan alto, no como camino por defecto.

## Corrección 8 · Paleta de color (FE-06)

La marca ya tiene colores propios: el logotipo de CitasPro360 usa **azul marino `#002D5A`** y **turquesa `#01C6BC`**. La paleta del dashboard se construye a partir de esos dos, no de la del prototipo v1.4, que es azul royal con violeta y ya no corresponde.

Lo que estaba mal en el dashboard no era la familia de color —ya era marino con cian— sino la saturación y la estructura. El cian actual (`#84d0d9`) es un pastel apagado; el turquesa del logo es vivo. Y faltan las parejas de color y tinte por estado, que es lo que hace que una consola se vea viva sin perder seriedad.

### La regla que no se puede romper

El turquesa del logo **no admite texto blanco encima**: el contraste es de 2,14 a 1, muy por debajo del mínimo de 4,5 que exige la norma de accesibilidad. Sobre turquesa el texto va en marino, que da 6,44 a 1.

Esto obliga a un cambio que hoy está al revés en el código: `--brand-accent-on` vale `#ffffff`. Con el turquesa nuevo, un botón de acción con letras blancas queda ilegible.

Por la misma razón, el turquesa **tampoco sirve como color de texto sobre fondo claro** (2,14 a 1). Para texto en la familia turquesa se usa `#00615C`.

### Tokens de marca

Todos los contrastes de esta tabla están calculados, no estimados.

| Token | Hoy | Nuevo | Contraste |
| --- | --- | --- | --- |
| `--brand-solid` | `#022340` | `#002D5A` | blanco encima: 13,79 |
| `--brand-solid-hover` | `#03315a` | `#00417F` | blanco encima: 10,18 |
| `--brand-ink` | `#022340` | `#002D5A` | sobre blanco: 13,79 |
| texto secundario | `#1F2937` | `#44607F` | sobre blanco: 6,51 |
| texto apagado | no existe | `#5C7490` | sobre blanco: 4,82 |
| `--brand-accent-solid` | `#3f768c` | `#01C6BC` | marino encima: 6,44 |
| `--brand-accent-on` | `#ffffff` | `#002D5A` | **cambio obligatorio** |
| `--brand-soft` (fondo) | `#84d0d9` | `#E0F7F5` | marino encima: 12,34 |
| `--brand-soft-ink` (nuevo) | no existe | `#00615C` | sobre blanco 7,33 · sobre el tinte 6,56 |
| `--bg-app` | `#F2F2F2` | `#F4F7FA` | marino encima: 12,82 |

### Parejas de color y tinte por estado

Esto es lo que le da vida a la consola: cada tarjeta, insignia o aviso lleva su color apenas insinuado de fondo, en lugar de todas grises.

| Estado | Color | Tinte de fondo | Contraste |
| --- | --- | --- | --- |
| Marca | `#002D5A` | `#E0F7F5` | blanco sobre el color 13,79 · color sobre el tinte 12,34 |
| Acento | `#01C6BC` | `#E0F7F5` | marino sobre el color 6,44 |
| Éxito | `#0A7D56` | `#DDF6EC` | blanco sobre el color 5,15 · color sobre el tinte 4,53 |
| Error | `#C62828` | `#FDE4E4` | blanco sobre el color 5,62 · color sobre el tinte 4,66 |
| Aviso | `#F5B301` | `#FEF3C7` | marino sobre el color 7,44 |
| Info | `#0A6FA8` | `#DFF2FC` | blanco sobre el color 5,45 · color sobre el tinte 4,74 |

Ojo con el aviso: el amarillo `#F5B301` lleva texto marino, nunca blanco.

### El cambio es barato

Toda la interfaz corre sobre los tokens `--brand-*`: 1 162 usos de `text-brand-ink`, 648 de `text-brand-accent`, 583 de `bg-brand`. Los tokens apagados que sobran (`--color-accent-cyan`, `--color-accent-blue`, `--color-cta-orange`, `--color-sidebar-bg`, `--color-sidebar-hover`) aparecen en un solo archivo cada uno: el que los define. Nadie los usa.

**Son unas 15 líneas en `apps/web/src/app/globals.css`, no 145 componentes.**

### La trampa: `--brand-soft`

Este token se usa de las dos maneras: como fondo (222 veces, `bg-brand-soft`) y como color de texto (72 veces, `text-brand-soft`). Hoy es un cian medio que sirve a medias para ambas cosas. El tinte nuevo `#E0F7F5` es perfecto como fondo e **ilegible como texto sobre superficie clara**.

- [ ] Partirlo en dos antes del cambio: `--brand-soft` a `#E0F7F5` para los fondos, y el token nuevo `--brand-soft-ink` a `#00615C` para los 72 usos de texto.
- [ ] Revisar uno por uno esos 72 usos: los que están sobre el menú marino pueden quedarse con el tinte claro; los que están sobre fondo claro necesitan el token nuevo.

### Tareas

- [ ] Reemplazar los tokens de `globals.css` por los de las dos tablas de arriba, tema claro y oscuro.
- [ ] Cambiar `--brand-accent-on` de blanco a marino. Es el cambio que más se nota y el que más fácil se olvida.
- [ ] Partir `--brand-soft` como se indica arriba.
- [ ] Borrar los cinco tokens muertos que nadie usa.
- [ ] Aplicar las parejas color y tinte a tarjetas, insignias y avisos de la consola y del dashboard.
- [ ] Revisar el tema oscuro, que en el prototipo está resuelto con otra familia de color y aquí hay que rehacerlo sobre marino y turquesa.
- [ ] Sustituir el logotipo y el favicon en el dashboard, el sitio comercial, los correos y los comprobantes.

## Corrección 9 · Migración de marca y dominio

**Decisión tomada.** El producto se llama **CitasPro360** y vive en **`citaspro360.com`**. Reemplaza a AGENDA360 y al subdominio de trabajo `citas.intelectalab.com`, que era un nombre técnico heredado del repositorio y nunca fue una marca.

El momento es el correcto: el SEO todavía no acumuló autoridad sobre el nombre viejo, así que el cambio no cuesta posicionamiento. Hacerlo después del marketplace sí costaría.

### En el código

- [ ] `apps/api/openapi/openapi.yaml`: el servidor de producción pasa a `https://citaspro360.com/api`.
- [ ] `deploy/staging.md` y `deploy/salida-a-produccion.md`: el entorno de pruebas pasa a `staging.citaspro360.com`.
- [ ] `e2e/run.mjs`: dirección por defecto de los recorridos.
- [ ] `PlatformSetting::DEFAULTS['product_name']`: de `AGENDA360` a `CitasPro360`. Es el valor que aparece en la interfaz, los correos y los comprobantes.
- [ ] Buscar y reemplazar las menciones restantes del nombre viejo en toda la base de código antes de dar el cambio por cerrado.

### En los recursos de marca

- [ ] Logotipo y favicon en el dashboard, el sitio comercial, los correos transaccionales y los PDF de comprobantes.
- [ ] Imágenes `og:image` de las colecciones de Payload CMS, que hoy llevan la marca vieja.
- [ ] Paleta de color según la Corrección 8, que ya está construida sobre el logotipo nuevo.

### En el paquete de entrega

- [ ] Renombrar y reemitir: briefing, los dos CSV de backlog, el kit de desarrollo y el prototipo. Hoy se llaman `AGENDA360_*`.
- [ ] El prototipo tiene el nombre dentro del archivo `AGENDA360.html` y en el encabezado de la pantalla de ingreso.

### En los servicios externos

- [ ] DNS y certificado del dominio nuevo, con redirección 301 permanente desde el anterior. Sin la 301, los enlaces que ya circulan se rompen.
- [ ] Google Search Console: dar de alta el dominio nuevo y reenviar el sitemap.
- [ ] Meta Business: el nombre visible del remitente de WhatsApp.
- [ ] **Plantillas de WhatsApp aprobadas.** Si el cuerpo de una plantilla menciona la marca, cambiarla obliga a pasar de nuevo por la aprobación de Meta, que tarda. Conviene revisarlas antes de anunciar la fecha del cambio.

### Lo que NO cambia

Los comprobantes electrónicos y el Libro de Reclamaciones llevan la **razón social** de la empresa y su RUC ante SUNAT e INDECOPI, no la marca comercial. CitasPro360 es nombre de producto: no se toca nada de la configuración del emisor en Nubefact ni los datos legales del formulario de reclamaciones.

## Orden de trabajo

1. **Dirección cierra la lista de rubros.** Sin esto, RUB y SEO-05 no arrancan, y SEO-03 no se puede reescribir.
2. **Corregir los archivos del paquete**: un solo CSV de 91 historias en 13 epics, SEO-03 reescrita sin lista fija de slugs, briefing actualizado en rubros y en el panel de Payload.
3. **Migración de marca a CitasPro360** (Corrección 9). Va temprano porque el SEO todavía no acumuló autoridad sobre el nombre viejo, y porque las plantillas de WhatsApp necesitan reaprobación de Meta, que tarda.
4. **Copia de la base fuera del servidor.** Es lo único de esta lista que puede costar datos reales, y no depende de ninguna decisión pendiente.
5. **Rol `app_user` sin BYPASSRLS** y colas en Redis. Dos cambios de configuración, de bajo riesgo.
6. **Rubros**, una vez cerrada la lista: catálogo, grupo, selector, landings, reglas, recorridos.
7. **Paleta de color** (Corrección 8), que ya se puede hacer porque el logotipo está definido.
8. **Lighthouse CI, `/llms.txt` y `speakable`**, que cierran el épico SEO.
9. **Decisión escrita sobre ARQ-04, FE-01 y FE-02**: se alinean o se retiran del backlog. Dejarlas abiertas sin decidir es lo peor de las tres opciones.
10. **Enums de dominio y PHPStan por niveles**, como trabajo de fondo entre entregas.

## Resumen de historias afectadas

| Historia | Situación | Qué se pide ahora |
| --- | --- | --- |
| ARQ-01 | Hecha, mejor que el kit | Rol `app_user` sin BYPASSRLS y acotar el bypass de plataforma |
| ARQ-03 | Hecha de otra forma | La empresa se resuelve del usuario, no del subdominio. Documentarlo y decidir si se agregan subdominios |
| ARQ-04 | No hecha como se especificó | Decidir: alinear o aceptar y documentar |
| ARQ-08 | No hecha | Hacerla. Cuatro enums, empezando por `AppointmentStatus` |
| ARQ-09 | Nivel 5 de 8 | Subir un nivel por historia, sin ampliar el baseline |
| RUB-01 | No hecha | Desactivar, no borrar, los rubros que decida dirección |
| RUB-08 | Cubierta de sobra (99 reglas) | Verificar cobertura por rubro nuevo |
| RUB-09 | No se puede cumplir hoy | Agregar columna `group` y agrupar el selector |
| SUS-01 | Hecha sin subdominio | El registro no genera subdominio. Decidir si se agrega junto con ARQ-03 |
| INF-01 | No hecha (consola propia) | Decidir: Horizon o retirar la historia |
| INF-02 | Parcial | `QUEUE_CONNECTION=redis` y colas por prioridad |
| INF-06 | Bloqueada | Dirección decide el hosting |
| FE-01 | No hecha | Decidir: solo código nuevo, o retirar |
| FE-02 | No hecha | Decidir: solo formularios críticos, o retirar |
| FE-05 | Falso positivo | Renombrar `SaleController` y cerrar la historia |
| FE-06 | Parcial | Adoptar la paleta del prototipo; partir `--brand-soft` primero |
| WEB-09 | Hecha, en `/cms` | Actualizar el briefing |
| SEO-03 | Hecha y mejor que la historia | Reescribir la historia, no el código |
| SEO-04 | Parcial | Agregar `.lighthouserc.yml` y el paso en CI |
| SEO-05 | No hecha | `/llms.txt` y `speakable` |

Todo lo que no figura en esta tabla está hecho o fuera del alcance de estas correcciones.

## Alcance nuevo v1.5 · Marketplace

La referencia del producto es AgendaPro. El objetivo de v1.5 es llegar a lo que ellos llaman AgendaPro Market: un lugar público donde un consumidor que no conoce ningún negocio busca un servicio, compara, lee reseñas y reserva.

### Qué parte ya está hecha

La página pública por negocio existe y es el equivalente directo de la web de reservas personalizable de AgendaPro: `/reservar/{slug}` en el frontend, contra `PublicBookingController`. Expone catálogo de servicios, disponibilidad, reserva sin registro, clases con inscripción y portada que el negocio sube desde `/booking-page`. También está el portal del cliente en `/portal`. Hay una prueba de aislamiento dedicada a verificar que la reserva pública solo usa datos de ese negocio.

Es decir: **el dashboard es privado, como corresponde, pero la reserva pública ya funciona.** Lo que no existe es la capa de descubrimiento.

### Qué tiene AgendaPro que nos falta

Su Market Web agrupa a todos los comercios activos en un marketplace unificado, visible en la web y en la app ([fuente](https://agendapro.com/blog/marketplace-para-negocios-de-servicios/)). El perfil de cada negocio muestra servicios con foto, precios, disponibilidad, quién atiende y reseñas reales, y se activa con un clic desde la administración: los servicios, precios, horarios y profesionales ya están cargados, así que activarlo solo los hace visibles en la app, en su sitio y en el botón «Reservar» de Google ([fuente](https://agendapro.com/cl/marketplace)). El negocio aparece en un mapa, con distancia y descuentos visibles, y cada reseña incluye la respuesta del negocio ([fuente](https://agendapro.com/co/negocios)).

Tres detalles de su diseño que conviene copiar, porque resuelven objeciones reales del negocio:

- Los clientes de siempre siguen siendo del negocio aunque empiecen a reservar por la app, y no cuentan como nuevos ([fuente](https://agendapro.com/cl/marketplace)). Esto desactiva el miedo del negocio a que la plataforma se quede con su cartera.
- El volumen y la calificación promedio de las reseñas son factores directos de posicionamiento orgánico dentro del marketplace ([fuente](https://agendapro.com/blog/resenas-en-el-marketplace/)), lo que le da al negocio una razón para pedirlas.
- Desde mayo de 2026, en Chile, el negocio de plan básico tiene el marketplace como su sitio web por defecto y aparece automáticamente desde el día en que activa la cuenta, sin configurar nada ([fuente](https://agendapro.com/blog/marketplace-para-negocios-de-servicios/)).

### El efecto de red es la razón de hacerlo

El marketplace funciona bajo una lógica de red: mientras más negocios activos concentra, más clientes llegan a buscar servicios, y mientras más clientes circulan, más reservas genera para todos ([fuente](https://agendapro.com/blog/marketplace-para-negocios-de-servicios/)). Esto tiene una consecuencia incómoda que hay que decir: **un marketplace con pocos negocios no sirve de nada.** Mientras CitasPro360 tenga diez empresas, el marketplace no traerá clientes; es una apuesta a mediano plazo, no una funcionalidad que rinda el primer mes. Lo que sí rinde desde el día uno es el perfil público con reseñas y el SEO por negocio, que funcionan incluso con un solo negocio listado.

## Arquitectura: el catálogo público

Esta es la parte que no se puede improvisar. Todo el sistema filtra por `tenant_id` con RLS forzado en toda tabla que lo tenga, y un buscador que cruza negocios es, por definición, una consulta sin filtro de empresa. La regla es que **el marketplace nunca consulta las tablas de las empresas**: lee de una proyección pública propia.

![Diagrama del catálogo público](04_Arquitectura/catalogo-publico.svg)

*Diagrama: `04_Arquitectura/catalogo-publico.svg` — el catálogo público y el ciclo de descubrimiento a reserva.*

El ciclo se cierra sobre lo que ya existe: el consumidor descubre el negocio en el marketplace, pero la reserva la hace por `/reservar/{slug}`, que es la página pública construida en v1.4, y la cita entra en la agenda de esa empresa como cualquier otra.

### Reglas que el equipo debe respetar

- Las tablas del catálogo público (`marketplace_listings`, `marketplace_services`, `marketplace_reviews`) **no llevan `tenant_id` como filtro de consulta**. Llevan la referencia a la empresa como dato, para poder volver a ella, pero se consultan sin contexto de empresa. No se les aplica `app_rls_protect_all()`.
- La proyección es de **solo lectura** y se repuebla por eventos: al activar la publicación, al cambiar un servicio, un precio, un horario o un profesional. Nunca se escribe a mano ni se consulta en vivo contra las tablas de la empresa.
- Solo entran las empresas que **aceptaron explícitamente** aparecer, con un interruptor en su configuración. El valor por defecto lo decide la dirección (ver la sección siguiente).
- La proyección lleva solo lo que el negocio quiere mostrar: nombre, rubro, zona, foto, servicios con precio desde, duración, profesionales y horarios de atención. **Nunca datos de clientes, ni citas, ni ventas.** Esto se verifica con una prueba.
- Una reseña solo puede existir si hay una cita atendida que la respalde, de ese cliente y ese negocio. Es la única defensa contra reseñas falsas y hay que construirla desde el principio, no después.
- La disponibilidad que ve el consumidor **sí se consulta en vivo**, no se proyecta: un horario proyectado se desactualiza en minutos. Se reutiliza el endpoint `publicAvailability` que ya existe, con su límite de peticiones.

## Historias del épico MKT

Doce historias para la primera versión. Van al CSV del backlog como épico nuevo, no mezcladas con las de v1.4.

| Clave | Historia | Qué incluye |
| --- | --- | --- |
| MKT-01 | Interruptor de publicación | Opción en la configuración de la empresa para aparecer o no en el marketplace. Campos de ficha: foto de portada, descripción, zona o distrito, dirección, teléfono visible, redes |
| MKT-02 | Tablas del catálogo público | Migración de `marketplace_listings`, `marketplace_services`, `marketplace_reviews`. Sin política de aislamiento por empresa, con índices de búsqueda por rubro, zona y texto |
| MKT-03 | Proyección por eventos | Job que puebla el catálogo al activar la publicación y al cambiar servicios, precios, horarios o profesionales. Reproyección completa por empresa a demanda |
| MKT-04 | Buscador público | `/buscar` con filtros por rubro, zona y servicio, y orden por relevancia. Paginado, sin sesión |
| MKT-05 | Ficha pública del negocio | `/negocio/{slug}` con fotos, servicios con precio desde y duración, profesionales, horarios de atención, reseñas y botón de reserva que lleva a `/reservar/{slug}` |
| MKT-06 | Mapa y distancia | Geocodificación de la dirección al publicar. Mapa en el buscador y en la ficha, con distancia cuando el navegador entrega ubicación |
| MKT-07 | Reseñas verificadas | Solo puede reseñar quien tiene una cita atendida en ese negocio. Calificación, texto, foto opcional y respuesta del negocio. Invitación automática por WhatsApp o correo tras la cita |
| MKT-08 | Orden de resultados | Fórmula de posicionamiento documentada: calificación promedio, volumen de reseñas, disponibilidad próxima y distancia. Sin pago por posición en esta versión |
| MKT-09 | SEO del marketplace | Sitemap de fichas y de páginas de búsqueda por rubro y zona, JSON-LD `LocalBusiness` por ficha, y las fichas publicadas sumadas a `/llms.txt` |
| MKT-10 | Moderación | Consola para revisar fichas y reseñas, ocultar contenido y suspender una publicación. Botón de reporte en la ficha |
| MKT-11 | Atribución de reservas | Marcar cada reserva que llega del marketplace y distinguir cliente nuevo de cliente de siempre. Es la métrica con la que se le vende el marketplace al negocio |
| MKT-12 | Límites por plan | Qué planes aparecen en el marketplace y con qué alcance (fotos, destacado, respuesta a reseñas) |

### Fuera de la primera versión

Conviene dejarlo escrito para que nadie lo dé por incluido: aplicación móvil para el consumidor, botón «Reservar» de Google, promociones y descuentos visibles en el buscador, comisión por reserva nueva, y cuenta única del consumidor que acumule su historial entre varios negocios. Todo eso tiene sentido, pero depende de que el marketplace ya tenga tráfico.

## Decisiones de dirección antes de empezar

Seis preguntas. Ninguna es técnica, y el equipo no puede avanzar sin respuesta porque cada una cambia el diseño.

1. **¿La publicación es automática o voluntaria?** AgendaPro la volvió automática desde el día uno. Automática llena el marketplace más rápido, que es lo que decide si sirve. Voluntaria es más prudente con la Ley de Protección de Datos Personales y con negocios que no quieren exponer precios. Si se elige automática, el negocio debe poder salir en un clic y hay que avisarle antes.
2. **¿El marketplace entra en todos los planes o solo desde cierto nivel?** Si entra en todos, se llena antes. Si se reserva para planes altos, es un argumento de venta pero el marketplace tarda más en tener masa.
3. **¿Se cobra por reserva nueva?** Es el modelo que más ingresos da y el que más fricción genera. Afecta a MKT-11, porque exige medir con precisión qué reserva es nueva y cuál es de un cliente de siempre. La recomendación es no cobrar en la primera versión, pero construir la medición desde ahora para poder decidirlo después con datos.
4. **¿El marketplace vive en el mismo dominio o en uno propio?** El producto ya tiene dominio propio y memorable: `citaspro360.com`. Lo que queda por decidir es si las fichas de negocio cuelgan de ese mismo dominio o de uno aparte, y conviene cerrarlo antes de que empiecen a indexarse.
5. **¿Qué ciudad primero?** Un marketplace nacional vacío se ve peor que uno de un solo distrito lleno. Conviene elegir una zona de Lima, concentrar ahí la venta y lanzar el buscador cuando haya suficientes negocios en esa zona.
6. **¿Cuántos negocios se necesitan para abrirlo?** Hay que fijar el número antes, no después. Mientras no se llegue, las fichas y las reseñas pueden estar publicadas y rindiendo en Google, con el buscador todavía cerrado.

## Qué va antes del marketplace

El equipo puede seguir de corrido hasta el marketplace, pero hay cuatro cosas de v1.4 que tienen que estar cerradas antes de abrir MKT, porque el marketplace se construye encima de ellas:

1. **La lista de rubros.** El buscador filtra por rubro y las páginas de búsqueda por rubro y zona son la mitad del SEO del marketplace. Si la lista cambia después, cambian las URL.
2. **El rol `app_user` sin BYPASSRLS.** El marketplace agrega el primer camino de lectura que a propósito no filtra por empresa. Antes de abrirlo conviene que el resto del sistema no pueda saltarse el aislamiento por descuido.
3. **La copia de la base fuera del servidor.** El marketplace suma contenido que los negocios escriben y que no está en ningún otro lado: fichas, fotos, reseñas y sus respuestas.
4. **La decisión de dominio y de hosting.** Las dos afectan al SEO de las fichas, que es lo que tarda en rendir. Mudar el marketplace de dominio después de meses de indexación es perder ese trabajo.

Lo demás de v1.4 (enums, PHPStan, TanStack Query, Horizon) **no bloquea el marketplace** y puede seguir en paralelo o quedar pendiente, según lo que se decida en las secciones anteriores.

## Fuentes

- [Marketplace de AgendaPro](https://agendapro.com/cl/marketplace) — qué muestra el perfil y cómo se activa
- [El marketplace para negocios de servicios en Chile](https://agendapro.com/blog/marketplace-para-negocios-de-servicios/) — Market Web, lógica de red y publicación automática
- [Reseñas en el Marketplace de AgendaPro](https://agendapro.com/blog/resenas-en-el-marketplace/) — reseñas con foto y su peso en el posicionamiento
- [AgendaPro para negocios](https://agendapro.com/co/negocios) — mapa, distancia y respuesta del negocio a cada reseña
- Repositorio `intelectalab/citas.intelectalab`, commit `0d36390` del 9 de diciembre de 2026 — todo lo que este documento afirma sobre el código
