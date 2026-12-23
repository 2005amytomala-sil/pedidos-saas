# 06 · Cierre: perfil de desarrollo, hallazgo H27 y balance final

Proyecto: **pedidos-saas**. Fecha: 2026-12-22. Rama: `docker/perfil-dev-y-limpieza`.
Base: [01-diagnostico.md](01-diagnostico.md) a [05-fase4.md](05-fase4.md).

> **Estado del documento:** perfil de desarrollo y H27 (bloque 1, secciones 1–2), limpieza
> (bloque 2, sección 3), respaldo opcional (sección 4) y tabla "Antes vs Después" (bloque 4,
> sección 5), lista de cotejo de los 9 criterios (sección 6) y pruebas en este equipo (sección 7): completos. **Pendiente:**
> Fase 5 (clon limpio y flujo E2E en una máquina ajena) y las capturas que se listan en la
> sección 6 ("Capturas que faltan").
>
> **Actualización (auditoría final, 2026-12-22):** la sección 6 cita ya las capturas de
> `evidencias/perfil_dev/` y `evidencias/cierre_mismo_equipo/`. **Las de `cierre_mismo_equipo/` se tomaron en este mismo
> equipo** (`C:\proyectos\pedidos-saas`, perfil endurecido ya en marcha), **no** en la máquina
> ajena: no cuentan como la Fase 5, que sigue pendiente.
>
> **Actualización (pruebas en este equipo, 2026-12-22):** la sección 7 documenta un clon limpio
> de `main` (`a3f583a`) en una carpeta temporal y una prueba de persistencia en el stack
> principal, con capturas en `evidencias/persistencia_mismo_equipo/`. Con ellas, el criterio 6
> pasa a **Sí** y el 2 a **Sí en este equipo con un clon limpio; falta la máquina ajena**. Se
> hicieron en la misma máquina, con la misma versión de Docker y con la caché de build caliente:
> **no son la validación de la Fase 5**.
>
> Alcance del bloque 2 (con autorización expresa): borrado de `docker-compose.yml` y
> `docker/app/Dockerfile` y corrección de referencias. Sin build, up, down, kill ni stop; sin
> tocar contenedores, volúmenes ni el perfil endurecido; sin operaciones de Git que modifiquen algo.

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

Capturas (`evidencias/perfil_dev/`):

| Captura | Qué muestra |
|---|---|
| `Captura de pantalla 2026-12-22 020537.png` | `docker compose -f compose.yaml -f compose.dev.yaml ps`: los 6 servicios de `pedidos-saas-dev`, con api en `127.0.0.1:8081`, db en `127.0.0.1:5434` y vite en `127.0.0.1:5173`; api, db, redis, worker y scheduler `(healthy)` |
| `Captura de pantalla 2026-12-22 020636.png` | `Test-NetConnection 127.0.0.1` a 5434 y 5173 → `True` (puertos **solo de desarrollo**, abiertos a propósito con el perfil dev levantado) |
| `Captura de pantalla 2026-12-22 020715.png` | `exec api with-keys php artisan test`: **64 passed (474 assertions)** en 18,80 s |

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

## 3. Limpieza del stack heredado (bloque 2)

### 3.1 Archivos borrados (con tu autorización expresa, solo estos dos)

| Archivo | Por qué |
|---|---|
| `docker-compose.yml` | Sustituido por `compose.yaml` + `compose.dev.yaml` (H23). Contenía la contraseña literal de PostgreSQL (H1) y publicaba `0.0.0.0:8000`, `0.0.0.0:5173` y `0.0.0.0:5433` (H5, H6) |
| `docker/app/Dockerfile` | Imagen de una etapa, root y 966 MB (H7, H8); solo la usaba `docker-compose.yml`. Sustituido por `docker/php/Dockerfile` |

La carpeta `docker/app/` quedó vacía y se quitó (Git no versiona carpetas vacías). `dockerfile`
(raíz) y `docker/app/start.sh` ya se habían borrado en la Fase 2. Se borraron con `rm`, sin
operaciones de Git: el borrado aparecerá en `git status` para que tú lo confirmes.

### 3.2 Lo que **no** se tocó y sus consecuencias

- **Contenedores antiguos**: `pedidos-saas-app-1` (`Exited 137`), `-queue-1`, `-vite-1` y `-db-1`
  (`Exited 0`) siguen existiendo, detenidos desde la Fase 3. Ya no se pueden manejar con
  `docker compose -f docker-compose.yml ...`, pero conservan su configuración: un
  `docker start pedidos-saas-db-1` **volvería a abrir el 5433 en `0.0.0.0`**. No los arranques.
  Retirarlos (`docker rm`) es una decisión tuya y no se ha hecho.
- **Volúmenes**: `pedidos-saas_postgres_data`, `pedidos-saas_app_vendor` y
  `pedidos-saas_vite_node_modules` siguen en `docker volume ls` (comprobado tras el borrado).
