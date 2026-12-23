# 04 · Fase 3: cierre de puertos y red interna

Proyecto: **pedidos-saas**. Fecha: 2026-12-21. Rama: `docker/fase-3-cierre-puertos`.
Base: [01-diagnostico.md](01-diagnostico.md), [02-fase1.md](02-fase1.md) y [03-fase2.md](03-fase2.md).

Objetivo: que PostgreSQL (5432) y Redis (6379) **no se puedan alcanzar desde el host** y que el
único puerto publicado sea el HTTP de la API (`127.0.0.1:8080`).

Alcance: comentarios en `compose.yaml` y `compose.dev.yaml` (sin cambios de comportamiento),
el script nuevo `scripts/verificar-puertos.ps1` y este informe. Con tu permiso: pruebas de solo
lectura sobre el perfil endurecido, que ya estaba en marcha (`docker compose ps`,
`docker inspect`, `docker port`, PHP dentro de los contenedores) y un
`docker compose -f docker-compose.yml stop` del **stack heredado**. Ese comando solo detiene
contenedores; no borra contenedores ni volúmenes. **No** se hizo build, up ni down
del perfil endurecido. No se ejecutó ninguna operación de Git que modifique algo, no se borró
ni movió ningún archivo y `pedidos-saas_postgres_data` sigue intacto (aparece en `docker volume ls`).
Los secretos se nombran por variable; ningún valor aparece en este informe.

---

## 1. Cómo queda la configuración

### 1.1 Perfil endurecido (`compose.yaml`)

Ya venía bien desde la Fase 1. En esta fase solo se verificó y se cambiaron las marcas
`TODO(F3)` por comentarios que dicen qué se comprobó.

| Servicio | `ports` (publicado en el host) | `expose` (solo informativo) | Redes |
|---|---|---|---|
| `api` | `127.0.0.1:${APP_PORT:-8080}:8080` | — | `frontend`, `backend` |
| `worker` | — | — | `backend` |
| `scheduler` | — | — | `backend` |
| `db` | **—** | `5432` | `backend` |
| `redis` | **—** | `6379` | `backend` |

- **`ports`** publica un puerto del contenedor en el host. Solo la api lo tiene, y solo en
  `127.0.0.1`, así que tampoco se ve desde la red local.
- **`expose`** no publica nada: solo documenta en qué puerto escucha el servicio dentro de las
  redes de Docker. Quitarlo no cambiaría el resultado; se deja como documentación.
- **`backend`** tiene `internal: true`: Docker no le da salida a Internet ni permite publicar
  puertos de contenedores que solo están en esa red. Es una segunda barrera: aunque alguien
  añadiera por error `ports:` a `db`, no se publicaría mientras `db` siga solo en `backend`.
  Esto último es el comportamiento documentado de Docker que motivó el cambio de `compose.dev.yaml`
  en la Fase 2; **no se volvió a probar** en esta fase.

### 1.2 Perfil de desarrollo (`compose.yaml` + `compose.dev.yaml`): **solo para desarrollo**

```powershell
docker compose -f compose.yaml -f compose.dev.yaml up -d --build
```

| Servicio | Publicado en el host | Por qué |
|---|---|---|
| `api` | `127.0.0.1:8080` | Igual que en el endurecido |
| `db` | `127.0.0.1:${DEV_DB_PORT:-5434}` | Cliente gráfico (DBeaver, pgAdmin). 5434 para no chocar con el 5433 del stack heredado |
| `vite` | `127.0.0.1:${VITE_PORT:-5173}` | Recarga en caliente del panel |
| `redis` | **nada** | No hace falta ni en desarrollo |

- Todo va a `127.0.0.1`, nunca a `0.0.0.0`: ni siquiera en desarrollo la base se ve desde la red local.
- Para que `db` pueda publicar el 5434, `compose.dev.yaml` cambia `backend` a `internal: false`
  (por eso en dev los contenedores de `backend` sí tienen salida a Internet).
- **No usar `compose.dev.yaml` en un servidor ni en la entrega.** Se añadió el aviso
  "SOLO DESARROLLO" junto al puerto de `db` en ese archivo.
