# 01 · Diagnóstico de seguridad y despliegue (Fase 0)

Proyecto: **pedidos-saas**, backend SaaS multitenant de pedidos para restaurantes
(Laravel 13, PHP 8.4, PostgreSQL 16, JWT, panel Blade/Alpine/Tailwind con Vite).
Fecha del diagnóstico: 2026-12-21. Rama de trabajo: `docker/fase-1-auditoria-compose`.

Alcance: solo lectura. No se cambió código ni configuración, no se hizo build/up/down
y no se ejecutó ninguna operación de Git que modifique algo. Los secretos se nombran
por variable y nunca por su valor.

> **Nota posterior (2026-12-22):** este documento es la foto del estado "Antes" y no se ha
> reescrito. `docker-compose.yml`, `dockerfile` (raíz), `docker/app/Dockerfile` y
> `docker/app/start.sh` ya no existen en el repositorio: `dockerfile` (raíz) y `docker/app/start.sh`
> se retiraron en la Fase 2, y `docker-compose.yml` y `docker/app/Dockerfile` en el cierre
> ([06-cierre.md](06-cierre.md), sección 3).
>
> Capturas de este estado "Antes": `evidencias/fase_0/Captura de pantalla 2026-12-21 175156.png`
> y `… 175210.png` (puertos en `0.0.0.0`, imágenes de 966 MB, `root`, 5433 abierto). Se describen
> en [06-cierre.md](06-cierre.md), sección 6, "Capturas complementarias".

Archivos revisados: `docker-compose.yml`, `dockerfile` (raíz), `docker/app/Dockerfile`,
`docker/app/start.sh`, `.dockerignore`, `.gitignore`, `src/.gitignore`,
`src/.env.example`, `README.md`, `requerimientos.md`, `src/bootstrap/app.php`,
`src/routes/{api,web,console}.php`, `src/config/{queue,cache,filesystems,session,jwt,logging,database}.php`,
`src/composer.json`, `src/composer.lock`, `src/app/Jobs/*`, el uso de `Storage` en `src/app`
y `src/database/seeders/*`.

---

## 1. Inventario: cómo está hoy el despliegue

### 1.1 Servicios (`docker-compose.yml`, modo desarrollo)

| Servicio | Imagen / build | Comando | Puertos publicados | Volúmenes | Usuario (verificado) | Healthcheck | restart |
|---|---|---|---|---|---|---|---|
| `app` | build `docker/app/Dockerfile` (`php:8.4-cli`, Debian) | `php artisan storage:link --force && php artisan serve --host=0.0.0.0 --port=8000` | `0.0.0.0:8000->8000` | bind `./src:/var/www/html` y volumen `app_vendor` en `vendor/` | `root` (uid=0) | no tiene | no tiene |
| `queue` | el mismo build (otra imagen de 966 MB con nombre distinto) | `php artisan queue:work --tries=3 --max-time=3600` | ninguno (`expose 8000` heredado del Dockerfile) | bind `./src` y `app_vendor` | `root` (uid=0) | no tiene | no tiene |
| `vite` | `node:22-alpine` | `npm install && npm run dev -- --host 0.0.0.0` | `0.0.0.0:5173->5173` | bind `./src` y volumen `vite_node_modules` | no verificado (imagen oficial, root por defecto) | no tiene | no tiene |
| `db` | `postgres:16-alpine` | por defecto | `0.0.0.0:5433->5432` | volumen nombrado `postgres_data` | `docker exec` entra como root; el proceso `postgres` corre como usuario `postgres` (comportamiento de la imagen oficial, no verificado con `ps`) | `pg_isready` | no tiene |

- **Redis: no existe.** Colas en `QUEUE_CONNECTION=database` y caché en `CACHE_STORE=database`.
- **Scheduler: no existe.** `routes/console.php` define `idempotency:prune` y `queue:prune-failed`
  como tareas diarias, pero ningún contenedor ejecuta `schedule:work` (el README lo reconoce).
