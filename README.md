# Pedidos SaaS

Backend API-first multitenant para pedidos en línea de restaurantes: Laravel 13, PHP 8.4,
PostgreSQL 16, Redis 7.4, JWT y un panel Blade/Alpine/Tailwind. Se despliega con Docker
Compose en un perfil **endurecido** (sin root, sin código montado, solo la API publicada).

El proceso de endurecimiento, con evidencias "Antes" y "Después", está en
[docs/informe/](docs/informe/) (`01-diagnostico.md` a `06-cierre.md`).

## Inicio rápido (perfil endurecido)

Requisitos (no hace falta PHP, Composer ni Node en el equipo):

| Requisito | Versión | Justificación |
|---|---|---|
| Docker Engine (o Docker Desktop, que lo incluye) | **Mínimo 25.0** | Los healthchecks usan `start_interval`, y la documentación oficial de Docker dice de esa opción: *"This option requires Docker Engine version 25.0 or later."* ([referencia del Dockerfile, HEALTHCHECK](https://docs.docker.com/reference/dockerfile/#healthcheck)) |
| Docker Compose (plugin `docker compose`, no el antiguo `docker-compose`) | **Recomendado:** una versión reciente | La documentación oficial no fija una versión mínima para lo que usa este proyecto (`start_interval`, `depends_on` con `service_healthy`, y `!reset`/`!override` en el perfil de desarrollo). Probado con Compose 5.8.1 y Engine 29.10.1 |
| Conexión a Internet y espacio en disco (orientativo: unos 3 GB) | — | La imagen final ocupa 477 MB, pero el build usa además imágenes intermedias (Node, Composer), PostgreSQL y Redis. El primer `up --build` descarga las imágenes base y dependencias (Composer y npm) y compila la imagen: tarda varios minutos. Los siguientes arranques son de segundos |

Para ver tus versiones: `docker version --format '{{.Server.Version}}'` y `docker compose version`.
En Linux, si `docker` responde *permission denied*, usa `sudo` o añade tu usuario al grupo
`docker`.

Windows (PowerShell):

```powershell
git clone https://github.com/2005amytomala-sil/pedidos-saas.git pedidos-saas
cd pedidos-saas
Copy-Item .env.example .env
notepad .env                      # cambia POSTGRES_PASSWORD y REDIS_PASSWORD (sin el carácter $)
docker compose up -d --build
docker compose ps                 # espera a ver los 5 servicios (healthy)
```

Linux y macOS (bash/zsh):

```sh
git clone https://github.com/2005amytomala-sil/pedidos-saas.git pedidos-saas
cd pedidos-saas
cp .env.example .env
nano .env                         # (o tu editor) cambia POSTGRES_PASSWORD y REDIS_PASSWORD (sin el carácter $)
docker compose up -d --build
docker compose ps                 # espera a ver los 5 servicios (healthy)
```

La API queda en **http://127.0.0.1:8080** (solo en este equipo; el puerto se cambia con
`APP_PORT` en `.env`). Comprobación rápida:

```powershell
# Windows PowerShell
curl.exe -s -o NUL -w "%{http_code}`n" http://127.0.0.1:8080/up      # 200
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\smoke-test.ps1
```

```sh
# Linux y macOS
curl -s -o /dev/null -w "%{http_code}\n" http://127.0.0.1:8080/up      # 200
```

`scripts/smoke-test.ps1` también debería funcionar en Linux y macOS con PowerShell 7
(`pwsh -File scripts/smoke-test.ps1`), pero **no se ha probado** ahí. Sin PowerShell, usa el
flujo con `curl` de la sección siguiente.

### Flujo de extremo a extremo con `curl` (sin PowerShell)

Hace lo mismo que la prueba de humo: login JWT, `POST /api/pedidos` y
`PUT /api/pedidos/{id}/estado`. Solo necesita `curl` y `sed` (vienen con Linux, macOS y Git
Bash). Crea un pedido de prueba en la base. Requiere los datos demo (`SEED_DEMO=true`, el valor
de `.env.example`). **No probado en Linux ni macOS.**

```sh
BASE=http://127.0.0.1:8080

# 1. Login: guarda el token en una variable sin mostrarlo.
#    sed extrae el valor de "access_token" de la respuesta JSON.
TOKEN=$(curl -s -X POST "$BASE/api/auth/login" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"email":"admin@la-perla.test","password":"password"}' \
  | sed -n 's/.*"access_token":"\([^"]*\)".*/\1/p')
echo "token: ${#TOKEN} caracteres"          # debe ser mayor que 0

# 2. Primer producto del restaurante (id del primer elemento de "data")
PRODUCTO=$(curl -s "$BASE/api/products" -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  | sed -n 's/^{"data":\[{"id":\([0-9]*\).*/\1/p')
echo "producto: $PRODUCTO"

# 3. POST /api/pedidos (esperado: HTTP 201 y "status":"recibido")
PEDIDO=$(curl -s -X POST "$BASE/api/pedidos" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d "{\"customer_name\":\"Prueba curl\",\"customer_phone\":\"0990000000\",\"payment_method\":\"efectivo\",\"items\":[{\"product_id\":$PRODUCTO,\"quantity\":1}]}" \
  | sed -n 's/^{"data":{"id":\([0-9]*\).*/\1/p')
echo "pedido: $PEDIDO"

# 4. PUT /api/pedidos/{id}/estado (esperado: HTTP 200 y "status":"confirmado")
curl -s -w '\nHTTP %{http_code}\n' -X PUT "$BASE/api/pedidos/$PEDIDO/estado" \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"estado":"confirmado"}' | grep -o '"status":"[a-z_]*"\|HTTP [0-9]*'