- El perfil de desarrollo **no se levantó** en esta fase. Sus puertos se comprobaron solo
  de forma estática con `docker compose config` (sección 4.1).

---

## 2. Hallazgos corregidos

| # | Hallazgo (Fase 0) | Estado | Evidencia |
|---|---|---|---|
| **H5** | PostgreSQL publicado en `0.0.0.0:5433`, accesible desde la red local | **Corregido** en el perfil endurecido | Antes: 5433 ABIERTO en 127.0.0.1, `::1` y en la IP de la red local (`192.168.100.108`), publicado por `pedidos-saas-db-1` (stack heredado). Después: 5432, 5433, 5434 y 6379 **cerrados** en 127.0.0.1 y en `localhost` (`::1` y 127.0.0.1); `db` sin `PortBindings` |
| **H6** | Vite publicado en `0.0.0.0:5173` | **Corregido** | No existe en `compose.yaml`. En dev va en `127.0.0.1:5173`. El stack heredado (que lo publicaba en `0.0.0.0`) quedó detenido |
| **H16** | Sin red propia ni separación interna/externa | **Corregido y verificado** | `pedidos-saas-hardened_backend` `internal=true` y `_frontend` `internal=false`. db, redis, worker y scheduler solo en `backend`; api en las dos. api, worker y scheduler llegan a `db` y `redis` **por nombre de servicio**; worker y scheduler **no tienen salida a Internet** (`Network unreachable`); la api sí (está en `frontend`) |

Pendiente que se cierra con esto (venía "no verificado" de las Fases 1 y 2): *"que la red
`backend` con `internal: true` no tenga salida a Internet"* → **verificado** desde worker y scheduler.

### 2.1 Comprobación del `TODO(F3)` de Redis y hallazgo nuevo

- **Contraseña de Redis en la lista de procesos: no aparece.** `redis-server` reescribe su
  título de proceso a `redis-server *:6379`. Se buscó el valor de `REDIS_PASSWORD` en
  `/proc/*/cmdline` dentro del contenedor y hubo **0 coincidencias** en el PID 1. El valor
  no se imprimió: se contó y se ocultó con `***`. Sigue estando, como todas las
  variables de entorno, en `docker inspect` (`Config.Env`) de `redis`, `db`, api, worker y scheduler;
  eso solo lo ve quien ya controla Docker en el host.
- **H26 (nuevo, Medio): `redis-server` corre como `root`.** PID 1 con `uid=0`. La causa está en
  la línea 11 del `docker-entrypoint.sh` oficial: solo baja al usuario `redis` (con `su-exec`)
  si el primer argumento es `redis-server`. En `compose.yaml` el comando empieza por `sh -c`
  (para expandir `$REDIS_PASSWORD`), así que el entrypoint no baja privilegios. PostgreSQL
  sí corre como `postgres`. El riesgo es bajo en la práctica, porque Redis no publica
  puertos y está en una red interna con contraseña, pero contradice el objetivo de no usar root.
  **No se corrigió** porque exige recrear `redis` (un `up`) y queda fuera del alcance de puertos.
  Propuesta para la Fase 4, **no probada**:

  ```yaml
  # compose.yaml, servicio redis: volver a pasar por el entrypoint oficial
  command: ["sh", "-c", "exec docker-entrypoint.sh redis-server --appendonly yes --requirepass \"$$REDIS_PASSWORD\""]
  ```

  Así `$1` vuelve a ser `redis-server`, el entrypoint ajusta con `chown` el dueño de `/data`
  y ejecuta `su-exec redis`. Para comprobarlo: el `uid` del PID 1 debe ser distinto de 0,
  y los jobs pendientes del AOF deben seguir ahí después del cambio.

---

## 3. Evidencia "Antes" (stack heredado en marcha)

Con los dos stacks corriendo a la vez, `docker ps` mostraba:

```
NAMES                               PORTS
pedidos-saas-hardened-api-1         127.0.0.1:8080->8080/tcp
pedidos-saas-hardened-db-1          5432/tcp
pedidos-saas-hardened-redis-1       6379/tcp
pedidos-saas-hardened-worker-1      80/tcp, 443/tcp, 2019/tcp, 8080/tcp, 443/udp
pedidos-saas-hardened-scheduler-1   80/tcp, 443/tcp, 2019/tcp, 8080/tcp, 443/udp
pedidos-saas-app-1                  0.0.0.0:8000->8000/tcp, [::]:8000->8000/tcp
pedidos-saas-vite-1                 0.0.0.0:5173->5173/tcp, [::]:5173->5173/tcp
pedidos-saas-db-1                   0.0.0.0:5433->5432/tcp, [::]:5433->5432/tcp
```

`scripts/verificar-puertos.ps1` (Windows PowerShell 5.1), resumido:

```
127.0.0.1                puerto 5433  ABIERTO   <- publicado por: pedidos-saas-db-1
localhost (::1)          puerto 5433  ABIERTO   <- publicado por: pedidos-saas-db-1
localhost (127.0.0.1)    puerto 5433  ABIERTO   <- publicado por: pedidos-saas-db-1
(5432, 5434 y 6379: cerrado en los tres destinos)
http://127.0.0.1:8080/up  responde 200
http://localhost:8080/up  responde 200
RESULTADO: 3 comprobacion(es) fallida(s).   exit=1
```

Además, el 5433 respondía en la IP de la red local del equipo (`192.168.100.108:5433` →
abierto): cualquiera en la misma Wi-Fi podía intentar conectarse a la base del stack heredado.

Luego se detuvo el stack heredado con `docker compose -f docker-compose.yml stop`. Los contenedores
quedaron en `Exited`, sin borrarse, y los volúmenes `pedidos-saas_*` siguen en `docker volume ls`.
`pedidos-saas-app-1` salió con el código 137: Docker lo forzó a cerrarse tras 10 s porque
`php artisan serve` no atiende SIGTERM. Es esperable y no causa daño. Para volver a arrancarlo:
`docker compose -f docker-compose.yml start`.

---

## 4. Evidencia "Después" (solo el perfil endurecido)

### 4.1 Configuración estática

| Prueba | Resultado |
|---|---|
| `docker compose -f compose.yaml config --quiet` | `exit=0` |
| `docker compose -f compose.yaml -f compose.dev.yaml config --quiet` | `exit=0` |
| Puertos del endurecido | `api` `127.0.0.1:8080->8080`; `db`, `redis`, `worker`, `scheduler` sin `ports`; `backend.internal=True` |
| Puertos de dev | además `db` `127.0.0.1:5434->5432` y `vite` `127.0.0.1:5173->5173`; `redis` sin `ports` |

### 4.2 `scripts/verificar-puertos.ps1`

```
== Puertos que deben estar CERRADOS en el host (PostgreSQL / Redis) ==
  127.0.0.1                puerto 5432  cerrado
  localhost (::1)          puerto 5432  cerrado
  localhost (127.0.0.1)    puerto 5432  cerrado
  ... (5433, 5434 y 6379: cerrado en los tres destinos)

== API: puerto 8080 debe RESPONDER ==
  http://127.0.0.1:8080/up           responde 200
  http://localhost:8080/up           responde 200

== Informativo: API en las IPv4 de la red local (debe estar cerrada) ==
  192.168.100.108          puerto 8080  cerrado
  192.168.128.1            puerto 8080  cerrado

RESULTADO: OK. BD y Redis no son accesibles desde el host; la API responde.   exit=0
```

### 4.3 `docker compose ps`

```
SERVICE     STATUS                    PORTS
api         Up 39 minutes             127.0.0.1:8080->8080/tcp
db          Up 39 minutes (healthy)   5432/tcp
redis       Up 39 minutes             6379/tcp
scheduler   Up 38 minutes             80/tcp, 443/tcp, 2019/tcp, 8080/tcp, 443/udp
worker      Up 39 minutes             80/tcp, 443/tcp, 2019/tcp, 8080/tcp, 443/udp
```

#### Cómo leer la columna PORTS