- **Red:** la red por defecto `pedidos-saas_default` (bridge creada por Compose; no hay una red propia declarada).
- **Volúmenes nombrados:** `pedidos-saas_app_vendor`, `pedidos-saas_postgres_data`, `pedidos-saas_vite_node_modules`.
  `storage/` (logs, comprobantes, imágenes subidas) vive en el bind mount `./src/storage`.
- **Variables de entorno:** Laravel lee `src/.env` porque `./src` está montado; Compose no usa `env_file`.
  La contraseña de PostgreSQL está escrita literalmente en `docker-compose.yml`.

### 1.2 Imágenes y estado actual (verificado con `docker images` / `docker ps`)

- `pedidos-saas-app:latest` y `pedidos-saas-queue:latest`: **966 MB cada una** (línea base de tamaño "Antes").
- Hay además dos imágenes viejas `pedidos-saas-8a-*-app` de 966 MB cada una (no se tocaron).
- Docker Engine 29.10.1 (Linux, Docker Desktop), Docker Compose v5.8.1.
- Extensiones PHP en `app`/`queue`: `intl`, `pdo_pgsql`, `zip`. **No aparecen `redis` ni `pcntl`.**
  OPcache: no verificado (el filtro usado no lo detecta por su nombre `Zend OPcache`).
- `storage/` y `bootstrap/cache/` pertenecen a `root:root` dentro del contenedor.
- `GET /up` → 200 y `GET /api/estado` → 200 (Laravel trae ya el endpoint de salud `/up`).
- Desde Windows: el puerto 5433 (PostgreSQL) **está abierto**; el 6379 está cerrado porque no hay Redis.

### 1.3 Archivos Docker presentes

- `docker/app/Dockerfile`: una sola etapa, `php:8.4-cli` + `git`, `unzip`, composer; **no copia el código**
  (depende del bind mount), no tiene `USER` y expone 8000.
- `dockerfile` (raíz, en minúsculas): multietapa (node → php-cli) que copia `src/` y ejecuta
  `composer install --no-dev`, pero **Compose no lo usa** y hace `COPY docker/start.sh`, que no
  existe (el archivo real está en `docker/app/start.sh`), así que su build fallaría (no verificado con un build).
- `docker/app/start.sh`: cachea configuración, migra y ejecuta `php artisan serve`; ningún servicio lo usa.
- `.dockerignore`: excluye `.git`, `.env` (solo el de la raíz), `src/vendor`, `src/node_modules` y `src/storage/logs/*`.

### 1.4 Secretos y Git (revisado en modo lectura)

- `src/.env` existe localmente, lo ignora `src/.gitignore:3` y **nunca fue versionado** en ninguna rama
  (`git log --all` sin resultados para `*.env`, `*.key`, `*.pem` ni `auth.json`).
- No hay `APP_KEY` (`base64:...`) ni `JWT_SECRET` con valor en el historial (15 commits, todas las ramas).
- **Sí están versionados**, en el archivo actual y en el historial: el valor de `POSTGRES_PASSWORD` en
  `docker-compose.yml` y el de `DB_PASSWORD` en `src/.env.example` (es la misma contraseña local de desarrollo).
- En `README.md` y `RestaurantDemoSeeder` aparecen usuarios demo con una contraseña trivial (son datos de prueba).

### 1.5 Datos de la aplicación relevantes para el despliegue

- Salud: `health: '/up'` en `bootstrap/app.php` y además `GET /api/estado`.
- Colas: los jobs `GenerateOrderReceipt` (`$tries=3`, `$timeout=60`, backoff 10/20/40 s) y `SendOrderNotification`.
- **Comprobantes:** se guardan como **HTML** en `storage/app/private/receipts/{tenant}/{order}.html`
  (disco `local`); no hay librería PDF en `composer.lock` (así lo dice también `requerimientos.md`: "sin PDF").
  Los escribe el **worker** y los lee la **API**, así que ambos tienen que compartir `storage/`.
