# 03 · Fase 2: imagen multietapa, usuario no root y primer arranque endurecido

Proyecto: **pedidos-saas**. Fecha: 2026-12-21. Rama: `docker/fase-2-multistage-nonroot`.
Base: [01-diagnostico.md](01-diagnostico.md) y [02-fase1.md](02-fase1.md).

Alcance: Dockerfile multietapa, entrypoint, php.ini, Caddyfile, `TODO(F2)` de `compose.yaml`
y ajustes de `compose.dev.yaml` y `.env.example`. Con permiso explícito en cada paso: tres
`docker compose build api`, verificación con contenedores efímeros (`docker run --rm`, sin
red ni volúmenes), primer `up` del perfil endurecido, pruebas funcionales y un
`down` + `up -d` **sin `-v`**. No se ejecutó ninguna operación de Git que modifique algo,
no se usó `--remove-orphans`, no se borró ni movió ningún archivo existente y **no se tocó
`pedidos-saas_postgres_data`** (sigue en `docker volume ls` y el stack heredado siguió
corriendo). Los secretos se nombran por variable; ningún valor aparece en este informe.

---

## 1. Decisiones aplicadas

| # | Decisión | Dónde |
|---|---|---|
| 1 | **FrankenPHP Alpine, modo clásico** (sin directiva `worker`; el log confirma `worker_threads: 0`). Sin root en el 8080 fue viable de forma limpia: se quita la capacidad `NET_BIND_SERVICE` del binario (`setcap -r`) y se dan a `appuser` `/data/caddy` y `/config/caddy`. No hizo falta PHP-FPM + Nginx | `docker/php/Dockerfile`, `docker/frankenphp/Caddyfile` |
| 2 | **Una sola imagen** `pedidos-saas-hardened/app:local`: solo `api` tiene `build:`; `worker` y `scheduler` usan la misma etiqueta. Verificado: los tres contenedores tienen el mismo ID de imagen (`sha256:137e29e85db1…`) | `compose.yaml` |
| 3 | Imagen base `dunglas/frankenphp:1-php8.4-alpine` (resultó PHP 8.4.29, FrankenPHP 1.14.2, Caddy 2.11.9, Alpine 3.25.1). Etiqueta flotante: fijarla por digest es una mejora pendiente | `docker/php/Dockerfile` (`ARG FRANKENPHP_IMAGE`) |
| 4 | Usuario `appuser` uid/gid **1000** (configurable con `ARG APP_UID/APP_GID`) | `docker/php/Dockerfile` |
| 5 | Se mantiene `setcap -r` aunque cuesta **61,6 MB** (Docker guarda una copia del binario al cambiarle el atributo); sin ello, `cap_drop: [ALL]` impediría arrancar FrankenPHP | `docker/php/Dockerfile` |
| 6 | El rol (api, worker o scheduler) lo deduce el entrypoint del comando (`frankenphp`, `queue:work`, `schedule:work`), sin variables extra en compose | `docker/php/entrypoint.sh` |
| 7 | `APP_KEY`/`JWT_SECRET` se generan con `random_bytes` de PHP (32 bytes; AES-256-CBC y HS256) en vez de `key:generate`/`jwt:secret`: no dependen de opciones de paquetes y no imprimen nada | `docker/php/entrypoint.sh` |
| 8 | Caché de config/eventos (y rutas en la api) **en el arranque**, solo con `APP_ENV=production`, dentro de `bootstrap/cache` del contenedor con `umask 077` (archivos `700`). Nunca en la imagen | `docker/php/entrypoint.sh` |
| 9 | `HEALTHCHECK NONE` en la imagen: la base traía uno contra la API de administración (`:2019`), que aquí está desactivada (`admin off`). El healthcheck real va en compose (Fase 4) | `docker/php/Dockerfile` |
| 10 | `curl` se conserva en la imagen para el healthcheck `GET /up` de la Fase 4 | — |
| 11 | En dev, la red `backend` pasa a `internal: false` para que `db` pueda publicar `127.0.0.1:5434` (Docker no publica puertos de contenedores que solo están en redes internas). El perfil endurecido conserva `internal: true` (verificado). `vite` ya estaba solo en `frontend` | `compose.dev.yaml` |
| 12 | `.env.example` con `SEED_DEMO=true` y el aviso "EN PRODUCCIÓN DEBE SER false", para probar el flujo tras clonar | `.env.example` |

### Etapas del Dockerfile