unset TOKEN
```

Si tienes [`jq`](https://jqlang.org/), puedes extraer los valores de forma más robusta:
`| jq -r .access_token`, `| jq -r '.data[0].id'` y `| jq -r .data.id` en lugar de cada `sed`.
Si `PRODUCTO` sale vacío o el pedido responde 409, ese producto no tiene stock: elige otro
id de `GET /api/products`. Probado en Windows con Git Bash; no probado en Linux ni macOS.

En el primer arranque, sin pasos manuales, la api:

1. genera `APP_KEY` y `JWT_SECRET` si vienen vacíos en `.env` y los guarda en el volumen
   `app_keys` (si les pones un valor en `.env`, se respeta);
2. espera a PostgreSQL y a Redis;
3. ejecuta `php artisan migrate --force` (nunca `migrate:fresh`);
4. carga los datos demo **solo si** `SEED_DEMO=true` y la base está vacía;
5. arranca FrankenPHP en el puerto 8080 como usuario `appuser` (uid 1000).

Worker y scheduler esperan a que la api esté `healthy` (claves y migraciones listas).

> **Producción:** pon `SEED_DEMO=false` en `.env`. Los usuarios demo tienen una contraseña
> trivial.

## Arquitectura

```
           Host
             │
     127.0.0.1:${APP_PORT:-8080}        ← único puerto publicado
             │
 ┌───────────┼─────────── red frontend (bridge) ───────────────┐
 │     ┌─────▼─────┐                                            │
 │     │   api     │ FrankenPHP (modo clásico) :8080            │
 │     └─────┬─────┘                                            │
 └───────────┼────────────────────────────────────────────────┘
 ┌───────────┼──────── red backend (internal: true, sin Internet) ─┐
 │ ┌────────┐│┌───────────┐                                        │
 │ │ worker │││ scheduler │   queue:work redis / schedule:work     │
 │ └───┬────┘│└─────┬─────┘                                        │
 │     ▼     ▼      ▼                                              │
 │ ┌──────────────┐  ┌──────────────┐                              │
 │ │ db :5432     │  │ redis :6379  │   sin puertos en el host     │
 │ │ postgres:16  │  │ AOF + clave  │                              │
 │ └──────────────┘  └──────────────┘                              │
 └─────────────────────────────────────────────────────────────────┘
```

| Servicio | Imagen | Redes | Puerto en el host | Volúmenes | Healthcheck |
|---|---|---|---|---|---|
| `api` | `docker/php/Dockerfile` (etapa `runtime`) | frontend, backend | `127.0.0.1:${APP_PORT:-8080}` | `app_storage`, `app_keys` | `GET /up` |
| `worker` | la misma imagen | backend | ninguno | `app_storage`, `app_keys` (solo lectura) | proceso `queue:work` |
| `scheduler` | la misma imagen | backend | ninguno | `app_storage`, `app_keys` (solo lectura) | proceso `schedule:work` |
| `db` | `postgres:16-alpine` | backend | ninguno | `postgres_data` | `pg_isready` |
| `redis` | `redis:7.4-alpine` | backend | ninguno | `redis_data` | `PING` autenticado |

- **Imagen** multietapa (Composer → assets con Node → runtime Alpine): 477 MB (antes 966 MB),
  sin Composer, git ni Node; usuario `appuser`. Una sola imagen para api, worker y scheduler.
- **Contenedores de la app**: `read_only`, `cap_drop: [ALL]`, `no-new-privileges` y `tmpfs`
  para lo temporal. PostgreSQL y Redis corren con sus usuarios (`postgres`, `redis`), no root.
- **Reinicio**: `restart: unless-stopped` en los 5 servicios; arranque ordenado con
  `depends_on: service_healthy`. El worker se renueva cada hora (`--max-time=3600`) y Docker lo
  vuelve a levantar.
- **Colas y caché** en Redis (con AOF: los jobs pendientes sobreviven a `down`/`up`); las
  sesiones del panel, en PostgreSQL.
- **Comprobantes** de pedido: **HTML imprimible** (no PDF) en
  `storage/app/private/receipts/`; el worker los escribe y la api los lee del volumen
  `app_storage`.
- **Logs** a `stderr`: `docker compose logs -f api worker`.

## Configuración (`.env`)

Un único `.env` en la raíz, copiado de `.env.example` (que no contiene secretos reales).
Compose lo usa para interpolar `compose.yaml` y como `env_file` de api, worker y scheduler.

| Variable | Para qué |
|---|---|
| `POSTGRES_DB`, `POSTGRES_USER`, `POSTGRES_PASSWORD` | Credenciales de la BD (fuente única: `compose.yaml` deriva de ellas `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`) |
| `REDIS_PASSWORD` | Contraseña de Redis (también la usa Laravel) |
| `APP_PORT` | Puerto del host para la API (por defecto 8080, siempre en 127.0.0.1) |
| `APP_KEY`, `JWT_SECRET` | Vacíos: se generan solos y viven en el volumen `app_keys` |
| `SEED_DEMO` | `true` carga los datos demo en una base vacía; **`false` en producción** |

Si falta una credencial obligatoria, Compose se niega a arrancar con un mensaje
("Define POSTGRES_PASSWORD en .env"). `.env` no se versiona ni entra en la imagen.

- **Contraseñas:** usa solo letras, números, `-` y `_`. Evita sobre todo `$` (Compose lo
  interpreta como variable), `#` precedido de espacio (empieza un comentario), espacios y comillas.
- **Si cambias `APP_PORT`** (por ejemplo a 8090 porque el 8080 está ocupado):
  1. pon el mismo puerto en `APP_URL` (`http://localhost:8090`);
  2. recrea los servicios con `docker compose up -d`;
  3. pasa el puerto a las comprobaciones: `scripts\smoke-test.ps1 -BaseUrl http://127.0.0.1:8090`,
     `scripts\verificar-puertos.ps1 -ApiPort 8090` y `BASE=http://127.0.0.1:8090` en el flujo con
     `curl`.
- Puertos opcionales del perfil de desarrollo (`DEV_APP_PORT`, `VITE_PORT`, `DEV_DB_PORT`): vienen
  comentados en `.env.example` con sus valores por defecto.

## Perfiles