- Imágenes de productos: disco `public` (`storage/app/public`), servidas vía el symlink `public/storage`.
  Las imágenes demo vienen en `public/images/restaurants` (dentro del código).
- Sesiones del panel: `SESSION_DRIVER=database`. La lista negra de JWT usa la caché de Laravel.
- Seeder demo: usa `updateOrCreate`, pero **reconstruye el pedido demo y restablece datos** en cada
  ejecución; no conviene correrlo en cada arranque.

---

## 2. Tabla de hallazgos

Riesgo: **Alto** = expone datos o rompe el despliegue; **Medio** = mala práctica con impacto real;
**Bajo** = higiene o mantenibilidad.

| # | Hallazgo | Archivo | Riesgo | Fase que lo corrige |
|---|---|---|---|---|
| H1 | La contraseña de PostgreSQL está escrita literalmente en el compose y queda en el historial | `docker-compose.yml` | Alto | 1 |
| H2 | `.env.example` trae una contraseña real de desarrollo (igual a la del compose) en vez de un marcador | `src/.env.example` | Medio | 1 |
| H3 | `.dockerignore` excluye `.env` solo en la raíz; un `COPY src/ ./` (como el del `dockerfile` raíz) metería **`src/.env` con `APP_KEY`/`JWT_SECRET` dentro de la imagen** | `.dockerignore`, `dockerfile` | Alto | 2 |
| H4 | `.dockerignore` no excluye `src/storage/app/*`, `src/public/build`, `src/public/storage`, `tests/`, `.phpunit.result.cache` ni `bootstrap/cache/*.php` | `.dockerignore` | Medio | 2 |
| H5 | PostgreSQL publicado en `0.0.0.0:5433`: accesible desde la red local (comprobado abierto desde el host) | `docker-compose.yml` | Alto | 3 |
| H6 | Vite publicado en `0.0.0.0:5173`; es solo de desarrollo y no debe existir en el perfil endurecido | `docker-compose.yml` | Medio | 1 / 3 |
| H7 | API y worker corren como `root` (uid=0 verificado); `storage/` y `bootstrap/cache/` son de root | `docker/app/Dockerfile` | Alto | 2 |
| H8 | La imagen es de una sola etapa, Debian `php:8.4-cli`, con `git`, `unzip` y composer en runtime: **966 MB** | `docker/app/Dockerfile` | Medio | 2 |
| H9 | La imagen no contiene el código: depende del bind mount `./src`; sin él no arranca (no es portable ni inmutable) | `docker/app/Dockerfile`, `docker-compose.yml` | Alto | 1 / 2 |
| H10 | Se sirve con `php artisan serve` (servidor de desarrollo, un solo proceso) | `docker-compose.yml`, `docker/app/start.sh` | Medio | 2 |
| H11 | Falta la extensión `redis` (y `REDIS_CLIENT=phpredis` en `.env.example`) | `docker/app/Dockerfile` | Medio | 2 |
| H12 | Falta `pcntl`: `queue:work` no puede aplicar `$timeout=60` ni detenerse ordenadamente con SIGTERM | `docker/app/Dockerfile` | Medio | 2 / 4 |
| H13 | `dockerfile` en la raíz está huérfano, duplica el Dockerfile y referencia `docker/start.sh`, que no existe; en Windows `dockerfile`/`Dockerfile` solo se distinguen por mayúsculas | `dockerfile` | Bajo | 2 |
| H14 | `start.sh` no lo usa nadie; si lo usaran API y worker, ambos migrarían al mismo tiempo (condición de carrera) | `docker/app/start.sh` | Bajo | 2 / 4 |
| H15 | No hay Redis: colas y caché en PostgreSQL (más carga sobre la BD; el enunciado pide Redis) | `docker-compose.yml`, `src/.env.example` | Medio | 1 |
| H16 | No hay red propia ni separación interna/externa (la BD comparte red con todo) | `docker-compose.yml` | Medio | 1 / 3 |
| H17 | No hay `restart:` en ningún servicio. Además, `queue:work --max-time=3600` **termina el worker a la hora** (código 0) y como no hay `restart` nadie lo vuelve a levantar | `docker-compose.yml` | Alto | 4 |
| H18 | Solo `db` tiene healthcheck; `app` y `queue` no, aunque `/up` existe | `docker-compose.yml` | Medio | 4 |
| H19 | No hay proceso scheduler: `idempotency:prune` y `queue:prune-failed` nunca se ejecutan solos | `docker-compose.yml`, `routes/console.php` | Medio | 1 / 4 |
| H20 | `storage/` (comprobantes, imágenes subidas, logs) depende del bind mount; sin volumen nombrado, en el perfil endurecido se perdería al recrear el contenedor | `docker-compose.yml` | Alto | 1 |
| H21 | Puesta en marcha manual (composer install, `key:generate`, `jwt:secret`, migrate, seed): no cumple "copiar .env y `docker compose up -d --build`" | `README.md` | Alto | 1 / 2 / 5 |
| H22 | `.env.example` usa `APP_ENV=local` y `LOG_LEVEL=debug`; logs a archivo (`single`) en vez de `stderr` (no salen en `docker compose logs`) | `src/.env.example`, `config/logging.php` | Bajo | 1 / 2 |
| H23 | Se usa el nombre heredado `docker-compose.yml`, sin `name:` ni `env_file`; el compose de desarrollo y el endurecido están mezclados | `docker-compose.yml` | Bajo | 1 |
| H24 | Usuarios demo con contraseña trivial documentados en el README; aceptable en demo, pero el seed debe ser opcional y explícito | `README.md`, `RestaurantDemoSeeder.php` | Bajo | 1 / 5 |
| H25 | El enunciado habla de "recibos PDF", pero la aplicación genera comprobantes HTML imprimibles | `app/Jobs/GenerateOrderReceipt.php` | Bajo (discrepancia documental) | Decisión (ver 4.5) |

