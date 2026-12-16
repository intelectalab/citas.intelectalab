# CitasPro360 · Paquete de continuación v1.5

**Para:** equipo de desarrollo
**Fecha:** 11 de diciembre de 2026
**Reemplaza a:** el paquete AGENDA360 v1.4

---

## Lo primero: el producto cambió de nombre

**AGENDA360 pasa a llamarse CitasPro360**, en el dominio **citaspro360.com**.

El nombre anterior y el subdominio `citas.intelectalab.com` quedan sin efecto. El subdominio nunca fue una marca: salía del nombre del repositorio. El cambio se hace ahora porque el posicionamiento en buscadores todavía no acumuló autoridad sobre el nombre viejo, así que no cuesta nada; hacerlo después del marketplace sí costaría.

El repositorio sigue siendo `intelectalab/citas.intelectalab`. Renombrarlo es opcional y no bloquea nada.

---

## Qué hay en este paquete

| Archivo | Qué contiene |
|---|---|
| `00_LEEME.md` | Este documento |
| `01_Correcciones_y_marketplace.md` | El documento completo: estado real del código, nueve correcciones, el épico del marketplace y las decisiones pendientes de dirección |
| `02_Backlog/CitasPro360_backlog_v1.5.csv` | 117 historias en 16 epics, en formato de importación a Jira |
| `03_Identidad/tokens-globals.css` | Los tokens de color listos para pegar, con los contrastes ya calculados |
| `03_Identidad/logo-citaspro360.png` | El logotipo |
| `04_Arquitectura/catalogo-publico.svg` | El diagrama del catálogo público del marketplace |

---

## El estado real del proyecto

Conviene decirlo claro antes de repartir tareas: **el avance está muy por encima de lo que asumía el briefing v1.4.** De las cuatro correcciones críticas que pedía, tres están resueltas y con pruebas reales. El sistema tiene hoy 692 rutas de API, cerca de 172 tablas y unos 1 800 casos de prueba, más módulos que nunca estuvieron en el backlog: inventario, fidelización, POS, caja, comisiones, presupuestos, clases, encuestas, respaldos y migración de datos.

Lo que queda son dos cosas de naturaleza distinta, y no conviene mezclarlas:

1. **Huecos de alcance reales**, que sí hay que cerrar: los rubros, la paleta, la marca y el marketplace.
2. **Decisiones de arquitectura que el equipo tomó distinto a lo especificado** (DDD con Actions, Horizon, TanStack Query, PHPStan 8). Funcionan. Hay que decidir expresamente si se alinean con el kit o si se acepta lo que hay y se actualiza la documentación. Dejarlas abiertas sin decidir es la peor de las tres opciones.

---

## Las tres cosas que bloquean el trabajo

Ninguna es técnica. Las tres las decide la dirección y el equipo no puede avanzar sin respuesta.

1. **La lista definitiva de rubros.** Hoy circulan tres listas distintas y ninguna coincide con otra. De ella dependen los seeds, el onboarding, las landings y el sitemap.
2. **Dónde se aloja producción.** El kit dice AWS São Paulo; hoy corre en un servidor propio. Arrastra la declaración de flujo transfronterizo de datos ante la ANPD.
3. **Si el marketplace se publica solo o por invitación**, y desde qué plan. Cambia el diseño de la primera versión.

El detalle de cada una está en `01_Correcciones_y_marketplace.md`.

---

## El orden de trabajo sugerido

1. Dirección cierra la lista de rubros
2. Corregir los archivos del paquete de entrega
3. Migración de marca a CitasPro360 (épico MAR)
4. Copia de la base de datos fuera del servidor
5. Rol `app_user` sin BYPASSRLS y colas en Redis
6. Rubros
7. Paleta de color (épico UIX)
8. Lighthouse CI, `/llms.txt` y `speakable`
9. Decisión escrita sobre ARQ-04, FE-01 y FE-02
10. Enums de dominio y PHPStan por niveles

El marketplace (épico MKT) es v1.5 y va después de que estén cerrados los rubros, el rol de base de datos, la copia externa y el dominio.

---

## Dos advertencias que cuestan caro si se pasan por alto

**El turquesa del logotipo no admite texto blanco encima.** Da un contraste de 2,14 a 1, cuando el mínimo accesible es 4,5. Hoy el token `--brand-accent-on` vale `#ffffff`. Si solo se cambia el color de acento y no ese token, todos los botones de acción quedan ilegibles. Es la historia UIX-02.

**Las tablas del catálogo público del marketplace no llevan aislamiento por empresa.** Es a propósito: un buscador que cruza negocios es, por definición, una consulta sin filtro de tenant. Pero por eso mismo esas tablas nunca deben recibir datos de clientes, citas ni ventas, y eso se verifica con una prueba. Es la historia MKT-03.

---

*Cualquier duda sobre este paquete, contactar a INTELECTALAB.*