- **La contraseña heredada** ya no está en ningún archivo del repositorio, pero **sigue en el
  historial de Git** (02-fase1, sección 4.3). Debe considerarse expuesta y no reutilizarse.

### 3.3 Referencias corregidas

Se buscaron `docker-compose.yml`, `docker/app`, `8000` y `5433` en el README, los scripts, los
documentos y los informes (sin contar `vendor/`, `storage/` ni `respaldo-dev.sql`).

| Archivo | Cambio |
|---|---|
| `README.md` | Reescrito (bloque 3): sin el stack heredado, URLs en `127.0.0.1:8080` (dev: 8081), servicio `api` en vez de `app`, cola en Redis, scheduler presente |
| `docs/informe/01-diagnostico.md` | Solo una nota al principio; el contenido es la foto del "Antes" y se conserva |
| `docs/informe/02-fase1.md` | Notas "ya no aplica" en 4.1, en E5 (leía la contraseña de `docker-compose.yml`) y en E6 |
| `docs/informe/03-fase2.md` | Sección 6.2: los dos archivos constan como borrados en el cierre |
| `docs/informe/04-fase3.md` | Nota en la sección 5 (E1/E2 usaban `-f docker-compose.yml`) y en la sección 7 |
| `scripts/verificar-puertos.ps1` | Solo un comentario. El 5433 **se mantiene** en la lista de puertos que deben estar cerrados |
| `requerimientos.md` | Nota en el paso 2: `docker-compose.yml` sustituido y retirado |

Se dejaron a propósito: la línea `docker-compose*.yml` de `.dockerignore` (no molesta y protege),
las menciones de 5433 que describen el "Antes" en los informes y `APP_URL=http://localhost:8000`
en tu `src/.env` local, que no está versionado y no se tocó (en dev no influye: `compose.dev.yaml`
define `APP_URL`, y las variables del contenedor tienen prioridad).

### 3.4 `with-keys`: solo en el perfil de desarrollo (decisión: opción A)

`with-keys` se instala en la etapa `dev` del Dockerfile, no en `runtime`:

- **Desarrollo**: `APP_ENV=local`, así que el entrypoint no guarda la configuración en caché. Un
  `docker compose exec` arranca un proceso nuevo que **no hereda** el `APP_KEY` ni el `JWT_SECRET`
  que el entrypoint exportó (en `.env` van vacíos; viven en el volumen `app_keys`). `with-keys`
  los carga del volumen sin imprimirlos. **Todo** `php`/`php artisan` por `exec` en dev debe
  usarlo. Verificado en el bloque 1 (`with-keys php artisan test`).
- **Endurecido**: `APP_ENV=production`; el entrypoint guarda la configuración en caché al arrancar
  (con las claves) en `bootstrap/cache` (tmpfs). `php artisan` por `exec` funciona **sin**
  `with-keys` (verificado en las Fases 2 y 4 con `config:show` y `schedule:list`). Escribir
  `with-keys` ahí fallaría porque no existe en la imagen. Esto se deduce del Dockerfile y **no se
  ejecutó**.
- Alternativa no aplicada (opción B): copiar `with-keys` también a `runtime`. Requiere reconstruir
  la imagen endurecida.
- Revisión de los comandos de `docs/informe/`: los `exec ... php`/`php artisan` de 03, 04 y 05 son
  del perfil endurecido (sin `with-keys`, correcto); los del perfil de desarrollo en este
  documento ya lo usan. El README lo explica en "Ejecutar comandos `php artisan` dentro de los
  contenedores".

---

## 4. Importar `respaldo-dev.sql` en la base de dev (opcional, no ejecutado)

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

---

## 5. Tabla consolidada "Antes vs Después" (bloque 4)

Cada fila resume lo medido en el informe indicado. **Verificado** = comprobado en este equipo
con el perfil en marcha; **parcial** o **no verificado** se explica en la columna de notas.