| Archivos | Proyecto Compose | Para qué |
|---|---|---|
| `compose.yaml` | `pedidos-saas-hardened` | Perfil endurecido (entrega, servidor) |
| `compose.yaml` + `compose.dev.yaml` | `pedidos-saas-dev` | Desarrollo: código montado, recarga en caliente, Vite |

Cada perfil tiene sus propios volúmenes (`<proyecto>_postgres_data`, etc.), así que no
comparten datos. `docker compose` sin `-f` usa siempre el perfil endurecido.

### Perfil de desarrollo

```powershell
$dev = @('-f', 'compose.yaml', '-f', 'compose.dev.yaml')
docker compose @dev up -d --build
```

| Qué | Dónde |
|---|---|
| API (código de `./src` montado; los cambios se ven al guardar) | http://127.0.0.1:8081 (`DEV_APP_PORT`) |
| Vite (recarga en caliente del panel) | http://127.0.0.1:5173 (`VITE_PORT`) |
| PostgreSQL para un cliente gráfico | `127.0.0.1:5434` (`DEV_DB_PORT`) |
| Redis | no se publica |

Diferencias con el endurecido: imagen `pedidos-saas-dev/app:local` (etapa `dev`, con Composer y
paquetes de desarrollo), `APP_ENV=local`, `APP_DEBUG=true`, sin `read_only`/`cap_drop` y con
`user: "0:0"` (en Windows, Docker Desktop monta `./src` como root y `appuser` no podría escribir).
**Nunca uses `compose.dev.yaml` en un servidor.** Los dos perfiles pueden estar levantados a la
vez (8080 y 8081).

## Ejecutar comandos `php artisan` dentro de los contenedores

> **Importante: en el perfil de desarrollo, todo comando `php` o `php artisan` que lances con
> `docker compose exec` debe ir precedido de `with-keys`.**
>
> ```powershell
> docker compose @dev exec api with-keys php artisan test
> docker compose @dev exec api with-keys php artisan route:list
> docker compose @dev exec api with-keys php artisan tinker
> ```
>
> **Por qué:** `APP_KEY` y `JWT_SECRET` no están en el entorno del contenedor (en `.env` van
> vacíos). Viven en el volumen `app_keys` (`/var/lib/app-keys`), y el entrypoint solo se los
> pasa al proceso principal (FrankenPHP, `queue:work` o `schedule:work`). Un
> `docker compose exec` arranca un proceso **nuevo** que no los hereda, y en desarrollo no hay
> configuración en caché. Sin las claves, Laravel falla al cifrar o descifrar, y JWT no puede
> firmar tokens. `with-keys` lee las dos claves del volumen, las exporta **sin imprimirlas** y
> ejecuta el comando. No hace falta para `composer` ni para comandos que no arrancan Laravel.

**Perfil endurecido:** ahí `with-keys` **no existe** (solo está en la imagen de desarrollo) y
no hace falta. Con `APP_ENV=production` el entrypoint guarda la configuración en caché al
arrancar, claves incluidas, en `bootstrap/cache` (en RAM, permisos 700), y los comandos la leen
de ahí:

```powershell
docker compose exec api php artisan config:show queue.default
docker compose exec scheduler php artisan schedule:list
docker compose exec api php artisan idempotency:prune
```

No muestres en pantalla ni en capturas `docker compose config` (sin `--quiet`/`--services`),
`docker inspect` completo, el contenido de `/var/lib/app-keys` ni `.env`: contienen secretos.

## Operación habitual

| Acción | Comando (perfil endurecido; en dev añade `@dev`) |
|---|---|
| Ver estado y salud | `docker compose ps` |
| Ver logs | `docker compose logs -f api worker scheduler` |
| Parar sin borrar nada | `docker compose stop` (o `down`, que quita contenedores y conserva los volúmenes) |
| Volver a arrancar | `docker compose up -d` |
| Reconstruir tras cambiar el código (endurecido) | `docker compose up -d --build` |
| Reiniciar el worker tras cambiar un job (dev) | `docker compose @dev restart worker` |

> **Nunca uses `docker compose down -v`** (ni `docker volume rm`/`prune`) si quieres conservar
> datos: `-v` borra la base, Redis, `storage/` y las claves. Con las claves nuevas, los tokens
> JWT y las cookies cifradas anteriores dejan de valer.

Scripts de verificación (Windows PowerShell 5.1, desde la raíz):

| Script | Qué comprueba |
|---|---|
| `scripts\smoke-test.ps1` | `/up`, login JWT, `/me`, `POST /api/pedidos`, `PUT .../estado` y el comprobante. Parámetro `-BaseUrl` (dev: `http://127.0.0.1:8081`) |
| `scripts\verificar-puertos.ps1` | 5432, 5433, 5434 y 6379 cerrados en el host, y la API respondiendo. Con el perfil dev levantado, el 5434 aparecerá abierto: es lo esperado |
| `scripts\probar-resiliencia.ps1` | Reinicio automático de worker y Redis, y recuperación tras `docker kill`/`stop` |

> **Importante: consultas con comillas anidadas dentro de `sh -c '...'`.** Los comandos que
> llevan comillas dobles dentro de `sh -c '...'`, como
> `docker compose exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -t -A -c "select count(*) from orders;"'`,
> se ejecutan en **Git Bash** (o en bash/zsh de Linux y macOS). En **Windows PowerShell 5.1**
> devuelven vacío, porque PowerShell altera las comillas al pasarlas a `docker.exe`. Los
> scripts `.ps1` de arriba no tienen este problema.

## Cómo comprobar el reinicio automático

Los 5 servicios tienen `restart: unless-stopped`. Esto significa: **Docker vuelve a arrancar un
contenedor cuando su proceso principal termina por sí solo** (un fallo, una caída abrupta o la
salida del worker cada hora por `--max-time`), **pero no cuando lo detienes tú.**