Sin hallazgo: `APP_DEBUG=false` en el ejemplo; `.env` nunca versionado; `.gitignore` raíz con
`.env.*` y `!.env.example`; healthcheck `pg_isready` ya presente; `throttle` en login y rutas públicas.

---

## 3. Propuesta de arquitectura final

### 3.1 Diagrama (perfil endurecido: `compose.yaml`)

```
                Host Windows (Docker Desktop)
                         │
                  127.0.0.1:8080  (único puerto publicado; configurable con APP_PORT)
                         │
 ┌───────────────────────┼─────────────────────────────────────────────────┐
 │ red "frontend" (bridge)│                                                 │
 │              ┌────────▼─────────┐                                        │
 │              │ api              │  FrankenPHP (o Nginx+FPM), usuario     │
 │              │ :8080 (interno)  │  no root, healthcheck GET /up          │
 │              └────────┬─────────┘                                        │
 └───────────────────────┼─────────────────────────────────────────────────┘
                         │
 ┌───────────────────────┼─────────────────────────────────────────────────┐
 │ red "backend" (bridge, internal: true → sin salida a Internet)          │
 │                       │                                                  │
 │   ┌──────────┐   ┌────┴─────┐   ┌───────────┐   ┌──────────────┐         │
 │   │ worker   │   │ api      │   │ scheduler*│   │              │         │
 │   │queue:work│   │          │   │schedule:  │   │              │         │
 │   └──┬───┬───┘   └──┬───┬───┘   │work       │   │              │         │
 │      │   │          │   │       └──┬───┬────┘   │              │         │
 │      │   └──────────┼───┼──────────┼───┼──────► │ redis :6379  │ expose  │
 │      │              │   └──────────┼───┼──────► │ (AOF, pass)  │ solo    │
 │      └──────────────┼──────────────┼───┘        └──────┬───────┘         │
 │                     ▼              ▼                   │                 │
 │              ┌──────────────────────────┐              │                 │
 │              │ db  postgres:16 :5432    │ expose solo  │                 │
 │              └────────────┬─────────────┘              │                 │
 └───────────────────────────┼────────────────────────────┼─────────────────┘
                             │                            │
 Volúmenes nombrados:   postgres_data               redis_data
                        app_storage  → /var/www/html/storage (api + worker + scheduler)
                        app_keys     → APP_KEY / JWT_SECRET generados en el primer arranque (ver 4.2)

 * scheduler: opcional según la decisión 4.6 (usa la misma imagen que api y worker).
```