| # | Aspecto | Antes (Fase 0) | Después | Estado | Fuente |
|---|---|---|---|---|---|
| 1 | Archivos de Compose | `docker-compose.yml` único, sin `name:` ni `env_file`, dev y producción mezclados | `compose.yaml` (proyecto `pedidos-saas-hardened`) + `compose.dev.yaml` (`pedidos-saas-dev`), volúmenes separados; el heredado, retirado | Verificado | 02, 06 §3 |
| 2 | Secretos | Contraseña de PostgreSQL literal en el compose y en `src/.env.example` | Un `.env` no versionado; `.env.example` con marcadores; `APP_KEY`/`JWT_SECRET` generados en el volumen `app_keys`; sin `.env` en la imagen | Verificado. **Pendiente:** la contraseña antigua sigue en el historial de Git (no reutilizarla) | 02, 03 |
| 3 | Tamaño de imagen | 966 MB × 2 imágenes (app y queue), Debian, una etapa | 477 MB, una sola imagen para api, worker y scheduler, multietapa Alpine (−50,6 % por imagen) | Verificado | 03 §3.1 |
| 4 | Usuario | api y queue como `root` (uid 0) | api, worker y scheduler como `appuser` (uid 1000); `redis-server` uid 999; `postgres` uid 70 | Verificado | 03 §3.2, 05 §3 |
| 5 | Endurecimiento del contenedor | Ninguno | api, worker, scheduler: `read_only`, `cap_drop: ALL`, `no-new-privileges`, `tmpfs` | Verificado. db y redis no lo llevan (justificado en 05 §6) | 03 §3.4 |
| 6 | Código en la imagen | Dependía del bind mount `./src` | Código y `vendor/` dentro de la imagen; el perfil endurecido no monta nada | Verificado | 03 |
| 7 | Servidor web | `php artisan serve` | FrankenPHP (Caddy), modo clásico, puerto 8080 sin root | Verificado | 03 |
| 8 | Puertos en el host | `0.0.0.0:8000`, `0.0.0.0:5173`, `0.0.0.0:5433` (5433 abierto también desde la red local) | Solo `127.0.0.1:8080`; 5432, 5433, 5434 y 6379 cerrados | Verificado. Acceso desde **otro** equipo de la red: no probado | 04 |
| 9 | Redes | Solo la red por defecto | `frontend` + `backend` (`internal: true`); worker y scheduler sin salida a Internet | Verificado (desde worker y scheduler; no desde db/redis) | 04 §4.5 |
| 10 | Redis | No existía; colas y caché en PostgreSQL | Redis 7.4 con contraseña y AOF; `phpredis`; tabla `jobs` de PostgreSQL = 0 | Verificado | 03 §3.3 |
| 11 | Scheduler | No existía | Servicio `scheduler` (`schedule:work`), healthy, 2 tareas diarias programadas | Parcial: la ejecución real de las tareas diarias **no se verificó** | 05 §1.2 |
| 12 | Healthchecks | Solo `db` | Los 5 servicios con healthcheck y `(healthy)` | Verificado. Límites: `/up` no mira BD/Redis; la sonda del worker no detecta un worker colgado | 05 §1 |
| 13 | Reinicio | Sin `restart`; el worker se paró a la hora (`Exited 0`) y nadie lo levantó (observado) | `unless-stopped`: salida limpia → reinicio en 2,7 s; SIGKILL desde la VM → reinicio en ~1 s; `docker kill`/`stop` se respetan como paradas manuales; salida real por `--max-time` → reinicio sin intervención | Verificado. OOM real: no probado | 05 §4–5; captura `cierre_mismo_equipo/…023333.png` |
| 14 | Arranque ordenado | `app` esperaba a `db` | db/redis healthy → api healthy → worker/scheduler | Verificado (`docker compose events`) | 05 §5.4 |
| 15 | Persistencia de `storage/` | Bind mount de Windows | Volumen `app_storage`; comprobantes e imágenes sobreviven a `down`/`up` | Verificado | 03, 05 §5.5 |
| 16 | Puesta en marcha | Manual: composer install, key:generate, jwt:secret, migrate, seed | Copiar `.env` y `docker compose up -d --build`: claves, migraciones y seed automáticos | Parcial: verificado en este equipo, también con un **clon limpio de `main` en una carpeta temporal** (api healthy en 9,1 s, con caché caliente; 06 §7.1). **Clon limpio en otra máquina (Fase 5): no verificado**; primer arranque en frío dentro de los 120 s: no medido | 03, 05 §10, 06 §7.1 |
| 17 | Logs | A archivo (`single`) | `stderr`, visibles en `docker compose logs` | Verificado | 03 |
| 18 | Aislamiento de las pruebas | Con variables de Compose, las pruebas podían borrar la base de la app (H27, incidente real en dev) | `phpunit.xml` con `<server>`+`<env>` y guardia doble en `TestCase.php`; 64 pruebas pasan sin tocar la base de dev | Verificado (prueba negativa y positiva); la segunda guardia no se probó por separado | 06 §2 |
| 19 | Perfil de desarrollo | Mezclado con el de producción | Imagen `dev` propia, recarga en caliente, Vite, BD en `127.0.0.1:5434`; no altera el endurecido | Verificado | 06 §1 |
| 20 | Archivos heredados | `dockerfile` (raíz), `docker/app/start.sh`, `docker/app/Dockerfile`, `docker-compose.yml` | Borrados (los dos primeros en la Fase 2; los otros dos en el cierre) | Hecho. Los contenedores antiguos siguen existiendo, detenidos | 03 §6.2, 06 §3 |

Recursos en reposo del perfil endurecido: unos 174 MiB en total (05 §5.6). No hay medida
equivalente del "Antes", así que no se compara.

## 6. Lista de cotejo

Criterios literales de la ficha. Marcas: **Sí** = verificado y con al menos una captura legible
en `docs/informe/evidencias/`; **Parcial** = verificado solo en parte, o verificado sin captura;
**No verificado** = pendiente de prueba. Las capturas se revisaron una por una (2026-12-22); al
lado de cada una se indica qué muestra.