| Forma | Significado | Quién |
|---|---|---|
| `127.0.0.1:8080->8080/tcp` (**con flecha**) | **Publicado**: el puerto 8080 del host, solo en la interfaz de loopback, reenvía al 8080 del contenedor | solo `api` |
| `5432/tcp`, `6379/tcp` (**sin flecha**) | Puerto **declarado pero no publicado** (por `expose` en compose o por `EXPOSE` de la imagen). Solo lo alcanzan otros contenedores de la misma red | `db`, `redis` |
| `80/tcp, 443/tcp, 2019/tcp, 8080/tcp, 443/udp` (**sin flecha**) | `EXPOSE` **heredados** de la imagen base `dunglas/frankenphp` (80/443 de Caddy, 2019 de su API de administración, 8080 de nuestra imagen). Worker y scheduler usan la misma imagen que la api, pero no ejecutan FrankenPHP, así que **nada escucha** en esos puertos y no se publican | `worker`, `scheduler` |

Regla práctica: **si no hay `->`, el puerto no existe en el host.** `EXPOSE` es solo metadato de
la imagen; publicar exige `ports:` (o `-p`/`-P` en `docker run`).

### 4.4 `docker inspect`: ninguna ruta publicada en db ni redis

| Contenedor | `HostConfig.PortBindings` | `PublishAllPorts` | `NetworkSettings.Ports` | `docker port` | Redes |
|---|---|---|---|---|---|
| api | `{"8080/tcp":[{"HostIp":"127.0.0.1","HostPort":"8080"}]}` | `false` | igual que `PortBindings` | `8080/tcp -> 127.0.0.1:8080` | backend, frontend |
| worker | `{}` | `false` | `80, 443, 443/udp, 2019, 8080` → todos `null` | (vacío) | backend |
| scheduler | `{}` | `false` | ídem worker | (vacío) | backend |
| **db** | **`{}`** | `false` | **`{"5432/tcp":null}`** | **(vacío)** | backend |
| **redis** | **`{}`** | `false` | **`{"6379/tcp":null}`** | **(vacío)** | backend |

- `PortBindings` es lo que se pidió publicar (sale de `ports:`). Vacío = nada.
- `PublishAllPorts=false` significa que no se usó `-P`, que publicaría todos los `EXPOSE` en puertos al azar.
- En `NetworkSettings.Ports`, un valor `null` es un puerto declarado **sin** asignación en el host.
- `docker port` lista solo las rutas reales hacia el host; vacío = ninguna.

Redes: `pedidos-saas-hardened_backend` `internal=true` (subred `172.22.0.0/16`),
`pedidos-saas-hardened_frontend` `internal=false`.

### 4.5 Conexión interna por nombre de servicio (PHP dentro de cada contenedor)