| Etapa | Base | Qué hace | ¿Llega al runtime? |
|---|---|---|---|
| `php-base` | FrankenPHP Alpine | `install-php-extensions pdo_pgsql redis pcntl intl zip opcache`; `php.ini-production` + `docker/php/php.ini` | Sí (es la base) |
| `vendor` | `php-base` | Composer 2; `composer install --no-dev --no-scripts --no-autoloader` (capa cacheable) y luego `composer install --no-dev --optimize-autoloader`; borra archivos de Node/editor; normaliza permisos (directorios 755, archivos 644) | Solo `/app` (código + `vendor/`) |
| `assets` | `node:22-alpine` | `npm ci` + `npm run build`; copia de la etapa `vendor` solo las vistas de paginación que `resources/css/app.css` pide a Tailwind con `@source` | Solo `public/build` |
| `runtime` | `php-base` | `appuser`, `setcap -r`, borra `install-php-extensions`, Caddyfile y entrypoint, código, assets, `public/storage`, permisos, `USER appuser`, `HEALTHCHECK NONE` | — |

---

## 2. Hallazgos del diagnóstico corregidos

| # | Hallazgo | Estado | Evidencia |
|---|---|---|---|
| H3 | `src/.env` podía entrar en la imagen | **Corregido** | `find / -xdev -name ".env*"` en la imagen: ningún resultado |
| H4 | `.dockerignore` incompleto | **Corregido** | En la imagen no existen `tests/`, `phpunit.xml`, `.phpunit.result.cache`, `database.sqlite` ni `public/hot`; `storage/` solo trae los `.gitignore`; `bootstrap/cache/packages.php` se regeneró sin paquetes de desarrollo |
| H7 | API y worker corrían como root | **Corregido** | `whoami` → `appuser`, `id` → `uid=1000` en api, worker y scheduler; PID 1 es de `appuser` en los tres |
| H8 | Imagen de 966 MB con git, unzip y composer | **Corregido** | **477 MB (−50,6 %)**; sin `composer`, `git`, `node`, `npm` ni `install-php-extensions` |
| H9 | La imagen no tenía el código | **Corregido** | Código y `vendor/` dentro de la imagen; el perfil endurecido no monta nada y funciona |
| H10 | `php artisan serve` | **Corregido** | FrankenPHP (Caddy) en el 8080, modo clásico |
| H11 | Faltaba `redis` | **Corregido** | `php -m` muestra `redis`; `queue.default=redis`, `cache.default=redis`, `database.redis.client=phpredis` |
| H12 | Faltaba `pcntl` | **Corregido** | `php -m` muestra `pcntl` (el `$timeout=60` del job y el apagado ordenado ya son posibles; la prueba de señales es de la Fase 4) |
| H14 | `start.sh` sin uso y con riesgo de migraciones simultáneas | **Corregido en el diseño** | Solo la api ejecuta `migrate --force`; worker y scheduler no migran (logs). El archivo viejo sigue: ver sección 6.2 |
| H20 | `storage/` sin volumen | **Completado** | El worker escribe `receipts/1/3.html` (uid 1000) en `app_storage` y la api lo sirve |
| H21 | Puesta en marcha manual | **Corregido (Fase 5 pendiente)** | Con `.env` y `up` se generaron las claves, se migró y se sembró sin pasos manuales. Falta probarlo en otra máquina |
| H22 | Logs a archivo | **Corregido** | `logging.default=stderr`; Caddy y PHP salen en `docker compose logs` |
| H24 | Seed demo siempre | **Corregido** | Primer arranque: "base vacía: cargando datos demo"; segundo: "ya hay 2 tenant(s): no se siembra" |
| H13 | `dockerfile` huérfano en la raíz | **Pendiente de tu aprobación** | Sección 6.2 |

Otro fallo encontrado y corregido en esta fase: la imagen oficial de PHP deja
`/var/www/html` como `www-data` con permisos `1777` (escribible por cualquiera). En la primera
verificación `appuser` pudo crear un archivo ahí. Ahora es `root:root 0755` y la prueba de
escritura falla, como debe ser.

---

## 3. Resultados "Después"

### 3.1 Tamaño

| Imagen | Tamaño |
|---|---|
| Antes: `pedidos-saas-app:latest` y `pedidos-saas-queue:latest` | 966 MB cada una |
| Después: `pedidos-saas-hardened/app:local` (única, para los tres servicios) | **477 MB** (477 213 224 bytes) |
| Reducción por imagen | **−489 MB (−50,6 %)**; como ahora es una imagen y no dos, en disco es un −75 % |