| Cómo se detiene | ¿Docker lo reinicia? |
|---|---|
| El proceso termina por sí solo (fallo, `--max-time`, señal desde dentro del contenedor) | **Sí**, en pocos segundos (medido: 1–4 s) |
| El proceso muere de golpe por una causa ajena a Docker (SIGKILL del sistema, como en un OOM) | **Sí** |
| `docker stop`, `docker compose stop` | **No**: es una parada manual |
| `docker kill` | **No**: en Docker 29 también cuenta como parada manual (comprobado) |

Prueba manual (los comandos son iguales en bash/zsh de Linux y macOS, en Git Bash y en
PowerShell; se ejecutan desde la raíz del repositorio con el perfil endurecido en marcha):

1. Opcional, en otra terminal, para ver los eventos en directo (cortar con Ctrl+C):

   ```sh
   docker compose events worker
   ```

2. Anota cuántas veces se ha reiniciado el worker:

   ```sh
   docker inspect -f "{{.RestartCount}}" pedidos-saas-hardened-worker-1
   ```

3. Haz que el proceso principal del worker termine **desde dentro** del contenedor (es lo mismo
   que ocurre cada hora con `--max-time`: el worker sale ordenadamente con código 0):

   ```sh
   docker compose exec worker kill -TERM 1
   ```

4. Espera unos 10 segundos y comprueba:

   ```sh
   docker compose ps worker
   docker inspect -f "{{.RestartCount}}" pedidos-saas-hardened-worker-1
   ```

   Esperado: `Up … seconds (healthy)` y `RestartCount` una unidad mayor. En la terminal de
   eventos se ven `die` y luego `start`, sin que nadie haya ejecutado `docker start`.

Lo mismo con Redis: `docker compose exec redis kill -TERM 1`. Mientras Redis vuelve, las rutas
que usan la caché pueden responder 500 durante unos segundos; después vuelven a 200 solas.

Por qué no sirven `docker stop` ni `docker kill` para esta prueba: las dos órdenes pasan por la
API de Docker, que las registra como parada manual, y `unless-stopped` las respeta. El contenedor se
queda en `Exited` hasta que lo arranques tú:

```sh
docker kill pedidos-saas-hardened-worker-1     # o: docker compose stop worker
docker compose ps worker          # Exited: Docker NO lo reinicia
docker compose start worker       # recuperación manual (o: docker compose up -d)
```

Se usa `kill -TERM` y no `kill -KILL` porque el núcleo no deja que un proceso del propio
contenedor mate con SIGKILL a su PID 1. SIGTERM sí llega, y el worker (con `pcntl`) y Redis lo
atienden.