El código usa `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `REDIS_HOST`,
`REDIS_PORT` y `REDIS_PASSWORD` del entorno del contenedor y **no imprime** ninguna credencial.

```
== api
DB_HOST=db -> 172.22.0.2 | REDIS_HOST=redis -> 172.22.0.3
PostgreSQL OK  servidor=172.22.0.2:5432
Redis OK  PING=true
Salida a Internet (1.1.1.1:443): SI
== worker
DB_HOST=db -> 172.22.0.2 | REDIS_HOST=redis -> 172.22.0.3
PostgreSQL OK  servidor=172.22.0.2:5432
Redis OK  PING=true
Salida a Internet (1.1.1.1:443): no (Network unreachable)
== scheduler
(igual que worker)
```

Versiones vistas: PostgreSQL 16.16 (musl) y Redis 7.4.12.

Conclusión: la base y Redis **solo** existen dentro de la red `backend`. Desde el host no hay
ninguna ruta a ellos, y la aplicación los alcanza por DNS interno de Docker (`db`, `redis`).

---

## 5. Comandos para capturar la evidencia

Guárdala en `docs/informe/evidencias/fase_3/`. Son comandos de **Windows PowerShell 5.1**
(también sirven en PowerShell 7), desde la raíz del repo, y **no imprimen secretos**.
**No captures** `docker compose config` sin `--quiet`, ni `docker inspect` completo (con
`Config.Env` muestra las contraseñas): usa siempre los `--format` de abajo.

> **Nota (2026-12-22):** `docker-compose.yml` se retiró en el cierre
> ([06-cierre.md](06-cierre.md), sección 3), así que los comandos `docker compose -f
> docker-compose.yml ...` de E1 y E2 ya no funcionan. Los contenedores antiguos
> (`pedidos-saas-app-1`, `-queue-1`, `-vite-1`, `-db-1`) **siguen existiendo** en estado `Exited`
> y conservan su configuración: `docker start pedidos-saas-db-1` volvería a abrir el 5433 en
> `0.0.0.0`. Para ver su estado: `docker ps -a --filter "label=com.docker.compose.project=pedidos-saas"`.

**E1. "Antes": stack heredado** (solo si lo vuelves a arrancar para la captura; después, detenlo de nuevo)

```powershell
docker compose -f docker-compose.yml start
docker ps --format "table {{.Names}}\t{{.Ports}}"
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\verificar-puertos.ps1; "exit=$LASTEXITCODE"   # 5433 ABIERTO, exit=1
Test-NetConnection 127.0.0.1 -Port 5433 -InformationLevel Quiet                                          # True
docker compose -f docker-compose.yml stop
```

Si no quieres volver a arrancarlo, la evidencia "Antes" queda en la sección 3 y en las capturas de la Fase 0.

**E2. "Después": script de puertos** (esperado: todo `cerrado`, 8080 `responde 200`, `exit=0`)

```powershell
docker compose -f docker-compose.yml ps --format "table {{.Name}}\t{{.Status}}"   # stack heredado en Exited
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\verificar-puertos.ps1; "exit=$LASTEXITCODE"
```

Comprobación cruzada con la herramienta de Windows (más lenta, unos segundos por puerto):

```powershell
foreach ($p in 5432,5433,5434,6379,8080) { "{0,-5} {1}" -f $p, (Test-NetConnection 127.0.0.1 -Port $p -InformationLevel Quiet -WarningAction SilentlyContinue) }
# esperado: False en 5432/5433/5434/6379 y True en 8080
```

**E3. `docker compose ps` y rutas publicadas**

```powershell
docker compose ps --format "table {{.Service}}\t{{.Status}}\t{{.Ports}}"
foreach ($s in 'api','worker','scheduler','db','redis') {
  $n = "pedidos-saas-hardened-$s-1"
  "== $s"
  docker inspect $n --format "PortBindings={{json .HostConfig.PortBindings}} PublishAll={{.HostConfig.PublishAllPorts}}"
  docker inspect $n --format "Ports={{json .NetworkSettings.Ports}}"
  "docker port: [" + ((docker port $n) -join '; ') + "]"
}
```

Esperado: solo `api` con `127.0.0.1:8080`; `db` y `redis` con `PortBindings={}`, sus puertos en
`null` y `docker port` vacío.

**E4. Redes**

```powershell
docker network ls --filter name=pedidos-saas-hardened
foreach ($net in 'pedidos-saas-hardened_backend','pedidos-saas-hardened_frontend') { docker network inspect $net --format "{{.Name}} internal={{.Internal}}" }
foreach ($s in 'api','worker','scheduler','db','redis') { "{0,-10} {1}" -f $s, (docker inspect "pedidos-saas-hardened-$s-1" --format "{{range `$k, `$v := .NetworkSettings.Networks}}{{`$k}} {{end}}") }
```

**E5. Conexión interna por nombre de servicio** (pega el bloque completo en la consola)

```powershell
$OutputEncoding = New-Object System.Text.UTF8Encoding $false   # sin BOM al enviar por la tubería
$php = @'
<?php
$h = getenv('DB_HOST'); $rh = getenv('REDIS_HOST');
printf("DB_HOST=%s -> %s | REDIS_HOST=%s -> %s\n", $h, gethostbyname($h), $rh, gethostbyname($rh));
try {
  $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $h, getenv('DB_PORT'), getenv('DB_DATABASE')), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_TIMEOUT => 5]);
  $r = $pdo->query('select inet_server_addr() ip, inet_server_port() p')->fetch(PDO::FETCH_ASSOC);
  printf("PostgreSQL OK  servidor=%s:%s\n", $r['ip'], $r['p']);
} catch (Throwable $e) { echo 'PostgreSQL FALLA: ', get_class($e), "\n"; }
try {
  $r = new Redis(); $r->connect($rh, (int) getenv('REDIS_PORT'), 5); $r->auth(getenv('REDIS_PASSWORD'));
  echo 'Redis OK  PING=', var_export($r->ping(), true), "\n";
} catch (Throwable $e) { echo 'Redis FALLA: ', get_class($e), "\n"; }
$s = @fsockopen('1.1.1.1', 443, $no, $err, 4);
echo 'Salida a Internet (1.1.1.1:443): ', ($s ? 'SI' : "no ($err)"), "\n";
'@
foreach ($s in 'api','worker','scheduler') { "== $s"; $php | docker compose exec -T $s php }
Remove-Variable php
```

> **Nota (Git Bash):** E5 no usa `sh -c`; por eso funciona en PowerShell. Si compruebas la
> conexión con una consulta con comillas anidadas dentro de `sh -c '...'` (por ejemplo, `psql`
> con `-c "select …"`), ejecútala en **Git Bash**: en Windows PowerShell 5.1 devuelve vacío
> (06 §7.3).

El código PHP entra por la entrada estándar y no como argumento: así Windows PowerShell 5.1 no
altera las comillas. Solo imprime el **tipo** de excepción, nunca el mensaje, que podría
contener datos de conexión.

**E6. `pedidos-saas_postgres_data` intacto**

```powershell
docker volume ls --format "{{.Name}}" | Select-String "pedidos-saas"
```

---

## 6. Archivos

| Archivo | Estado | Contenido |
|---|---|---|
| `scripts/verificar-puertos.ps1` | nuevo (ASCII) | Prueba TCP de 5432/5433/5434/6379 en 127.0.0.1 y en cada dirección de `localhost` (`::1` y 127.0.0.1); muestra `cerrado`/`ABIERTO` y qué contenedor publica un puerto abierto; `GET /up` en 8080 (127.0.0.1 y localhost); prueba informativa del 8080 en las IPv4 de la red local; `exit` 0/1. Parámetros `-ApiPort`, `-ClosedPorts` y `-TimeoutMs`. No lee `.env` |
| `docs/informe/04-fase3.md` | nuevo | Este informe |
| `compose.yaml` | modificado (solo comentarios) | `TODO(F3)` sustituidos por lo verificado; referencia a H26 |
| `compose.dev.yaml` | modificado (solo comentarios) | Aviso "SOLO DESARROLLO" en el puerto de `db`; Redis no se publica ni en dev |

Como los cambios en los compose son solo comentarios, no hace falta recrear ningún contenedor.

---

## 7. Estado en que queda el entorno

- Perfil endurecido `pedidos-saas-hardened`: **en marcha**, sin cambios (no se recreó).
- Stack heredado `pedidos-saas`: **detenido** (`stop`, aprobado), con sus contenedores y
  volúmenes conservados. Se vuelve a arrancar con `docker compose -f docker-compose.yml start`.
  Si lo arrancas, el 5433 volverá a estar abierto en `0.0.0.0`: H5 sigue presente en ese stack
  hasta que se retire `docker-compose.yml` (propuesta pendiente desde la Fase 1, sección 4.4).
- **Actualización (2026-12-22):** `docker-compose.yml` se retiró en el cierre. Los contenedores
  antiguos siguen `Exited` y no se borraron; arrancarlos a mano (`docker start`) reabriría el 5433.

## 8. No verificado

- El perfil de desarrollo en marcha: sus puertos (`127.0.0.1:5434`, `127.0.0.1:5173`) solo se
  comprobaron con `docker compose config`.
- Que añadir `ports:` a un servicio que solo está en una red `internal: true` no lo publique:
  comportamiento documentado de Docker, no probado aquí.
- Que `db` y `redis` no tengan salida a Internet: se probó desde worker y scheduler, que están
  en la misma red `backend`. Se deduce que es igual para db y redis, pero no se probó desde ellos.
- La propuesta de H26 (Redis sin root).
- `scripts/verificar-puertos.ps1` en PowerShell 7 (solo se ejecutó en Windows PowerShell 5.1).
- El acceso desde otra máquina de la red local: el 8080 se probó contra las IPs propias del
  equipo, no desde otro equipo. El cortafuegos de Windows podría influir en una prueba externa.