| # | Criterio (literal) | Marca | Evidencia | Observaciones |
|---|---|---|---|---|
| 1 | Estructura declarativa y secretos: compose.yaml define services, networks, volumes y env_file. El repositorio incluye .env.example y no expone archivos .env ni credenciales reales. | **Parcial** | `compose.yaml` (services, networks, volumes y `env_file: .env` en `x-app`). Capturas `fase_1/…203023.png` (`config --services/--networks/--volumes`), `fase_1/…203138.png` (`git ls-files` sin `.env`, `git check-ignore` de `.env` y `src/.env`, `.env.example` con marcadores `CAMBIAR_…` y `APP_KEY=`/`JWT_SECRET=` vacíos). Comprobado hoy: 0 archivos versionados actuales contienen la contraseña antigua; ningún `.env` se versionó nunca en ninguna rama | Los archivos actuales cumplen. Falta un punto: la contraseña de desarrollo anterior **sigue en el historial de Git** (en `docker-compose.yml`, `src/.env.example` y `src/phpunit.xml` de commits antiguos). Decisión: **no se reescribe el historial**; el riesgo residual se documenta más abajo ("Riesgo residual: contraseña antigua en el historial de Git") |
| 2 | Despliegue limpio reproducible: al clonar y copiar .env.example a .env, el proyecto levanta sin editar código fuente mediante docker compose up -d --build. | **Sí en este equipo con un clon limpio; falta la máquina ajena** | Clon limpio de `main` (`a3f583a`) en `%TEMP%\pedidos-clean`, proyecto `pedidos-saas-clean`, `APP_PORT=8090`, volúmenes nuevos (06 §7.1). Capturas `persistencia_mismo_equipo/clon_limpio_mismo_equipo/clon-1-clone-y-env.png` (`git clone`, `Copy-Item .env.example .env`, `APP_PORT=8090` y `APP_URL`), `clon-2-up-build-tiempo.png` (`up -d --build` en 18,6 s; los 4 volúmenes `Created`; api `Healthy` a los 9,1 s), `clon-3-ps-whoami-id-5432.png` (5 servicios healthy, `appuser`, uid 1000, 5432 cerrado), `clon-4-verificar-puertos.png` (`-ApiPort 8090`: `RESULTADO: OK`), `clon-5-6379-y-smoke-test.png` (6379 cerrado; `smoke-test.ps1` `TODO OK`) y `clon-6-logs-stats.png` (`GenerateOrderReceipt … DONE`; `stats`). README, "Inicio rápido" | **Límites:** misma máquina, misma versión de Docker y caché de build caliente (los 18,6 s no son un primer arranque en frío; la imagen usa la etiqueta fija `pedidos-saas-hardened/app:local`, la misma del stack principal). **No es la validación de la Fase 5**: falta repetirlo en una máquina ajena, sin caché, y medir ahí el primer arranque dentro de los 120 s del `start_period` (05 §10). Se editó `.env` (puerto y contraseñas), no código fuente |
| 3 | Multi-stage build optimizado: el Dockerfile separa fase de compilación y runtime, incluye .dockerignore y excluye herramientas de compilación y dependencias de desarrollo. | **Sí** | `docker/php/Dockerfile`: etapas `php-base`, `vendor` (Composer `--no-dev`), `assets` (Node) y `runtime`; `.dockerignore`. En la imagen: sin `composer`, `git`, `node`, `npm`, `install-php-extensions`, `tests/` ni `phpunit.xml`; 477 MB frente a 966 MB (03 §2–3). Capturas `fase_2/…224424.png` y `…224436.png` (477 MB) y `fase_2/…224500.png` y `…224513.png` (`docker history`: `USER appuser`, capas) | Las etapas `vendor-dev` y `dev` existen al final del Dockerfile solo para el perfil de desarrollo. El perfil endurecido construye `target: runtime` y no las incluye. Ninguna captura muestra la ausencia de composer/git/node (está en el texto de 03 §3.2); conviene añadirla (03 §5, E2) |
| 4 | Ejecución sin usuario root: docker compose exec -it <api/worker> whoami e id confirman un usuario no privilegiado; los permisos de escritura se limitan a los directorios requeridos por Laravel. | **Sí** | `whoami` → `appuser` e `id` → `uid=1000(appuser)` en api, worker y scheduler; escritura solo en `storage/`, `bootstrap/cache` (tmpfs), `/tmp`, `/config`, `/data` y `app_keys` (solo la api); raíz en solo lectura (03 §3.2 y §3.4). Capturas `fase_2/…224436.png` (api `whoami`/`id`), `…224447.png` (worker y scheduler `id`; `ls -ld`: `/var/www/html` de root, `bootstrap/cache` de appuser `drwx------`), `…224500.png` (`touch /var/www/html/x` → `Read-only file system`) | Se usó `exec -T` en lugar de `-it` (mismo resultado, sin terminal interactiva). En la captura, la salida de `worker whoami` no se ve (solo su `id`); conviene repetirla |
| 5 | Red aislada y cierre de puertos: PostgreSQL (5432) y Redis (6379) usan expose: o red bridge interna sin ports:. Un intento de conexión desde el host es rechazado, mientras la API conecta por nombre DNS interno. | **Sí** | `db` y `redis` solo con `expose` en la red `backend` (`internal: true`), sin `ports`. Capturas `fase_3/…232808.png` (`verificar-puertos.ps1`: 5432/5433/5434/6379 cerrados, API 200), `…232836.png` (`PortBindings` `{}` en db y redis; `Test-NetConnection 5432` → `False`), `…232842.png` (6379 → `False`); "Antes": `fase_3/antes-5433-abierto.png`. Conexión por DNS interno: 04 §4.5 (`DB_HOST=db`, `REDIS_HOST=redis`, PostgreSQL OK, Redis PING) | La parte "la API conecta por nombre DNS interno" está verificada en el texto, pero **no tiene captura**: conviene capturar 04 §5, E5 |
| 6 | Persistencia con volúmenes nombrados: PostgreSQL y Redis usan volúmenes nombrados (sin bind mounts de código). Tras docker compose down y docker compose up -d, los registros creados permanecen intactos. | **Sí** | Volúmenes nombrados `postgres_data`, `redis_data`, `app_storage`, `app_keys`; sin bind mounts en el endurecido (captura `fase_1/…203125.png`: `bind=[]` en todos). `down` + `up -d` sin `-v` verificado tres veces: mismos pedidos y comprobantes, token anterior válido, "Nothing to migrate", AOF de Redis cargado (03 §3.3, §3.4; 05 §5.5). **Con captura** (06 §7.2, stack principal `pedidos-saas-hardened`): `persistencia_mismo_equipo/persistencia-1-antes.png` (`count(*)` = 9 y `max(id)` = 9 en `orders`), `persistencia-2-despues.png` (`docker compose down` sin `-v`: solo contenedores y redes `Removed`; `up -d`; `ps`) y `persistencia-2-despues2.png` (otra vez 9 y 9; los 5 servicios `(healthy)`) | Comprobado en este equipo. Las capturas cubren los registros de PostgreSQL; los comprobantes, el token y Redis siguen respaldados por el texto (05 §5.5). Las consultas `psql` se ejecutaron en **Git Bash** (ver la nota de la sección 7.3) |
| 7 | Healthchecks y orden de arranque: PostgreSQL (pg_isready), Redis (redis-cli ping) y la API muestran estado healthy en docker compose ps; la API y el Worker dependen de BD/Redis con condition: service_healthy. | **Sí** | `compose.yaml`: `pg_isready`, `redis-cli ping` (autenticado), `curl /up`; api con `depends_on` db y redis `service_healthy`; worker y scheduler con db, redis y api `service_healthy`. Orden comprobado con `docker compose events` (05 §5.4). Captura `fase_4/…010030.png` (`docker compose ps`: los 5 `(healthy)`) | El orden de arranque solo está en el texto (05 §5.4), sin captura; si se quiere, capturar 05 §7 C4 |
| 8 | Reinicio automático (resiliencia): los servicios críticos tienen política restart configurada; tras forzar la detención de un contenedor, Docker lo reinicia automáticamente y recupera el servicio. | **Sí** (con observación) | `restart: unless-stopped` en los 5 servicios. Proceso que termina por sí solo (`exec worker kill -TERM 1`) → reiniciado en 2,6 s y healthy en 5,0 s; Redis igual (menú vuelve a 200). Caída abrupta por SIGKILL desde la VM, sin la API de Docker → reiniciado solo (`RestartCount` +1, salida 137). Capturas `fase_4/…010119.png` y `…010136.png` (salida-worker y salida-redis: `RESULTADO … reinicio automatico: SI`), `…011954.png` y `sigkill-host-worker-ok.png` (SIGKILL: `reinicio automatico: SI`, `exit=0`), `…010232.png` (resumen). **Hora real de `--max-time`:** `cierre_mismo_equipo/…023333.png` (`docker compose logs --tail 30 worker`) muestra `07:18:50 Worker STOPPED Maximum run time exceeded` seguido de un nuevo arranque del entrypoint (`arrancando como usuario appuser`, `ejecutando: php artisan queue:work …`) sin intervención manual, y después el worker procesando jobs | **Observación:** en este Docker (Engine 29.10.1), `docker stop` y `docker kill` cuentan como **parada manual** y `unless-stopped` **no** los reinicia (capturas `…010157.png` y `…010232.png`: `kill-worker`, `kill-redis` y `stop-worker` → "reinicio automatico: NO"). Docker solo reinicia cuando el proceso cae por una causa ajena a su API (fallo, salida por `--max-time`, SIGKILL del núcleo como en un OOM). Por eso "forzar la detención" se demuestra matando el proceso, no con `docker kill`. **Reinicio del motor de Docker: verificado en este equipo** (05 §10): tras reiniciar Docker Desktop, los 5 servicios volvieron solos y `healthy` (los mismos contenedores, `CREATED 20 hours ago`) y el contenedor antiguo `pedidos-saas-db-1` siguió `Exited`, sin puertos. Capturas `cierre_mismo_equipo/reinicio-motor-1-ps-al-volver.png` (5 en `Up About a minute (healthy)`), `reinicio-motor-2-contenedor-antiguo-detenido.png` y `reinicio-motor-3-ps-healthy.png` (`Up 3 minutes (healthy)`). No se probó un OOM real (05 §5.3, §10). Cómo repetirlo: README, "Cómo comprobar el reinicio automático" |
| 9 | Flujo E2E y diagnóstico en vivo: autenticación Sanctum/JWT con contexto Tenant operativa; POST /pedidos/ y PUT /pedidos/{id}/estado responden correctamente; docker compose logs -f evidencia ejecución de Background Jobs en cola y docker compose stats muestra consumo estable. | **Parcial** (máquina ajena: Fase 5) | En este equipo: `smoke-test.ps1` TODO OK (login JWT 200, `/me` con tenant `la-perla`, `POST /api/pedidos` 201, `PUT /api/pedidos/{id}/estado` 200, comprobante 200) (03 §3.4, 05 §5.5); logs del worker con `GenerateOrderReceipt … DONE` (03 §3.3). Capturas `cierre_mismo_equipo/…023258.png` (`smoke-test.ps1` contra `127.0.0.1:8080`: login 200, `/me` rol admin y tenant `la-perla`, `POST /api/pedidos` 201 con id 8 en `recibido`, `PUT /api/pedidos/8/estado` 200 `confirmado`, comprobante 200; `TODO OK`), `cierre_mismo_equipo/…023333.png` (logs del worker: `App\Jobs\GenerateOrderReceipt … RUNNING` / `DONE` a las 07:32:49) y `fase_4/…010254.png` (`docker compose stats --no-stream`: worker, scheduler, api y db; la fila de redis queda fuera de la imagen) | Las capturas de `cierre_mismo_equipo/` son **de este mismo equipo**, no de la máquina ajena. Los logs se capturaron con `logs --tail 30`, no en vivo con `-f`. `stats` es **una sola muestra**, no una observación en el tiempo ("consumo estable" sin medir). La autenticación es JWT (`php-open-source-saver/jwt-auth`), no Sanctum. Las rutas reales son `/api/pedidos` y `/api/pedidos/{id}/estado`. Falta repetirlo en otra máquina (Fase 5) |