Notas:
- La `api` está en las dos redes; `worker`, `scheduler`, `db` y `redis` solo en `backend`.
  Con `internal: true`, ni la BD ni Redis tienen salida a Internet ni puertos en el host.
- El worker envía correos con `MAIL_MAILER=log`, así que no necesita salida a Internet.
  Si en el futuro hubiera SMTP real, el worker tendría que estar también en `frontend`.
- Publicar en `127.0.0.1` evita exponer la API a la red local; para la prueba en otra máquina
  se puede cambiar a `0.0.0.0` con una variable.

### 3.2 Perfil de desarrollo (`compose.dev.yaml`, se combina con el base)

`docker compose -f compose.yaml -f compose.dev.yaml up` añade: bind mount `./src`, el servicio `vite`
(5173) y, opcionalmente, PostgreSQL en `127.0.0.1:5433` para usar un cliente gráfico.
El perfil endurecido nunca monta código.

### 3.3 Estructura de archivos propuesta

```
pedidos-saas/
├── compose.yaml                 # perfil endurecido (sin bind mounts, sin vite, solo la API publicada)
├── compose.dev.yaml             # override de desarrollo (bind ./src, vite, puertos locales)
├── .env.example                 # variables de Compose sin secretos reales (POSTGRES_*, REDIS_PASSWORD, APP_PORT)
├── .dockerignore                # ampliado (src/.env, storage, build, tests, node_modules, .git)
├── docker/
│   ├── php/
│   │   ├── Dockerfile           # multietapa: composer → assets(node) → runtime alpine non-root
│   │   ├── php.ini              # producción: opcache, expose_php=Off, límites
│   │   └── entrypoint.sh        # genera claves si faltan, espera BD, migra (solo api), seed opcional
│   └── frankenphp/
│       └── Caddyfile            # (o docker/nginx/default.conf si se elige Nginx+FPM)
├── scripts/
│   ├── verificar-puertos.ps1    # prueba desde Windows que 5432/6379 están cerrados
│   └── smoke-test.ps1           # login JWT → POST /api/pedidos → PUT /api/pedidos/{id}/estado
├── docs/informe/                # 01-diagnostico.md, 02-fase1.md, … y evidencias/
└── src/                         # Laravel (src/.env.example alineado con Redis)
```

Se retiran (en su fase, con tu aprobación): `docker-compose.yml`, `dockerfile` (raíz),
`docker/app/Dockerfile` y `docker/app/start.sh`.

Sobre los `.env`: hoy Laravel lee `src/.env`. Propuesta: un único `.env` en la raíz (copiado de
`.env.example`) que Compose carga con `env_file:` en api, worker y scheduler, y del que también
toma `POSTGRES_*` para `db` y `REDIS_PASSWORD` para `redis`. Dentro de la imagen no hay `.env`
(Laravel funciona solo con variables de entorno). En desarrollo se puede seguir usando `src/.env`.

---

## 4. Decisiones técnicas

### 4.1 Servidor web

| Opción | Ventajas | Desventajas |
|---|---|---|
| **A. FrankenPHP (Caddy + PHP en un binario), imagen Alpine, modo clásico** | Un solo contenedor = 1 servicio "API" (cuadra con los 4 servicios pedidos); fácil de correr sin root en el puerto 8080; misma imagen para worker y scheduler; config mínima (Caddyfile) | Tecnología menos conocida en clase; `install-php-extensions` para `pdo_pgsql`, `redis`, `pcntl`, `intl`, `zip`; tamaño final no verificado |
| B. PHP-FPM Alpine + Nginx sin privilegios (`nginxinc/nginx-unprivileged`) en contenedores separados | Estándar de la industria, muy documentado; cada proceso en su contenedor | 5 servicios en vez de 4; Nginx necesita los archivos de `public/` (copiarlos en su imagen o compartir un volumen); dos configuraciones |
| C. Nginx + PHP-FPM en un contenedor con supervisord | Un solo contenedor | Dos procesos en un contenedor y supervisord sin root: más complejo y peor práctica |

