# 06 · Cierre: perfil de desarrollo, hallazgo H27 y balance final

Proyecto: **pedidos-saas**. Fecha: 2026-12-22. Rama: `docker/fase-4-healthchecks`.
Base: [01-diagnostico.md](01-diagnostico.md) a [05-fase4.md](05-fase4.md).

> **Estado del documento:** en construcción. Este archivo se completa por bloques:
> perfil de desarrollo y H27 (bloque 1, abajo); limpieza (bloque 2); tabla consolidada
> "Antes vs Después" y lista de cotejo de los 9 criterios (bloque 4).

Alcance del bloque 1, con tu permiso en cada paso: etapa `dev` en el Dockerfile,
`compose.dev.yaml`, `src/phpunit.xml`, `src/tests/TestCase.php`; build y `up -d` del perfil
`pedidos-saas-dev`; creación de `pedidos_saas_test` en la base de **dev**; pruebas; un cambio
temporal en `src/routes/api.php` (revertido, `git diff` vacío); `queue:flush` y `restart api`
**solo en dev**. No se usó `-v`, `volume rm`, `prune` ni `--remove-orphans`; no se tocó el perfil
endurecido (`pedidos-saas-hardened`), el stack antiguo ni `pedidos-saas_postgres_data`; no se borró
ningún archivo y no se hizo ninguna operación de Git que modifique algo. Los secretos se nombran
por variable.

---

## 1. Perfil de desarrollo

### 1.1 Qué se cambió

| Archivo | Cambio |
|---|---|
| `docker/php/Dockerfile` | Dos etapas nuevas **al final**, después de `runtime` y sin modificarlo: `vendor-dev` (Composer con dependencias de desarrollo) y `dev` (`runtime` + Composer + `vendor/` de desarrollo + envoltorio `with-keys`). El perfil endurecido construye `target: runtime` y no las ejecuta |
| `compose.dev.yaml` | Imagen `pedidos-saas-dev/app:local` (`target: dev`); api en `127.0.0.1:${DEV_APP_PORT:-8081}` (`ports: !override`); anula `read_only`, `cap_drop`, `security_opt` y `tmpfs` (`!reset`); `user: "0:0"` solo en dev; `APP_ENV=local`, `APP_DEBUG=true`, OPcache revisando fechas |
| `src/phpunit.xml` | Variables críticas forzadas con `<server>` y `<env>` (H27) |
| `src/tests/TestCase.php` | Guardia doble de la base de pruebas (H27) |

Verificación estática: con `compose.yaml` solo, la configuración resuelta es **idéntica** a la
de la Fase 4 (imagen `pedidos-saas-hardened/app:local`, `target: runtime`, `127.0.0.1:8080`,
`read_only`, `cap_drop: ALL`, `no-new-privileges`, 4 `tmpfs`, `backend.internal=true`). La imagen
endurecida no se reconstruyó (sigue siendo la de 477 MB); la de dev ocupa **577 MB**.

### 1.2 `user: "0:0"` en desarrollo (problema previsto en la Fase 2, ahora verificado)

Primer `up` de dev: la api entró en bucle de reinicios con
`[entrypoint:api] ERROR: bootstrap/cache/ no es escribible por appuser.` Docker Desktop monta
`C:\` por 9p/drvfs (`aname=drvfs;path=C:\;uid=0;gid=0;metadata`): todo `./src` aparece como
`root:root` con permisos `755`, así que `appuser` (uid 1000) no puede escribir en ninguna parte
del código montado (tampoco funcionarían `php artisan make:*` ni Composer). Se eligió
`user: "0:0"` **solo en `compose.dev.yaml`**. Alternativas descartadas: `chown -R` sobre `src`
(escribiría metadatos en todos los archivos de Windows) y un `tmpfs` en `bootstrap/cache` (la app
arrancaría, pero cualquier otra escritura en `src` fallaría). El perfil endurecido sigue con
`appuser`.

### 1.3 Resultados (perfil dev en marcha a la vez que el endurecido)

| Prueba | Resultado |
|---|---|
| Arranque ordenado dev | db/redis healthy → api (migraciones + seed demo en la base nueva) → worker/scheduler healthy |
| api dev | `/up`, `/api/estado` y `/la-perla` → 200 en `127.0.0.1:8081`; el endurecido sigue en 8080 |
| Vite | `http://127.0.0.1:5173/@vite/client` → 200; `/la-perla` carga `http://localhost:5173/@vite/client`, `.../resources/css/app.css` y `.../resources/js/app.js` |
| Base de dev | `127.0.0.1:5434` responde al `SSLRequest` de PostgreSQL con `N` (es PostgreSQL) |
| Puertos cerrados | 5432, 5433 y 6379 cerrados en 127.0.0.1 |
| Recarga en caliente | Un campo temporal en `GET /api/estado` apareció al instante en el 8081 (sin build ni reinicio, `RestartCount=0`) y **no** en el 8080. Revertido: `git diff -- src/routes/api.php` vacío |
| `php artisan test` | **64 passed (474 assertions)** en 19 s, tras la corrección de H27 |
| Prueba de humo (8081) | TODO OK (login, `/me`, `POST /api/pedidos` 201, `PUT .../estado` 200, comprobante 200) |