Con PowerShell (Windows PowerShell 5.1), `scripts\probar-resiliencia.ps1` hace todo esto
automáticamente y muestra una línea de tiempo con hora, estado, salud, `RestartCount` y los
eventos `die`/`start`:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\probar-resiliencia.ps1
.\scripts\probar-resiliencia.ps1 -Pruebas salida-worker,kill-worker    # solo algunas pruebas
```

Además, la prueba opcional `-Pruebas sigkill-host-worker` simula una caída abrupta real
(SIGKILL enviado desde la máquina virtual de Docker, sin `docker kill`). Usa `--pid=host`, por
eso no va en las pruebas por defecto; detalles y riesgos en `docs/informe/05-fase4.md`, 5.3.1.

En el perfil de desarrollo, añade `-f compose.yaml -f compose.dev.yaml` a los comandos
`docker compose` y usa el contenedor `pedidos-saas-dev-worker-1`.

## Autenticación JWT

`JWT_SECRET` se genera en el primer arranque y se guarda en el volumen `app_keys`; no está en
Git ni en `.env`. Se conserva entre `down`/`up`. Para cambiarlo (invalida todos los tokens),
pon un valor propio en `JWT_SECRET` de `.env` y recrea los servicios. Los tokens vencen a los
60 minutos (`JWT_TTL`).

- `POST /api/auth/login`: recibe `email` y `password`; devuelve `access_token`,
  `token_type` y `expires_in`. Se permiten hasta 5 intentos por minuto y por IP.
- `GET /api/auth/me`: requiere `Authorization: Bearer <access_token>`; devuelve
  usuario, rol y restaurante.
- `POST /api/auth/logout`: requiere el mismo encabezado e invalida el token (la lista negra
  vive en la caché de Redis).

Usuarios de demostración (solo con `SEED_DEMO=true`; contraseña `password`):

- `admin@la-perla.test` y `empleado@la-perla.test`
- `admin@don-mario.test` y `empleado@don-mario.test`

Menús públicos de la demo: http://127.0.0.1:8080/la-perla y http://127.0.0.1:8080/don-mario.

## Pruebas (ejecución segura)

Las pruebas usan una base PostgreSQL aislada, `pedidos_saas_test`, y se ejecutan
**solo en el perfil de desarrollo** (la imagen endurecida no trae pruebas ni PHPUnit):

```powershell
$dev = @('-f', 'compose.yaml', '-f', 'compose.dev.yaml')
# Una sola vez: crear la base de pruebas en el db de DESARROLLO
docker compose @dev exec -T db sh -c 'createdb -U $POSTGRES_USER pedidos_saas_test'
# Ejecutar (with-keys carga APP_KEY y JWT_SECRET del volumen sin mostrarlos)
docker compose @dev exec -T api with-keys php artisan test
```

Protección (hallazgo H27, `docs/informe/06-cierre.md`): `phpunit.xml` fuerza con
`<server>` y `<env>` la base `pedidos_saas_test`, la caché `array`, la cola `sync`,
las sesiones `array` y `APP_DEBUG=false`, de modo que las pruebas nunca usan la base,
el Redis ni el worker de desarrollo. Además `tests/TestCase.php` aborta antes de
ejecutar nada si `$_SERVER`, `$_ENV`, `getenv()` o la configuración de Laravel
apuntan a otra base. No pases `-e DB_DATABASE=...` ni edites `phpunit.xml` para
cambiar la base: la guardia lo impedirá a propósito.

## Solución de problemas

| Síntoma | Causa probable |
|---|---|
| `required variable POSTGRES_PASSWORD is missing a value` | Falta `.env` o esa variable |
| La api tarda en quedar `healthy` la primera vez | Migraciones y datos demo; tiene un margen de 120 s |
| `Bind for 127.0.0.1:8080 failed: port is already allocated` | Otro programa usa el puerto: cambia `APP_PORT` en `.env` |
| Error de clave de cifrado (`APP_KEY`) o de JWT en un `exec` del perfil dev | Falta `with-keys` delante de `php artisan` |
| `executable file not found` al usar `with-keys` | Lo usaste en el perfil endurecido: ahí no existe ni hace falta |
| `curl` en Windows PowerShell 5.1 no se comporta como el de Linux | Es un alias de `Invoke-WebRequest`: usa `curl.exe` o `Invoke-RestMethod` |
| Una consulta `psql` dentro de `sh -c '...'` devuelve vacío en Windows PowerShell 5.1 | PowerShell altera las comillas anidadas: ejecútala en Git Bash |

## Aislamiento multitenant

En rutas protegidas, primero se valida el JWT. El middleware compara el
`tenant_id` firmado con el tenant actual del usuario y establece el contexto
solo para esa petición. No se toma el tenant del body ni de la URL. Si el token
ya no corresponde al tenant del usuario en la base, la petición se rechaza.

Los modelos `Product`, `Order` y `OrderItem` aplican un filtro global: sin
contexto tenant no devuelven filas. El middleware tenant se ejecuta antes del
binding de modelos, por eso un producto de otro restaurante responde 404.
Los roles se leen del usuario actual en la base: admin y empleado pueden
consultar productos; solo admin puede crearlos.

- `GET /api/products` y `GET /api/products/{id}`: admin y empleado.
- `POST /api/products`: solo admin. Acepta `name`, `category`, `description`,
  `price` y `available`; `tenant_id` enviado por el cliente se ignora y se
  asigna desde el contexto autenticado.

## Productos y pedidos (paso 6)

### Equivalencia de estados del caso práctico

| Estado genérico | Estado en restaurante | Motivo |
|---|---|---|
| `pendiente` | `recibido` | El pedido llegó y espera que el restaurante lo acepte. |
| `pagado` | `confirmado` (aproximación operativa) | El restaurante aceptó el pedido. El sistema no procesa pagos, así que este estado no demuestra que hubo un cobro. |
| `procesando` | `en_preparacion` | La cocina prepara los productos. |
| `enviado` | `listo` y luego `entregado` | El flujo separa que el pedido esté preparado del momento en que el cliente lo recibe. |
| `cancelado` | `cancelado` | Se conserva la condición terminal; la cancelación depende del rol y del estado actual. |

La adaptación es adecuada para un restaurante sin pago en línea: `confirmado`
significa aceptación operativa, no pago liquidado. `listo` y `entregado`
separan preparación y entrega al cliente.

Solo el admin puede modificar (`PATCH /api/products/{id}`) o eliminar
(`DELETE /api/products/{id}`) productos. En el PATCH se pueden enviar `name`,
`description`, `price` o `available`; un producto usado en un pedido no se
puede eliminar (409). Tanto admin como empleado pueden crear y consultar
pedidos y cambiar su estado.

- `POST /api/orders`: requiere `customer_name`, `customer_phone`, `payment_method`
  (`efectivo` o `transferencia`) e `items`
  (cada línea con `product_id` y `quantity`). El servidor toma el precio vigente
  y calcula el total. Productos ajenos o no disponibles producen 422.
- `GET /api/orders?status=recibido&per_page=15`: lista paginada, filtrable por
  estado.
- `GET /api/orders/{id}`: devuelve el pedido, sus líneas y el historial.
- `POST /api/orders/{id}/payment`: admin o empleado del mismo restaurante registra
  un pago simulado con `{"reference":"TRX-123"}` (la referencia es opcional).
  Repetir la confirmación no cambia el primer registro; un pedido cancelado responde 409.
- `PATCH /api/orders/{id}/status`: recibe `{"status":"confirmado"}`. El camino
  normal es `recibido`, `confirmado`, `en_preparacion`, `listo`, `entregado`.
  Solo admin puede cancelar pedidos recibidos o confirmados. Un salto inválido
  devuelve 409. El historial guarda autor, estados y fecha.

Los pedidos nuevos siempre empiezan con pago `pendiente`; los campos de estado,
fecha, referencia y tenant que el cliente agregue al cuerpo no se toman como fuente
de verdad. Una transferencia debe registrarse pagada antes de `en_preparacion`; un
pago en efectivo debe registrarse antes de `entregado`. Cancelar un pedido pagado
lo marca `reembolsado` y devuelve sus existencias en la misma transacción.

### Probar un pedido desde PowerShell

Con Docker en marcha, inicia sesión como admin y guarda el token:

```powershell
$login = Invoke-RestMethod -Method Post -Uri http://127.0.0.1:8080/api/auth/login `
  -ContentType 'application/json' `
  -Body (@{ email = 'admin@la-perla.test'; password = 'password' } | ConvertTo-Json)
$headers = @{ Authorization = "Bearer $($login.access_token)" }
```

Crea un producto (puedes omitirlo y usar uno de `GET /api/products`):