**Recomendación: A (FrankenPHP en modo clásico, sin Octane/worker mode).** El modo worker
mantiene la aplicación en memoria entre peticiones, y `TenantContext` u otro estado
estático podría filtrarse entre tenants; el modo clásico evita ese riesgo. Si el docente
exige PHP-FPM explícitamente, B es la alternativa.

### 4.2 Generar APP_KEY y JWT_SECRET en un clon limpio sin secretos en Git

| Opción | Cómo funciona | Evaluación |
|---|---|---|
| **A. Entrypoint + volumen `app_keys`** | Al arrancar, si `APP_KEY`/`JWT_SECRET` vienen vacíos en el entorno y no existen en el volumen, la `api` los genera (`key:generate --show`, `jwt:secret --show`; la opción `--show` de jwt-auth no está verificada) y los guarda en `app_keys` (permisos 600, dueño el usuario de la app). Worker y scheduler montan el volumen en solo lectura y esperan a que la `api` esté healthy | Cumple "copiar .env.example y `up`"; las claves sobreviven a `down`/`up`; nunca tocan Git ni la imagen |
| B. Servicio `init` de una sola ejecución (`service_completed_successfully`) que escribe las claves | Igual que A, pero en un contenedor separado | Más explícito, pero suma un servicio y hace el compose más complejo |
| C. Script `scripts/generar-secretos.ps1` que rellena `.env` antes del `up` | Simple y transparente | Rompe el requisito de la Fase 5 (solo copiar y `up`) y depende de PowerShell |

**Recomendación: A**, permitiendo que si el usuario pone sus propios valores en `.env`, estos
tengan prioridad. Cuidado: `config:cache` escribe la clave en `bootstrap/cache/config.php`
dentro del contenedor; o no se cachea la config, o se cachea en el arranque (no en el build)
y con permisos restringidos.

### 4.3 Uso de Redis

| Opción | Detalle |
|---|---|
| **A. Redis para colas + caché + locks; sesiones siguen en PostgreSQL** | `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis` (BD 0 para colas y BD 1 para caché, como trae `config/database.php`); la lista negra de JWT pasa a Redis |
| B. Solo colas en Redis | Cambio mínimo; la caché sigue en PostgreSQL |
| C. Todo en Redis (también sesiones) | Menos carga en la BD, pero las sesiones del panel dependen de la persistencia de Redis |

**Recomendación: A**, con `requirepass` (variable `REDIS_PASSWORD`), `appendonly yes` (AOF) en
el volumen `redis_data` para que los jobs pendientes sobrevivan a `down`/`up` (lo pide la
Fase 5), y la extensión `phpredis` en la imagen.

### 4.4 Migraciones y datos demo al arrancar

| Opción | Detalle |
|---|---|
| **A. El entrypoint de la `api` ejecuta `migrate --force` (nunca `fresh`); el worker no migra. Seed demo solo si `SEED_DEMO=true` y la tabla `tenants` está vacía** | Automático, idempotente y sin carreras |
| B. Servicio `migrate` de una sola ejecución del que dependen api y worker | Muy limpio, pero suma un servicio |
| C. Manual con `docker compose exec` | Rompe el requisito de la Fase 5 |

**Recomendación: A.** El seeder demo reconstruye el pedido de prueba en cada ejecución, así que
**no** debe correr en cada reinicio: solo en una base vacía.

### 4.5 Persistencia de `storage/` (comprobantes e imágenes)