---

## 2. Hallazgo H27: las pruebas podían borrar la base de la aplicación

| | |
|---|---|
| **Riesgo** | **Alto** (pérdida de datos) |
| **Archivos** | `src/phpunit.xml`, `src/tests/TestCase.php` |
| **Estado** | **Corregido y verificado** (prueba negativa y positiva) |

### 2.1 Qué pasó (incidente real en el perfil dev)

La primera ejecución de `php artisan test` en el contenedor dev dio 53 aprobadas y 11 fallidas
(10 con **429** y 1 por `APP_DEBUG`). Al investigar se vio que las pruebas **habían corrido contra
la base de desarrollo `pedidos_saas`**: `LazilyRefreshDatabase` ejecutó `migrate:fresh` sobre ella
(quedó con 0 tenants, 0 usuarios y 0 pedidos) y `pedidos_saas_test` siguió sin tablas. Además el
worker de dev procesó los jobs encolados por las pruebas contra la base vacía: **45 `failed_jobs`**.

Alcance del daño: solo los datos demo sembrados minutos antes en la base nueva de
`pedidos-saas-dev`. El perfil endurecido no se vio afectado (2 tenants, 7 pedidos, 0 jobs
fallidos; su api está en otras redes) ni `pedidos-saas_postgres_data`, ni `respaldo-dev.sql`
(no se había importado). Antes de la ejecución se había afirmado que la protección seguía
intacta: **fue un error de análisis**, que este hallazgo documenta.

### 2.2 Causa (verificada en el código de PHPUnit y Laravel)

1. En un contenedor, Compose inyecta `DB_DATABASE=pedidos_saas`, `CACHE_STORE=redis`,
   `QUEUE_CONNECTION=redis`, `APP_DEBUG`... como **variables de entorno reales**; PHP las carga
   en `$_SERVER`.
2. `<env name="..." force="true"/>` de PHPUnit solo hace `putenv()` y `$_ENV[...]`
   (`vendor/phpunit/phpunit/src/TextUI/Configuration/PhpHandler.php`, `handleEnvVariables`,
   líneas 141 y 147). **No toca `$_SERVER`**; solo lo hacen las entradas `<server>` (línea 122).
3. Laravel lee las variables con un repositorio que consulta **`$_SERVER` antes que `$_ENV`**,
   así que usó `pedidos_saas`, Redis como caché (contadores del limitador entre pruebas → 429) y
   Redis como cola (jobs al worker de dev → `failed_jobs`).
4. La guardia de `tests/TestCase.php` leía **`$_ENV` primero**, vio `pedidos_saas_test` y dejó pasar.

El fallo existía antes de esta tarea, pero solo se manifiesta con variables de entorno reales
(contenedores de Compose). En el stack antiguo las variables venían de `src/.env`, que Laravel
no carga en `$_SERVER` si PHPUnit ya las definió, y por eso las pruebas iban a `pedidos_saas_test`.

### 2.3 Corrección