Reparto según `docker history`: la base de FrankenPHP aporta unos 200 MB (PHP compilado 104 MB,
binario `frankenphp` 61,6 MB, Alpine y dependencias); las extensiones, 41,6 MB; `setcap -r`
duplica el binario (61,6 MB); código + `vendor/`, 55,8 MB; `public/build`, 172 kB.

### 3.2 Usuario, permisos y contenido de la imagen

| Comprobación | Resultado |
|---|---|
| `whoami` / `id` (api, worker, scheduler) | `appuser` / `uid=1000(appuser) gid=1000(appuser)` |
| `ls -ld storage bootstrap/cache` | `drwxr-x--- appuser appuser` (los dos) |
| `/var/lib/app-keys` y sus archivos | `drwx------` / `app_key`, `jwt_secret` con `-rw-------` de `appuser` |
| `/var/www/html` | `drwxr-xr-x root root` |
| Código fuera de `storage` y `bootstrap/cache` | 1013 directorios `755` y 7045 archivos `644`, de `root:root`; ninguno ejecutable |
| Escritura real como `appuser` | **No** en `/var/www/html`, `public`, `app`, `config`, `vendor`, `routes`. **Sí** en `storage` (y subcarpetas), `bootstrap/cache`, `/var/lib/app-keys`, `/data/caddy`, `/config/caddy` |
| Lectura y recorrido reales como `appuser` | 7045 archivos leídos y 1013 carpetas recorridas, 0 fallos; `public/`: 22 archivos, 0 fallos |
| `php -m` | `pdo_pgsql`, `redis`, `pcntl`, `intl`, `zip`, `Zend OPcache` |
| php.ini | `expose_php=Off`, `display_errors=Off`, `opcache.enable=1`, `opcache.validate_timestamps=Off` |
| Capacidades de `frankenphp` | ninguna (`getcap` sin salida) |
| `.env`, `tests/`, composer, git, node | ausentes |
| Encabezados HTTP | sin `Server` ni `X-Powered-By` |

### 3.3 Pruebas funcionales (perfil endurecido, `127.0.0.1:8080`)

| Prueba | Resultado |
|---|---|
| `GET /up` | 200 |
| `POST /api/auth/login` (usuario demo del README) | 200; `token_type=bearer`, `expires_in=3600`; la cookie cifrada con `APP_KEY` se emite |
| `GET /api/auth/me` | `admin@la-perla.test`, rol `admin`, tenant `la-perla` |
| `POST /api/pedidos` (con `Idempotency-Key`) | 201; pedido 3 en estado `recibido` |
| `PUT /api/pedidos/3/estado` → `confirmado` | 200 |
| Job por Redis | El worker (`queue:work redis`) registró `GenerateOrderReceipt … DONE` dos veces (creación y cambio de estado); tabla `jobs` de PostgreSQL = 0; `queue:failed` sin fallos |
| Comprobante escrito por el worker, leído por la api | `storage/app/private/receipts/1/3.html` (1536 bytes, dueño uid 1000); `GET /api/pedidos/3/comprobante` → 200 `text/html`, contiene el número del pedido |
| Persistencia tras `docker compose down` + `up -d --no-build` (sin `-v`) | Los 4 volúmenes `pedidos-saas-hardened_*` siguen; mismo número de pedidos (2 en `la-perla`); pedido 3 `confirmado`; comprobante 200; las claves se reutilizan ("se usa el valor guardado en el volumen de claves" en los tres servicios); **un token emitido antes del `down` sigue siendo válido** (`JWT_SECRET` no cambió); "Nothing to migrate"; no se volvió a sembrar |

Tamaño de los volúmenes tras las pruebas: `postgres_data` 49,6 MB, `app_storage` 6,3 kB,
`redis_data` 5,5 kB, `app_keys` 115 B.

---

## 4. Archivos

| Archivo | Estado | Contenido |
|---|---|---|
| `docker/php/Dockerfile` | nuevo | 4 etapas: `php-base`, `vendor`, `assets`, `runtime` |
| `docker/php/entrypoint.sh` | nuevo (LF) | Rol, claves, espera a BD/Redis, migrate (api), seed condicional, `storage:link`, cachés de arranque |
| `docker/php/php.ini` | nuevo (LF) | Producción: opcache, `expose_php=Off`, límites de subida |
| `docker/frankenphp/Caddyfile` | nuevo (LF) | Modo clásico, `:8080`, `admin off`, sin HTTPS automático, logs a stderr |
| `docs/informe/03-fase2.md` | nuevo | Este informe |
| `compose.yaml` | modificado | `TODO(F2)` resueltos: `build:` solo en api (target `runtime`), comentarios |
| `compose.dev.yaml` | modificado | `PHP_OPCACHE_VALIDATE_TIMESTAMPS=1`; `backend.internal: false` en dev; nota de lo no verificado |
| `.env.example` | modificado | `SEED_DEMO=true` con el aviso para producción |