```powershell
$product = Invoke-RestMethod -Method Post -Uri http://127.0.0.1:8080/api/products `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ name = 'Ceviche demo'; description = 'Ceviche fresco'; price = 8.50; available = $true; stock = 10 } | ConvertTo-Json)
```

Crea el pedido, lista pedidos, revisa el detalle y avanza por los estados:

```powershell
$order = Invoke-RestMethod -Method Post -Uri http://127.0.0.1:8080/api/orders `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ customer_name = 'Ana'; customer_phone = '0991234567'; payment_method = 'efectivo'; items = @(@{ product_id = $product.data.id; quantity = 2 }) } | ConvertTo-Json -Depth 5)
$orderId = $order.data.id
Invoke-RestMethod -Uri 'http://127.0.0.1:8080/api/orders?status=recibido' -Headers $headers
Invoke-RestMethod -Uri "http://127.0.0.1:8080/api/orders/$orderId" -Headers $headers
foreach ($status in @('confirmado', 'en_preparacion', 'listo')) {
  Invoke-RestMethod -Method Patch -Uri "http://127.0.0.1:8080/api/orders/$orderId/status" `
  -Headers $headers -ContentType 'application/json' -Body (@{ status = $status } | ConvertTo-Json)
}
Invoke-RestMethod -Method Post -Uri "http://127.0.0.1:8080/api/orders/$orderId/payment" `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ reference = 'EF-123' } | ConvertTo-Json)
Invoke-RestMethod -Method Patch -Uri "http://127.0.0.1:8080/api/orders/$orderId/status" `
  -Headers $headers -ContentType 'application/json' -Body (@{ status = 'entregado' } | ConvertTo-Json)
```

La prueba automatizada usa solo `pedidos_saas_test`, protegida por la
configuración de PHPUnit y el caso base de pruebas.

## Menú público (paso 7A)

Cada restaurante tiene colores almacenados en `tenants`; el seeder asigna azul
marino y fondo claro a La Perla, y naranja y fondo cálido a Don Mario. La vista
Blade compartida usa esos valores como variables CSS. El texto oscuro conserva
contraste sobre los fondos, y los botones blancos sobre ambos colores principales.

- `GET /api/public/restaurants/{slug}/menu`: devuelve nombre, colores, categorías
  y productos disponibles. Admite `category`, `search`, `page` y `per_page`.
- `POST /api/public/restaurants/{slug}/orders`: acepta nombre, teléfono e items.
  No requiere cuenta; el slug fija el restaurante. El precio y el total se
  recalculan en el servidor y la respuesta solo incluye un número de pedido
  aleatorio, no el ID interno, el total ni el teléfono. El historial registra
  `changed_by = null` para este pedido de cliente.
- `GET /{slug}`: página del menú y carrito. Un restaurante inexistente devuelve
  404. Los menús tienen límite de 60 solicitudes por minuto y la creación de
  pedidos, 8 por minuto por dirección IP.
- `GET /`: muestra los restaurantes y un enlace al acceso del personal. Cada
  menú también enlaza a esta página y al login.

Ejemplo PowerShell para consultar el menú y enviar un pedido de invitado:

```powershell
$slug = 'la-perla'
$menu = Invoke-RestMethod -Uri "http://127.0.0.1:8080/api/public/restaurants/$slug/menu"
$product = $menu.products[0]
$body = @{
  customer_name = 'Ana'
  customer_phone = '0991234567'
  payment_method = 'efectivo'
  items = @(@{ product_id = $product.id; quantity = 2 })
} | ConvertTo-Json -Depth 5
$receipt = Invoke-RestMethod -Method Post `
  -Uri "http://127.0.0.1:8080/api/public/restaurants/$slug/orders" `
  -ContentType 'application/json' -Body $body
$receipt.order_number
$track = Invoke-RestMethod -Uri "http://127.0.0.1:8080/api/public/restaurants/$slug/orders/$($receipt.order_number)"
$track.payment_status
```

Los importes del carrito son estimados para orientar al cliente; el backend
vuelve a consultar los productos del restaurante y determina el total final.

## Panel del personal (paso 7B)

Abre `http://127.0.0.1:8080/panel/login` e inicia sesión con el correo y la
contraseña de demostración documentados arriba. El token JWT y su vencimiento
se guardan en `sessionStorage` de esa pestaña. Al vencer, ser rechazado por la
API o cerrar sesión, el panel regresa al login. No se guarda un tenant en la
URL: el panel obtiene usuario, restaurante, rol y tema desde `GET /api/auth/me`.

- Admin y empleado ven pedidos. La lista permite filtrar por estado, paginar y
  se actualiza cada 15 segundos. El detalle muestra el número aleatorio de
  confirmación del cliente, líneas, total e historial; los pedidos de cliente
  muestran el actor como "Cliente sin cuenta".
- Los botones de estado siguen las transiciones permitidas por la API. Cancelar
  solo aparece para admin y pide confirmación antes de enviar la solicitud.
- Solo admin ve la sección Productos, donde puede listar, crear, editar y
  activar o pausar productos y asignar su categoría. La API conserva las
  respuestas 403 para escrituras no autorizadas.
- El panel toma los colores del restaurante autenticado. Empleado y admin
  comparten la vista; las opciones administrativas se muestran según el rol
  devuelto por la API. Los datos se insertan como texto, no como HTML.

En el perfil endurecido, los recursos del panel vienen ya compilados en la imagen
(`public/build`). En el perfil de desarrollo, el servicio `vite` los sirve con recarga
en caliente en `http://127.0.0.1:5173` y el panel se abre en
`http://127.0.0.1:8081/panel/login`; no hace falta instalar Node en Windows. Las
pruebas del panel se ejecutan con
`docker compose @dev exec -T api with-keys php artisan test` y usan `pedidos_saas_test`.

El login usa un tema gris neutro hasta validar la cuenta. El menú ofrece filtros
por categoría, búsqueda y el botón “Cargar más”; los productos ya agregados
permanecen en el carrito al cambiar filtros. En pantallas grandes el carrito
queda fijo al desplazarse; en celular se abre desde el botón inferior con cantidad
y total estimado.

## Inventario y pago simulado (paso 8B-1)

`products.stock` es un entero nullable: `null` significa sin límite y `0` agotado.
Un stock finito no puede ser negativo. El panel permite fijarlo o ajustarlo como
admin; cada ajuste queda en `stock_movements`. Crear un pedido bloquea sus productos
en orden ascendente de id, agrupa líneas repetidas, valida y descuenta dentro de una
transacción. Si falta inventario, responde 409 con producto, cantidad solicitada y
disponible, y revierte el pedido completo. Cancelar, solo por admin en los estados
iniciales, devuelve las unidades y registra el movimiento dentro de la misma
transacción.