| Opción | Detalle |
|---|---|
| **A. Un volumen nombrado `app_storage` en `/var/www/html/storage`, compartido por api, worker y scheduler** | El worker escribe el comprobante y la api lo lee; las imágenes subidas persisten. Docker copia el contenido y los permisos de la imagen al volumen la primera vez que lo crea |
| B. Volúmenes separados (`storage/app` persistente y logs efímeros) | Más fino, pero más complejo |
| C. S3/MinIO | Fuera del alcance |

**Recomendación: A**, con logs a `stderr` (`LOG_CHANNEL=stderr`) para verlos con `docker compose logs`.
El symlink `public/storage` se crea en el build. Sobre el "recibo PDF": hoy es HTML imprimible.
Propongo **documentarlo como HTML**; añadir PDF (p. ej. dompdf) sería un cambio funcional ajeno
a esta tarea de endurecimiento. Decisión tuya.

### 4.6 Worker y scheduler

- **Worker:** `php artisan queue:work redis --tries=3 --sleep=3 --max-time=3600`, con
  `restart: unless-stopped` (para que vuelva a levantarse cuando `--max-time` lo cierre a la hora), `pcntl` instalado,
  `stop_grace_period: 90s` (mayor que el `$timeout=60` del job) y `depends_on` de db, redis y api
  con `service_healthy`. Healthcheck: comprobar que el proceso `queue:work` vive (por ejemplo
  `pgrep -f queue:work`) o usar un `php artisan` liviano que verifique la conexión a Redis.
- **Scheduler**, opciones:
  - **A. Un 5.º servicio `scheduler`** con la misma imagen y `php artisan schedule:work` (no root, sin cron).
  - B. Dentro del worker, con dos procesos en un contenedor (antipatrón: si uno muere, Docker no se entera).
  - C. No automatizarlo y documentar la ejecución manual (deja H19 sin corregir).

  **Recomendación: A.** El enunciado lista 4 servicios; el scheduler no añade una imagen nueva y
  se justifica en el informe. Si se exige estrictamente 4, la alternativa honesta es C.

---

## 5. Evidencia "Antes" y "Después" por fase

Guardar capturas o texto en `docs/informe/evidencias/faseN/`. Antes de capturar, revisar que no
aparezcan valores de secretos (usar `docker compose config` con cuidado: **muestra las variables
resueltas**, así que hay que censurarlo).

| Fase | Antes (estado actual) | Después |
|---|---|---|
| 1. Auditoría y compose | Este informe; `docker-compose.yml` con la contraseña literal; `git log --all -- '*.env'` vacío; `docker network ls` (solo `default`) | `compose.yaml` y `compose.dev.yaml`; `docker compose config --services`; `docker network ls` y `docker volume ls` con red y volúmenes propios; `git ls-files` sin `.env`; `.env.example` con marcadores |
| 2. Multi-stage y non-root | `docker images` (966 MB); `whoami` → `root`, `id` → `uid=0` en app y queue; `php -m` sin `redis`/`pcntl` | `docker images` con el tamaño nuevo y el % de reducción; `docker compose exec api whoami` / `id` y lo mismo en el worker (uid ≠ 0); `ls -ld storage bootstrap/cache`; `docker history` de la imagen; `php -m` con `redis` y `pcntl` |
| 3. Cerrar puertos | `docker ps` con `0.0.0.0:5433->5432` y `0.0.0.0:5173`; `Test-NetConnection localhost -Port 5433` → `True` | `docker ps` mostrando solo el puerto de la API; `Test-NetConnection` a 5432, 5433 y 6379 → `False`; la API sí responde; desde dentro (`docker compose exec api`) la BD y Redis sí son accesibles |
| 4. Healthchecks y resiliencia | `docker ps` (solo `db` healthy; sin restart); `docker inspect` con `RestartPolicy` vacío | `docker compose ps` con todo `(healthy)`; `docker inspect --format '{{.State.Health.Status}}'`; prueba: `docker compose stop redis` o `docker kill` al worker → recuperación (logs y `docker compose ps` antes/durante/después); orden de arranque en `docker compose up` |
| 5. Validación en máquina ajena | Pasos manuales del README (composer install, key:generate, jwt:secret, migrate, seed) | Video o capturas en otra PC: `git clone` → `copy .env.example .env` → `docker compose up -d --build`; login JWT; `POST /api/pedidos`; `PUT /api/pedidos/{id}/estado`; jobs en Redis (`redis-cli -a ... LLEN queues:default` o `KEYS`, con la contraseña censurada); el comprobante generado; `docker compose down` + `up -d` → los datos y el pedido siguen ahí |