Capturas complementarias, no citadas en las filas anteriores:

| Captura | Qué muestra | Criterios |
|---|---|---|
| `fase_0/Captura de pantalla 2026-12-21 175156.png` | **Antes:** stack antiguo con `docker-compose.yml`; `docker compose ps` con `0.0.0.0:8000`, `0.0.0.0:5433` y `0.0.0.0:5173` publicados; `docker compose images` con `pedidos-saas-app` y `pedidos-saas-queue` de **966 MB** cada una; `exec app whoami` → `root` | 3, 4, 5 |
| `fase_0/Captura de pantalla 2026-12-21 175210.png` | **Antes:** `exec app id` → `uid=0(root)`; `Test-NetConnection localhost -Port 5433` → `True`; `docker compose stats --no-stream` del stack antiguo | 4, 5, 9 |
| `fase_1/Captura de pantalla 2026-12-21 203008.png` | Fase 1: `copy .env.example .env`, `git status` limpio y `docker compose config --quiet` con `exit=0` en el perfil endurecido y en el de desarrollo | 1, 2 |

### Resultado

**Provisional: no se puede emitir hasta la Fase 5.** En este equipo, el estado corresponde a
**Aprobado con observaciones**: 6 criterios en Sí (3, 4, 5, 6, 7, 8), 2 en Parcial (1, 9) y 1 en
"Sí en este equipo con un clon limpio; falta la máquina ajena" (2).