No se modificaron `.dockerignore`, `.gitattributes`, `README.md`, `src/` ni tu `.env`.

---

## 5. Comandos de la evidencia "Después"

Guárdala en `docs/informe/evidencias/fase_2/`. Son comandos de **PowerShell** desde la raíz del
repo y no imprimen secretos. **No captures** `docker compose config` sin `--quiet`/`--services`,
ni el contenido de `/var/lib/app-keys` ni `.env`.

> **Comillas:** E2, E4 y la consulta `psql` de E5 llevan comillas dobles dentro de `sh -c '...'`.
> **Windows PowerShell 5.1** las altera al pasarlas a `docker.exe`. Ejecútalos en
> **PowerShell 7.3 o superior** o en **Git Bash** (cambiando el `foreach` de PowerShell por un
> `for` de bash). En esta fase, E2 y E4 se ejecutaron desde Git Bash, y E5/E6 con un script
> de PowerShell equivalente (fuera del repo). Los comandos de abajo son la versión limpia de
> lo ejecutado, no una copia literal.

**E1. Tamaño y capas**

```powershell
docker images --format "{{.Repository}}:{{.Tag}}  {{.Size}}" | Select-String "pedidos-saas"
docker history pedidos-saas-hardened/app:local
docker image inspect pedidos-saas-hardened/app:local --format "user={{.Config.User}} healthcheck={{json .Config.Healthcheck}}"
```

**E2. Contenido de la imagen** (contenedor efímero, sin red ni volúmenes)

```powershell
docker run --rm --network none --entrypoint sh pedidos-saas-hardened/app:local -c '
whoami; id
php -m | grep -E "^(pdo_pgsql|redis|pcntl|intl|zip|Zend OPcache)$"
cd /var/www/html; ls -ld /var/www/html storage bootstrap/cache public /var/lib/app-keys
for d in /var/www/html public app vendor storage bootstrap/cache /var/lib/app-keys; do f="$d/.w$$"; if ( : > "$f" ) 2>/dev/null; then rm -f "$f"; echo "PUEDE escribir    $d"; else echo "NO puede escribir $d"; fi; done
find / -xdev \( -name ".env" -o -name ".env.*" \) 2>/dev/null; echo "(fin .env)"
for p in tests phpunit.xml; do [ -e "$p" ] && echo "PRESENTE $p" || echo "ausente  $p"; done
for b in composer git node npm; do command -v $b >/dev/null && echo "PRESENTE $b" || echo "ausente  $b"; done
getcap /usr/local/bin/frankenphp; echo "(sin salida = sin capacidades)"'
```

**E3. Arranque y misma imagen para los tres servicios**

```powershell
docker compose up -d --no-build
docker compose ps
foreach ($s in 'api','worker','scheduler') { "{0,-10} {1}" -f $s, (docker inspect --format '{{.Image}}' "pedidos-saas-hardened-$s-1") }
docker compose logs api worker scheduler | Select-String "entrypoint|FrankenPHP started"
docker volume ls | Select-String "pedidos-saas"      # pedidos-saas_postgres_data sigue ahí
```

**E4. Usuario, permisos y extensiones en los contenedores en marcha**

```powershell
foreach ($s in 'api','worker','scheduler') {
  "== $s"
  docker compose exec -T $s sh -c 'whoami; id; ps -o pid,user,args | head -2; ls -ld storage bootstrap/cache /var/lib/app-keys; ls -l /var/lib/app-keys | tail -n +2 | cut -c1-30; php -m | grep -E "^(redis|pcntl)$"'
}
foreach ($k in 'queue.default','cache.default','database.redis.client','app.env','app.debug','logging.default') { docker compose exec -T api php artisan config:show $k }
```

**E5. Flujo funcional** (usuario demo del README; el token no se imprime)