El menú público solo expone `stock_status`: `agotado`, `ultimas_unidades` para un
stock de 1 a 5, o `disponible`; nunca muestra el conteo exacto. Al agregar unidades,
el navegador consulta una respuesta booleana en disponibilidad. El backend vuelve
a validar al confirmar el pedido, porque otra compra podría consumir existencias.

Al pedir se elige efectivo o transferencia. Todo pedido empieza con pago
`pendiente`; `payment_status`, `paid_at`, referencia y tenant enviados por el cliente
no cambian el estado inicial. Admin o empleado del mismo restaurante confirman el
pago mediante `POST /api/orders/{id}/payment` con una referencia opcional. Repetir
la confirmación no altera el primer pago. Transferencia debe estar pagada antes de
`en_preparacion`; efectivo antes de `entregado`. Cancelar un pedido pagado lo marca
`reembolsado` y repone el stock de forma atómica en la misma transacción. La migración
clasifica pedidos anteriores como efectivo y marca pagados los ya entregados.

La respuesta pública de creación incluye solo el número de confirmación, el método
y el estado inicial del pago; no devuelve id interno, nombre, teléfono, total ni
referencia.

El seguimiento público por el número de confirmación usa:

```text
GET /api/public/restaurants/{slug}/orders/{order_number}
```

Devuelve estado del pedido, método y estado del pago y fecha de pago. No devuelve
nombre, teléfono, total ni referencia. El menú consulta este endpoint desde la
confirmación del pedido y permite actualizar el estado manualmente.

Para probar inventario desde PowerShell, crea un producto con stock finito y
consulta su stock en la API autenticada:

```powershell
$product = Invoke-RestMethod -Method Post -Uri http://127.0.0.1:8080/api/products `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ name = 'Pizza con stock'; category = 'Pizzas'; price = 9; stock = 3 } | ConvertTo-Json)

$order = Invoke-RestMethod -Method Post -Uri http://127.0.0.1:8080/api/orders `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ customer_name = 'Ana'; customer_phone = '0991234567'; payment_method = 'transferencia'; items = @(@{ product_id = $product.data.id; quantity = 2 }) } | ConvertTo-Json -Depth 5)
$orderId = $order.data.id

Invoke-RestMethod -Method Patch -Uri "http://127.0.0.1:8080/api/orders/$orderId/status" `
  -Headers $headers -ContentType 'application/json' -Body (@{ status = 'confirmado' } | ConvertTo-Json)
Invoke-RestMethod -Method Post -Uri "http://127.0.0.1:8080/api/orders/$orderId/payment" `
  -Headers $headers -ContentType 'application/json' -Body (@{ reference = 'TRX-2026-001' } | ConvertTo-Json)
Invoke-RestMethod -Method Patch -Uri "http://127.0.0.1:8080/api/orders/$orderId/status" `
  -Headers $headers -ContentType 'application/json' -Body (@{ status = 'en_preparacion' } | ConvertTo-Json)
```

Para comprobar una cancelación pagada y el reembolso automático, crea otro pedido
en estado inicial, registra el pago y cancela como admin:

```powershell
$cancelOrder = Invoke-RestMethod -Method Post -Uri http://127.0.0.1:8080/api/orders `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ customer_name = 'Luis'; customer_phone = '0997654321'; payment_method = 'efectivo'; items = @(@{ product_id = $product.data.id; quantity = 1 }) } | ConvertTo-Json -Depth 5)
$cancelId = $cancelOrder.data.id
Invoke-RestMethod -Method Post -Uri "http://127.0.0.1:8080/api/orders/$cancelId/payment" `
  -Headers $headers -ContentType 'application/json' -Body (@{} | ConvertTo-Json)
Invoke-RestMethod -Method Patch -Uri "http://127.0.0.1:8080/api/orders/$cancelId/status" `
  -Headers $headers -ContentType 'application/json' -Body (@{ status = 'cancelado' } | ConvertTo-Json)
```

## Paso 8B-2: idempotencia y rutas REST en español

Las rutas en español son las principales para integraciones nuevas; las rutas
inglesas se mantienen para no romper el frontend existente. Todas reutilizan el
mismo controlador, Actions, Resources y middleware JWT + tenant. Crear/listar/ver
y actualizar estados permite admin y empleado del restaurante; cancelar requiere
admin. Un pedido ajeno responde 404.

| Operación principal en español | Ruta de compatibilidad en inglés | Uso |
|---|---|---|
| `POST /api/pedidos` | `POST /api/orders` | Crear pedido autenticado |
| `GET /api/pedidos` | `GET /api/orders` | Listar pedidos del tenant |
| `GET /api/pedidos/{pedido}` | `GET /api/orders/{order}` | Ver pedido |
| `PUT /api/pedidos/{pedido}/estado` | `PATCH /api/orders/{order}/status` | Cambiar estado; en español recibe `estado` |
| `POST /api/pedidos/{pedido}/pago` | `POST /api/orders/{order}/payment` | Registrar pago, repetible sin cambiar el primer registro |

Los dos POST aceptan el encabezado opcional `Idempotency-Key`. Con la misma
clave (8–128 caracteres) dentro del mismo tenant y ruta lógica y el mismo payload
normalizado, el servidor devuelve el código y cuerpo guardados, añade
`Idempotent-Replayed: true` y no vuelve a crear el pedido ni a descontar stock.
También se emite `Idempotent-Replay: true` por compatibilidad. La misma clave con
otro contenido responde 422. Errores de validación o de stock no consumen la
clave. El índice único de PostgreSQL es `(tenant_id, route, key)`; la inserción y
la respuesta exitosa se guardan en una transacción. Las claves vencen a las 24
horas. La poda usa Eloquent `Prunable`; el comando manual es:

```powershell
docker compose exec -T api php artisan idempotency:prune                    # perfil endurecido
docker compose @dev exec -T api with-keys php artisan idempotency:prune     # perfil de desarrollo
```

La tarea diaria está registrada en el scheduler de Laravel y la ejecuta el servicio
`scheduler` (`php artisan schedule:work`), sin cron. Para ver las tareas programadas:
`docker compose exec scheduler php artisan schedule:list`. La ejecución real de las
tareas diarias no se ha verificado (ver `docs/informe/05-fase4.md`).

Ejemplo de replay autenticado desde PowerShell (usa un producto existente):

```powershell
$idempotencyKey = [guid]::NewGuid().ToString()
$orderHeaders = $headers.Clone()
$orderHeaders['Idempotency-Key'] = $idempotencyKey
$orderBody = @{
  customer_name = 'Ana'
  customer_phone = '0991234567'
  payment_method = 'efectivo'
  items = @(@{ product_id = 1; quantity = 1 })
} | ConvertTo-Json -Depth 5
$first = Invoke-RestMethod -Method Post -Uri http://127.0.0.1:8080/api/orders `
  -Headers $orderHeaders -ContentType 'application/json' -Body $orderBody