**Resumen técnico:** el perfil endurecido usa una imagen multietapa de 477 MB (−50,6 %),
corre sin root y con el sistema de archivos en solo lectura y sin capacidades, y solo publica
la API en `127.0.0.1:8080`. PostgreSQL y Redis quedan en una red interna sin puertos en el host. Los
5 servicios tienen healthcheck, arranque ordenado y `restart: unless-stopped`, comprobado ante la caída
real de un proceso (`docker stop`/`kill` se tratan como paradas manuales) y ante la salida real
del worker por `--max-time`. Un clon limpio de `main` levantó en este equipo sin tocar código, y
los pedidos sobrevivieron a `down`/`up` (sección 7). Pendiente: el clon limpio y el flujo E2E en
una máquina ajena (Fase 5) y varias muestras de `stats`. La contraseña antigua que
sigue en el historial de Git queda como riesgo residual documentado (abajo).

### Riesgo residual: contraseña antigua en el historial de Git

- **Qué queda:** el valor de la contraseña de desarrollo anterior de PostgreSQL
  (`POSTGRES_PASSWORD` / `DB_PASSWORD`) sigue en commits antiguos de `docker-compose.yml`,
  `src/.env.example` y `src/phpunit.xml`. No está en ningún archivo actual del repositorio
  (comprobado en la auditoría final: 0 coincidencias en el árbol de `main`).