```powershell
$base = 'http://127.0.0.1:8080'
(Invoke-WebRequest "$base/up" -UseBasicParsing).StatusCode
$login = Invoke-RestMethod "$base/api/auth/login" -Method Post -ContentType 'application/json' -Body (@{ email='admin@la-perla.test'; password='password' } | ConvertTo-Json)
$h = @{ Authorization = "Bearer $($login.access_token)"; Accept = 'application/json' }
"token_length=$($login.access_token.Length)"
$p = (Invoke-RestMethod "$base/api/products" -Headers $h).data | Where-Object { $_.stock -eq $null -or $_.stock -ge 1 } | Select-Object -First 1
$h2 = $h.Clone(); $h2['Idempotency-Key'] = "evid-$([guid]::NewGuid())"
$o = (Invoke-RestMethod "$base/api/pedidos" -Method Post -Headers $h2 -ContentType 'application/json' -Body (@{ customer_name='Evidencia'; customer_phone='+593990000099'; payment_method='efectivo'; items=@(@{ product_id=$p.id; quantity=1 }) } | ConvertTo-Json -Depth 5)).data
"pedido $($o.id) $($o.order_number) $($o.status)"
(Invoke-RestMethod "$base/api/pedidos/$($o.id)/estado" -Method Put -Headers $h -ContentType 'application/json' -Body '{"status":"confirmado"}').data.status
Start-Sleep 5
docker compose logs worker --tail 6
$r = Invoke-WebRequest "$base/api/pedidos/$($o.id)/comprobante" -Headers $h -UseBasicParsing; "$($r.StatusCode) $($r.Headers['Content-Type']) $($r.Content.Contains($o.order_number))"
docker compose exec -T worker ls -ln storage/app/private/receipts/1/
docker compose exec -T db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -tAc "select count(*) from jobs"'   # 0: la cola no usa PostgreSQL
```

**E6. Persistencia** (en la misma sesión de PowerShell que E5; **sin `-v`**)

```powershell
docker compose down
docker volume ls | Select-String "pedidos-saas"
docker compose up -d --no-build
Start-Sleep 15
(Invoke-RestMethod "$base/api/pedidos/$($o.id)" -Headers $h).data | Select-Object order_number, status   # token de antes del down
(Invoke-WebRequest "$base/api/pedidos/$($o.id)/comprobante" -Headers $h -UseBasicParsing).StatusCode
docker compose logs api worker scheduler | Select-String "APP_KEY|JWT_SECRET|SEED_DEMO|Nothing to migrate"
Remove-Variable login, h, h2
```

---

## 6. Propuestas (no aplicadas; necesitan tu OK)

### 6.1 Endurecimiento extra de los contenedores

Para **api, worker y scheduler** (en el bloque `x-app` de `compose.yaml`):

```yaml
  read_only: true
  cap_drop: [ALL]
  security_opt:
    - no-new-privileges:true
  tmpfs:
    - /tmp:uid=1000,gid=1000,mode=0700
    - /var/www/html/bootstrap/cache:uid=1000,gid=1000,mode=0700
    - /config:uid=1000,gid=1000,mode=0700    # /config/caddy y psysh
    - /data:uid=1000,gid=1000,mode=0700      # /data/caddy
```

| Medida | Por qué funciona aquí | Riesgo / qué hay que verificar |
|---|---|---|
| `cap_drop: [ALL]` | El binario ya no tiene capacidades (`setcap -r`), escucha en el 8080 y PHP CLI no necesita ninguna | Verificar que FrankenPHP arranca y que `queue:work` atiende SIGTERM |
| `no-new-privileges` | Ningún proceso necesita elevar privilegios (no hay `sudo`, `su` ni binarios setuid en uso) | Bajo |
| `read_only: true` + `tmpfs` | Lo único que se escribe fuera de los volúmenes es `bootstrap/cache` (cachés del entrypoint, que incluyen las claves, así quedarían **solo en RAM**), `/tmp` (subidas de PHP) y los directorios de Caddy | Al montar `tmpfs` sobre `bootstrap/cache` se ocultan los `packages.php`/`services.php` de la imagen; Laravel los regenera si faltan (no verificado aquí). Comprobar subida de imágenes (`/tmp`) y que las opciones `uid`/`gid` de `tmpfs` funcionen en Docker Desktop (no verificado) |

Para **db y redis**: `no-new-privileges:true` sí. `cap_drop: [ALL]` **no tal cual**: sus
entrypoints oficiales arrancan como root y hacen `chown` y cambio de usuario, así que harían
falta `cap_add` concretos (`CHOWN`, `SETUID`, `SETGID`, `DAC_OVERRIDE`, `FOWNER`). Lo
recomiendo como paso aparte y probado.