---

## 6. Riesgos y posibles problemas con Windows y Docker Desktop

1. **Fines de línea CRLF:** un `entrypoint.sh` guardado con CRLF falla con
   `/bin/sh^M: not found`. Mitigación: `.gitattributes` con `*.sh text eol=lf` y `sed -i 's/\r$//'`
   en el Dockerfile como respaldo.
2. **Mayúsculas en nombres de archivo:** NTFS no distingue `dockerfile` de `Dockerfile`, pero Linux y Git sí.
   Hay que borrar el `dockerfile` de la raíz para evitar confusiones (H13).
3. **Bind mounts lentos y permisos:** montar `C:\...\src` en WSL2 es lento y los archivos aparecen como root o 777.
   En el perfil de desarrollo, el usuario no root puede tener problemas para escribir en `storage/`.
   Mitigación: el perfil endurecido no monta código; en desarrollo se puede seguir con root o ajustar el UID.
4. **Puertos ocupados o reservados:** Hyper-V/WSL reserva rangos (`netsh interface ipv4 show excludedportrange protocol=tcp`).
   Hay otros proyectos (`campuslab`, `eventos`) con PostgreSQL; si alguno publica puertos al mismo tiempo, choca.
   Hacer el puerto de la API configurable (`APP_PORT`).
5. **Nombres de proyecto y volúmenes:** al pasar de `docker-compose.yml` a `compose.yaml` en la misma carpeta, el nombre
   de proyecto sigue siendo `pedidos-saas` y **se reutilizaría `pedidos-saas_postgres_data`** (tu base de desarrollo).
   Recomendación: dar al perfil endurecido un nombre propio (`name: pedidos-saas-prod` o volúmenes distintos)
   para no tocar la base de desarrollo. A decidir en la Fase 1.
6. **Contenedores huérfanos:** si se cambian nombres de servicio (`app`→`api`, `queue`→`worker`), Compose avisará
   de huérfanos. **No usar** `--remove-orphans` ni `down -v` sin tu aprobación.
7. **Recursos de WSL2:** la imagen `campuslab-apk:local` ocupa 15,2 GB y hay imágenes viejas de 966 MB.
   El build multietapa necesita espacio; con poco disco el build falla. No se borra nada sin tu permiso.
8. **`localhost` vs `127.0.0.1`:** en Windows, `localhost` puede resolver a IPv6 (`::1`); `Test-NetConnection` y `curl`
   pueden dar resultados distintos. Probar ambos en la Fase 3.
9. **`curl` en PowerShell 5.1** es un alias de `Invoke-WebRequest`; usar `curl.exe` o `Invoke-RestMethod`.
10. **Volúmenes nombrados y permisos:** si un volumen se creó antes con archivos de root (p. ej. con la imagen vieja),
    el usuario no root no podrá escribir. Por eso conviene usar volúmenes nuevos en el perfil endurecido.
11. **Máquina ajena (Fase 5):** puede tener otra arquitectura (Apple Silicon/ARM64). Las imágenes base elegidas deben
    ser multiarquitectura (FrankenPHP, postgres y redis oficiales lo son; no verificado para la variante exacta).
12. **Proxy o antivirus corporativo** pueden bloquear la descarga de imágenes o de paquetes de Composer durante el build.

---

## Próximo paso

Esperar tu aprobación (y tus decisiones sobre 4.1 a 4.6 y el punto 5 de la sección 6) antes de empezar la Fase 1.