- **Decisión:** no se reescribe el historial de Git.
- **Por qué el riesgo es bajo:** esa contraseña **no protege ningún servicio expuesto**. Ni el
  perfil endurecido ni el de desarrollo la usan: sus credenciales salen del `.env` local, que nunca
  se ha versionado. La única base que la usa es la del stack antiguo (`pedidos-saas-db-1`,
  volumen `pedidos-saas_postgres_data`), y ese contenedor está detenido (`Exited`) desde la
  Fase 3, sin ningún puerto publicado activo.
- **Condición para que siga así:** no volver a arrancar los contenedores antiguos
  (`docker start pedidos-saas-db-1` reabriría el 5433 en `0.0.0.0` con esa contraseña; ver
  sección 3.2).
- **Regla:** la contraseña se considera expuesta y **no debe reutilizarse** en ningún `.env`, en
  ningún entorno ni en ningún otro servicio.

### Capturas que faltan para subir marcas

| Criterio | Captura sugerida | Comando |
|---|---|---|
| 9 | Varias muestras de `stats` (la prueba de humo y los logs de jobs ya tienen captura en `cierre_mismo_equipo/`, de este equipo); repetir todo en la máquina ajena | `docker compose stats` (sin `--no-stream`, unos minutos); en la Fase 5, `scripts\smoke-test.ps1` o el flujo con `curl` del README y `docker compose logs -f worker` |
| 5 | Conexión por DNS interno desde api y worker | 04 §5, E5 |
| 3 / 4 | Ausencia de composer/git/node; `whoami` del worker | 03 §5, E2; `docker compose exec worker whoami` |
| 2 | Clon limpio completo en una máquina ajena, sin caché (el de este equipo ya está en 06 §7.1) | Fase 5 |

Nota: la captura `fase_4/…011954.png` muestra que la prueba `sigkill-host-worker` **del script**
sí se ejecutó (01:17:57, `RESULTADO: OK`, `exit=0`); 05 §10 ya lo recoge.

---

## 7. Pruebas en este equipo: clon limpio y persistencia (2026-12-22)

Las dos pruebas se hicieron **en este mismo equipo**, con la misma versión de Docker. Se ejecutaron
a mano y aquí se documentan a partir de los datos anotados y de las capturas. Capturas en
`docs/informe/evidencias/persistencia_mismo_equipo/` (las del clon, en su subcarpeta
`clon_limpio_mismo_equipo/`).

### 7.1 Clon limpio de `main` en una carpeta temporal

| Paso | Resultado |
|---|---|
| Origen | `git clone` del repositorio en `%TEMP%\pedidos-clean`: `main` en `a3f583a` |
| `.env` | `Copy-Item .env.example .env` y edición de `.env` (no de código): `APP_PORT=8090` y `APP_URL=http://127.0.0.1:8090`, para no chocar con el stack principal en 8080; contraseñas propias (no se muestran) |
| Proyecto | `docker compose -p pedidos-saas-clean`: contenedores, redes y volúmenes propios (`pedidos-saas-clean_*`), separados de `pedidos-saas-hardened` |
| `up -d --build` | **18,6 s** (`Measure-Command`, 18 616 ms), **con caché caliente**. Los 4 volúmenes se crean vacíos (`Created`); redis `Healthy` a los 2,8 s, db a los 4,5 s y **api a los 9,1 s** (claves, migraciones y seed automáticos) |
| Salud | Los **5 servicios healthy** (`docker compose -p pedidos-saas-clean ps`) |
| Usuario | `exec -T api whoami` → `appuser`; `exec -T worker id` → `uid=1000(appuser) gid=1000(appuser)` |
| Puertos | `Test-NetConnection 127.0.0.1` a 5432 y 6379 → `TcpTestSucceeded : False` (cerrados). Solo se publica `127.0.0.1:8090->8080/tcp` |
| `verificar-puertos.ps1 -ApiPort 8090` | 5432, 5433, 5434 y 6379 cerrados en `127.0.0.1`, `localhost (::1)` y `localhost (127.0.0.1)`; `/up` en 8090 → 200; 8090 cerrado en las IPv4 de la red local; `RESULTADO: OK` |
| `smoke-test.ps1 -BaseUrl http://127.0.0.1:8090` | `/up` 200, login 200, `/me` 200 (rol admin, tenant `la-perla`), `POST /api/pedidos` 201 (id 3, `recibido`), `PUT /api/pedidos/3/estado` 200 (`confirmado`), comprobante 200; **`TODO OK`** |
| Jobs | `logs --tail 20 worker`: el entrypoint arranca como `appuser`, toma `APP_KEY` y `JWT_SECRET` del volumen de claves (sin mostrarlos) y ejecuta `queue:work redis`; dos `App\Jobs\GenerateOrderReceipt … DONE` (04:02:41 UTC) |
| Recursos | `stats --no-stream`: una sola muestra (api 70,22 MiB, db 45,97 MiB, worker 38,56 MiB, scheduler 31,7 MiB, redis 4,98 MiB) |
| Limpieza | `down -v` **solo del proyecto `pedidos-saas-clean`** (borra sus volúmenes de prueba; el stack principal y sus volúmenes no se tocan) |