$replay = Invoke-RestMethod -Method Post -Uri http://127.0.0.1:8080/api/orders `
  -Headers $orderHeaders -ContentType 'application/json' -Body $orderBody
```

La segunda llamada devuelve el mismo pedido y no descuenta stock otra vez.

La normalización combina líneas repetidas del mismo producto y las ordena. El
canal público y el autenticado tienen ámbitos separados para evitar que un
replay público reciba una respuesta privada. Los alias español e inglés del
pedido autenticado comparten el mismo ámbito. El menú genera un UUID por intento,
conserva esa clave si falla la red, desactiva el botón mientras envía y la
descarta tras recibir éxito.

`PUT /api/pedidos/{pedido}/estado` recibe `{"estado":"confirmado"}`; el alias
inglés `PATCH /api/orders/{order}/status` recibe `{"status":"confirmado"}`.
Repetir el estado actual devuelve 200 sin añadir historial, restituir stock ni
reembolsar otra vez. La transición bloquea la fila del pedido. Un salto inválido devuelve
409; cancelar sigue siendo exclusivo del admin. Equivalencia del caso: `pendiente`
→ `recibido`, `pagado` → `confirmado` (aceptación operativa, el pago se confirma
aparte), `procesando` → `en_preparacion`, `enviado` → `listo` y después
`entregado`, `cancelado` → `cancelado`. Transferencia requiere pago antes de
preparar; efectivo antes de entregar. Cancelar repone el stock una vez y marca
reembolsado un pago que ya estaba pagado.

Ejemplo PowerShell para enviar el mismo pedido dos veces con la misma clave y
cambiar su estado por el endpoint español:

```powershell
$key = [guid]::NewGuid().ToString()
$headers['Idempotency-Key'] = $key
$body = @{ customer_name = 'Ana'; customer_phone = '0991234567'; payment_method = 'efectivo'; items = @(@{ product_id = 1; quantity = 1 }) } | ConvertTo-Json -Depth 5
$first = Invoke-RestMethod -Method Post -Uri http://127.0.0.1:8080/api/pedidos -Headers $headers -ContentType 'application/json' -Body $body
$replay = Invoke-RestMethod -Method Post -Uri http://127.0.0.1:8080/api/pedidos -Headers $headers -ContentType 'application/json' -Body $body
$id = $first.data.id
Invoke-RestMethod -Method Put -Uri "http://127.0.0.1:8080/api/pedidos/$id/estado" -Headers $headers -ContentType 'application/json' -Body (@{ estado = 'confirmado' } | ConvertTo-Json)
```

## Imágenes, notificaciones y colas (paso 8C)

El panel permite al admin subir o quitar una imagen de cada producto. Se aceptan
JPG, JPEG, PNG y WEBP de hasta 2 MB y dimensiones máximas de 4096 x 4096. Los
archivos reciben un nombre aleatorio y se guardan en
`storage/app/public/products/{tenant_id}/`; `storage:link` se ejecuta durante
el arranque del contenedor. Sin imagen personalizada, el menú busca una imagen
en `public/images/restaurants` normalizando tildes, `ñ`, mayúsculas y espacios.
Los archivos existentes se conservan; no se renombran automáticamente.

Las imágenes subidas y los comprobantes viven en el volumen nombrado `app_storage`
(montado en `/var/www/html/storage`), que comparten api, worker y scheduler: se
conservan al recrear los contenedores (`down`/`up`) y solo se pierden con `down -v`.

La cola usa Redis (`QUEUE_CONNECTION=redis`, fijado en `compose.yaml`). El servicio
`worker` la procesa con `php artisan queue:work redis --tries=3 --sleep=3 --max-time=3600`
y arranca solo con `docker compose up -d`; no hay que iniciarlo a mano. Cada hora
termina por `--max-time` y Docker lo vuelve a levantar (`restart: unless-stopped`).
Tras cambiar el código de un job en el perfil de desarrollo, reinicia el worker con
`docker compose @dev restart worker`.

La aplicación usa `MAIL_MAILER=log`: no envía correo SMTP real. Con
`LOG_CHANNEL=stderr` los mensajes deberían verse en `docker compose logs worker`
(no verificado con un correo real). Configura un mailer real solo cuando quieras
enviar correos a clientes; entonces el worker necesitaría salida a Internet (hoy
solo está en la red interna `backend`).

Los pedidos aceptan `customer_email` opcional. Sin correo se conserva un evento
con estado `omitida`; con correo se registran intentos y resultado en
`order_notifications`. Las tareas se despachan tras confirmar la transacción,
incluidas creación, primer pago, transiciones efectivas y cancelación. El panel
muestra el historial y permite abrir el comprobante. `GET
/api/pedidos/{id}/notificaciones` y `GET /api/pedidos/{id}/comprobante` requieren
JWT y pertenecen al tenant autenticado. El comprobante se genera como HTML
imprimible; no se instaló ni se generó un PDF.

El scheduler registra también la poda diaria de jobs fallidos antiguos
(`queue:prune-failed --hours=168`); la ejecuta el servicio `scheduler`.