### 6.2 Archivos antiguos a eliminar

| Archivo | Por qué | Cuándo |
|---|---|---|
| `dockerfile` (raíz) | Huérfano, nadie lo usa, referencia `docker/start.sh` que no existe y choca en Windows con `Dockerfile` por las mayúsculas (H13). Sustituido por `docker/php/Dockerfile` | **Ya** |
| `docker/app/Dockerfile` | Sustituido por `docker/php/Dockerfile` (root, 966 MB, sin código) | **Junto con `docker-compose.yml`**: el stack heredado `pedidos-saas` (todavía en marcha) lo usa en su `build`. Borrarlo antes no rompe sus contenedores ya creados, pero sí un futuro `docker compose -f docker-compose.yml build` |
| `docker/app/start.sh` | Nadie lo usa; su lógica (migrar en cada servicio, `artisan serve`, `config:cache` sin claves) la sustituye `docker/php/entrypoint.sh` | **Ya** (o junto con la carpeta `docker/app/`) |
| `docker-compose.yml` | Ya propuesto en la Fase 1 (contraseña literal, H1) | Cuando dejes el stack heredado, después de respaldar su base |

---

## 7. Propuesta aparte: etapa `dev` para `compose.dev.yaml` (no aplicada)

El perfil de desarrollo **no se probó** en esta fase. Problemas previstos con la imagen actual:

1. La imagen trae `vendor/` **sin** paquetes de desarrollo y sin Composer, pero
   `src/bootstrap/cache/packages.php` del host (montado en dev) puede listar `pail` o
   `collision`. Laravel fallaría con "class not found" hasta regenerar esa caché.
2. `compose.dev.yaml` hereda `image: pedidos-saas-hardened/app:local`: un build en dev
   **sobrescribiría la etiqueta del perfil endurecido**.
3. Con `appuser` (uid 1000), escribir en el bind mount de Windows no está verificado.

Propuesta:

```dockerfile
# En docker/php/Dockerfile, después de runtime:
FROM runtime AS dev
USER root
COPY --from=vendor /usr/local/bin/composer /usr/local/bin/composer
ENV PHP_OPCACHE_VALIDATE_TIMESTAMPS=1 APP_ENV=local
USER appuser
```

```yaml
# En compose.dev.yaml:
services:
  api:
    image: pedidos-saas-dev/app:local
    build:
      target: dev
  worker:    { image: pedidos-saas-dev/app:local }
  scheduler: { image: pedidos-saas-dev/app:local }
```

Además, la primera vez dentro del contenedor dev: `composer install` (con dev) sobre el volumen
`dev_vendor`. Si el bind mount impide escribir a `appuser`, la alternativa es
`user: "0:0"` **solo** en `compose.dev.yaml`.

---

## 8. Detalles menores pendientes

- El entrypoint escribe "cachés de config/eventos/rutas" también en worker y scheduler, pero
  allí no se cachean rutas (solo es el texto). Se corrige con el próximo build.
- `docker ps` muestra `80, 443, 2019, 8080/tcp` en worker y scheduler: son `EXPOSE` heredados
  de la imagen base, **no publicados** (solo la api publica `127.0.0.1:8080`). Fase 3.
- `php artisan tinker` avisa que no puede escribir en `/config/psysh` (`XDG_CONFIG_HOME=/config`
  pertenece a root salvo `/config/caddy`). No afecta a la app; para la evidencia se usó
  `config:show`.
- Hasta la Fase 4, el worker no tiene `restart` y **se detendrá a la hora** por `--max-time=3600`
  (ya señalado en la Fase 1).
- Los pedidos sembrados (1 y 2) no tienen comprobante en `app_storage`; el seeder no despacha el
  job (no verificado en el código).
- **El perfil endurecido quedó en marcha** (`pedidos-saas-hardened`, `127.0.0.1:8080`) junto al
  stack heredado.

## 9. No verificado

- El perfil de desarrollo con la nueva imagen (sección 7).
- Las propuestas de la sección 6.1.
- Que el worker termine un job en curso al recibir SIGTERM (`pcntl` está; la prueba es de la Fase 4).
- Que la red `backend` no tenga salida a Internet (Fase 3).
- Arquitectura ARM64 de la máquina ajena: la imagen se construyó para `amd64` (Fase 5).
- Que `dunglas/frankenphp:1-php8.4-alpine` siga dando las mismas versiones en otro build
  (etiqueta flotante; se recomienda fijar por digest).