| Captura | Qué muestra |
|---|---|
| `clon_limpio_mismo_equipo/clon-1-clone-y-env.png` | `git clone … pedidos-clean` (704 objetos), `Copy-Item .env.example .env`, `notepad .env` y `Select-String`: `APP_PORT=8090`, `APP_URL=http://127.0.0.1:8090` |
| `clon_limpio_mismo_equipo/clon-2-up-build-tiempo.png` | `Measure-Command { docker compose -p pedidos-saas-clean up -d --build }`: redes y 4 volúmenes `Created`, redis/db/api `Healthy` (2,8 / 4,5 / 9,1 s), worker y scheduler `Started`; `TotalSeconds : 18,6161838` |
| `clon_limpio_mismo_equipo/clon-3-ps-whoami-id-5432.png` | `ps`: los 5 `(healthy)`, api en `127.0.0.1:8090->8080/tcp`; `whoami` → `appuser`; `id` del worker → uid 1000; 5432 → `False` |
| `clon_limpio_mismo_equipo/clon-4-verificar-puertos.png` | `verificar-puertos.ps1 -ApiPort 8090`: todos los puertos de BD y Redis cerrados, API 200, `RESULTADO: OK` |
| `clon_limpio_mismo_equipo/clon-5-6379-y-smoke-test.png` | 6379 → `False`; `smoke-test.ps1` contra 8090: `TODO OK (pedido 3)` |
| `clon_limpio_mismo_equipo/clon-6-logs-stats.png` | Logs del worker con `GenerateOrderReceipt … DONE`; `stats --no-stream` de los 5 contenedores. Además, una consulta `psql` con comillas anidadas dentro de `sh -c` lanzada **desde PowerShell 5.1** que devuelve una fila vacía (`--`, `(1 row)`): es el caso de la nota 7.3. Al final, un `down` (sin `-v`) y un `up -d` del mismo proyecto de prueba |

El `down -v` final del proyecto de prueba no tiene captura.

### 7.2 Persistencia en el stack principal (`pedidos-saas-hardened`)

Desde Git Bash, en `C:\proyectos\pedidos-saas` (rama `main`), con
`docker compose exec -T db sh -c 'psql … -t -A -c "select count(*) from orders;"'` y lo mismo con
`max(id)`:

| Momento | `count(*)` de `orders` | `max(id)` | Servicios |
|---|---|---|---|
| Antes de `docker compose down` | **9** | **9** | En marcha |
| `docker compose down` (**sin `-v`**) | — | — | Se eliminan los 5 contenedores y las 2 redes; ningún volumen |
| `docker compose up -d` | — | — | db y redis `Healthy` (2,5 / 2,8 s), api `Healthy` (5,4 s), worker y scheduler `Started` |
| Después | **9** | **9** | Los **5 `(healthy)`** |

| Captura | Qué muestra |
|---|---|
| `persistencia_mismo_equipo/persistencia-1-antes.png` | `pwd` = `/c/proyectos/pedidos-saas`; `count(*)` → `9` y `max(id)` → `9` |
| `persistencia_mismo_equipo/persistencia-2-despues.png` | `docker compose down`: 5 contenedores y 2 redes `Removed` (ningún volumen); `docker compose up -d`; `ps` recién arrancado (scheduler aún `health: starting`) |
| `persistencia_mismo_equipo/persistencia-2-despues2.png` | `count(*)` → `9` y `max(id)` → `9`; `ps`: los 5 `Up About a minute (healthy)` |

### 7.3 Límites y nota sobre las comillas

- **Misma máquina y misma versión de Docker.** No descarta diferencias de otro equipo (otra
  versión de Docker, otro sistema, finales de línea, puertos ocupados).
- **Caché caliente.** Las capas base y las dependencias ya estaban en la caché de build, y la
  imagen usa la etiqueta fija `pedidos-saas-hardened/app:local` (la misma del stack principal).
  Los 18,6 s y los 9,1 s **no** miden un primer arranque en frío.
- **No es la validación de la Fase 5.** Sigue pendiente el clon limpio y el flujo E2E en una
  máquina ajena.
- **Comillas anidadas dentro de `sh -c '...'`** (por ejemplo, la consulta `psql` de 7.2): se
  ejecutan en **Git Bash**. En **Windows PowerShell 5.1** devuelven vacío, porque PowerShell
  altera las comillas dobles al pasarlas a `docker.exe` (observado en `clon-6-logs-stats.png`).
  Los comandos no se cambiaron; solo se indica dónde ejecutarlos.