- **`src/phpunit.xml`**: cada variable crítica se fuerza dos veces, con `<server>` y `<env>`:
  `DB_CONNECTION=pgsql`, `DB_HOST=db`, `DB_PORT=5432`, `DB_DATABASE=pedidos_saas_test`, `DB_URL=`,
  `APP_ENV=testing`, `APP_DEBUG=false`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`,
  `SESSION_DRIVER=array`, `MAIL_MAILER=array`, `BROADCAST_CONNECTION=null`, `BCRYPT_ROUNDS=4`.
  Se quitaron `DB_USERNAME` y `DB_PASSWORD` forzados (la contraseña heredada estaba escrita en el
  archivo; ver H1): se usan las que inyecta Compose desde `.env`. Validado contra el XSD de
  PHPUnit 12.5.
- **`src/tests/TestCase.php`**, guardia doble:
  1. antes de arrancar Laravel, `$_SERVER`, `$_ENV` y `getenv()` deben decir **los tres**
     `pedidos_saas_test`;
  2. en `setUpTraits()` (aplicación ya arrancada, **antes** de `RefreshDatabase`), la base que
     Laravel va a usar (`config('database.connections.<conexión>.database')`) debe ser
     `pedidos_saas_test`.
  Si falla, lanza `RuntimeException ... Nothing was executed.`
- Limpieza en dev: `queue:flush` (45 → 0 `failed_jobs`) y `restart api` (el entrypoint volvió a
  sembrar los datos demo porque `tenants` estaba vacía).

### 2.4 Evidencia

**Prueba negativa** (base de dev sembrada; conteos tenants/usuarios/pedidos):

| Prueba | Qué se hizo | Resultado | Conteos antes → después |
|---|---|---|---|
| N1 | `phpunit.xml` real + `exec -e DB_DATABASE=pedidos_saas ... artisan test tests/Feature/ExampleTest.php` | PHPUnit anuló la variable inyectada: la prueba fue a `pedidos_saas_test` (`relation "tenants" does not exist`, porque esa base aún no tenía tablas; en dev sí existen) | 2/4/2 → 2/4/2 |
| N2 | Copia de `phpunit.xml` **sin** el bloque `<php>` (en `/tmp` del contenedor; 0 elementos `<server>`/`<env>`) + `-e DB_DATABASE=pedidos_saas`, `tests/Feature/ExampleTest.php` | `RuntimeException: Tests require the isolated pedidos_saas_test database (DB_DATABASE in $_SERVER is "pedidos_saas"). Nothing was executed.` | 2/4/2 → 2/4/2 |
| N2 | Igual con `tests/Feature/AuthTest.php` (usa `RefreshDatabase`) | Las 7 pruebas abortan con el mismo mensaje; `migrate:fresh` no llega a ejecutarse | 2/4/2 → 2/4/2 |

En las tres, `pedidos_saas_test` siguió con 0 tablas. La segunda comprobación de la guardia
(`setUpTraits`) no llegó a activarse porque la primera aborta antes; **no se probó por separado**.

**Prueba positiva:**

| Paso | Resultado | Base de dev (tenants/usuarios/pedidos/productos) |
|---|---|---|
| Un archivo: `artisan test tests/Feature/AuthTest.php` | 7 passed (33 assertions); `pedidos_saas_test` pasó de 0 a **17 tablas** | 2/4/2/8 → 2/4/2/8 |
| Suite completa: `artisan test` | **64 passed (474 assertions)**, 19,1 s (antes: 11 fallidas, 67,6 s) | 2/4/2/8 → 2/4/2/8; `failed_jobs` 0 → 0; Redis dev db0=0/db1=3 → igual |

Que el Redis y los `failed_jobs` de dev no cambien demuestra que las pruebas ya no usan la caché
ni la cola de desarrollo (desaparecen los 429 y los jobs fallidos).

Nota: el pedido de la prueba de humo posterior recibió el id 33 con solo 2 pedidos en la base.
Los dos de la siembra son el 31 y el 32 (creados a las 06:50:49, antes de las pruebas negativas
y positivas): la secuencia quedó adelantada por el incidente, porque deshacer una transacción no
hace retroceder una secuencia de PostgreSQL. No indica un acceso posterior.

### 2.5 Cómo ejecutar las pruebas con seguridad

```powershell
$dev = @('-f', 'compose.yaml', '-f', 'compose.dev.yaml')
# Una sola vez: crear la base de pruebas en el db de DESARROLLO
docker compose @dev exec -T db sh -c 'createdb -U $POSTGRES_USER pedidos_saas_test'
# Ejecutar (with-keys carga APP_KEY y JWT_SECRET del volumen sin mostrarlos)
docker compose @dev exec -T api with-keys php artisan test
```

- Solo en el perfil de desarrollo (la imagen endurecida no trae `tests/` ni PHPUnit).
- No pases `-e DB_DATABASE=...` ni cambies `phpunit.xml` para apuntar a otra base: la guardia
  abortará, y es lo que debe pasar.
- Si alguna vez ves 429 o jobs fallidos en el worker de dev tras correr pruebas, el aislamiento
  se ha roto: detente y revisa `phpunit.xml`.

---

## 3. Importar `respaldo-dev.sql` en la base de dev (opcional, no ejecutado)

`respaldo-dev.sql` es un volcado de texto de `pg_dump` 16.16: crea las 17 tablas (incluida
`migrations`), no tiene `DROP` y asigna las tablas a `OWNER TO pedidos` (en dev,
`POSTGRES_USER` es `pedidos`: comprobado sin mostrar valores). Por eso **solo se puede importar en
una base vacía**, y sustituye los datos demo de dev. Pasos (Windows PowerShell 5.1, desde la raíz):

```powershell
$dev = @('-f', 'compose.yaml', '-f', 'compose.dev.yaml')
docker compose @dev stop api worker scheduler                       # que nadie use la base
docker compose @dev exec -T db sh -c 'dropdb -U $POSTGRES_USER $POSTGRES_DB && createdb -U $POSTGRES_USER $POSTGRES_DB'
docker compose @dev cp respaldo-dev.sql db:/tmp/respaldo-dev.sql
docker compose @dev exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U $POSTGRES_USER -d $POSTGRES_DB -f /tmp/respaldo-dev.sql'
docker compose @dev start api worker scheduler
```

- `dropdb` borra **solo** la base `pedidos_saas` del perfil dev (los datos demo); no toca
  `pedidos_saas_test`, el perfil endurecido ni `pedidos-saas_postgres_data`.
- Al arrancar, la api ejecuta `migrate --force` ("Nothing to migrate" si el volcado está al día)
  y no siembra (ya hay tenants).
- Las contraseñas de los usuarios vienen del volcado. Las sesiones y tokens JWT antiguos no
  valdrán: el perfil dev tiene su propio `APP_KEY`/`JWT_SECRET`.
- No se usa `Get-Content ... | psql`: Windows PowerShell 5.1 recodifica el texto y antepone un BOM
  (observado en la Fase 4).
- **No verificado**: estos pasos no se ejecutaron.
