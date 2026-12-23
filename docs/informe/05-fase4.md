# 05 · Fase 4: healthchecks, arranque ordenado, reinicio y resiliencia

Proyecto: **pedidos-saas**. Fecha: 2026-12-21/22. Rama: `docker/fase-4-healthchecks`.
Base: [01-diagnostico.md](01-diagnostico.md), [02-fase1.md](02-fase1.md),
[03-fase2.md](03-fase2.md) y [04-fase3.md](04-fase3.md).

Objetivo: que cada servicio diga si está **sano** (healthcheck), que arranquen **en orden**
(cada uno espera a que sus dependencias estén sanas), que Docker **los vuelva a levantar**
si su proceso termina y que **Redis deje de correr como root** (H26).

Alcance: `compose.yaml`, el script nuevo `scripts/probar-resiliencia.ps1` y este informe.
Con tu permiso, y siempre con `docker compose -f compose.yaml` (proyecto
`pedidos-saas-hardened`): `up -d` sin build, pruebas de resiliencia (`docker kill` solo a
worker y redis, SIGTERM interno, `docker stop`/`start` del worker), un `down` **sin `-v`**
seguido de `up -d`, la prueba de humo y `stats`. Además, una prueba en un contenedor
desechable `redis:7.4-alpine` (`--rm`, sin red, sin volúmenes, contraseña ficticia).
**No** se usó `-v`, `volume rm`, `prune` ni `--remove-orphans`; no se tocó el stack
`pedidos-saas` ni el volumen `pedidos-saas_postgres_data` (sigue en `docker volume ls`);
no se borró ni movió ningún archivo y no se hizo ninguna operación de Git que modifique algo.
Los secretos se nombran por variable; ningún valor aparece en este informe.

---

## 1. Qué se cambió en `compose.yaml`

| Servicio | Healthcheck | `depends_on` (`service_healthy`) | `restart` | Otros |
|---|---|---|---|---|
| `db` | `pg_isready -U $POSTGRES_USER -d $POSTGRES_DB` (ya existía; ahora `start_interval: 1s`) | — | `unless-stopped` | — |
| `redis` | `REDISCLI_AUTH="$REDIS_PASSWORD" redis-cli ping \| grep -q PONG` | — | `unless-stopped` | **Sin root** (H26), contraseña por stdin, AOF igual |
| `api` | `curl -fsS http://127.0.0.1:8080/up` (`start_period: 120s`, `start_interval: 2s`) | `db`, `redis` | `unless-stopped` | — |
| `worker` | PID 1 es `php` ejecutando `queue:work` (lee `/proc`) | `db`, `redis`, `api` | `unless-stopped` | `stop_grace_period: 90s` |
| `scheduler` | PID 1 es `php` ejecutando `schedule:work` | `db`, `redis`, `api` | `unless-stopped` | — |

`restart: unless-stopped` va en el bloque común `x-app` (api, worker, scheduler) y en `db` y
`redis`. Todas las sondas se escriben con `$$` para que la variable la expanda el shell del
contenedor: el valor de ninguna contraseña queda en el archivo ni en `docker inspect`
(`Config.Healthcheck` muestra el texto `$REDIS_PASSWORD`, no su valor).

### 1.1 Por qué cada sonda

- **db, `pg_isready`**: pregunta al servidor si acepta conexiones para ese usuario y esa base.
  No necesita contraseña, así que no hay nada que filtrar.
- **redis, `redis-cli ping`**: un PING **autenticado**. La contraseña viaja en la variable de
  entorno `REDISCLI_AUTH`, que `redis-cli` lee por sí mismo; nunca va como `-a <clave>` en la
  línea de comandos (`ps` la mostraría). `grep -q PONG` es necesario porque `redis-cli` sale
  con código 0 incluso cuando la respuesta es un error (`NOAUTH`, `WRONGPASS`): comprobado,
  con una clave incorrecta la sonda devuelve 1.
- **api, `GET /up`**: la ruta de salud de Laravel (`bootstrap/app.php`); `curl` ya venía en la
  imagen desde la Fase 2. `/up` solo responde cuando el entrypoint terminó (claves, espera a
  BD y Redis, `migrate`, seed) y FrankenPHP escucha. **`start_period: 120s`** es el margen para
  la primera migración + seed demo en un clon limpio: los fallos dentro de ese margen no
  cuentan, y con `start_interval: 2s` el primer éxito la marca healthy enseguida, así que un
  margen grande **no retrasa** el arranque. Medido: con la base ya migrada la api queda healthy
  ~4,5 s después de arrancar (primera sonda `exit=7`, "conexión rechazada", y 2 s después
  `exit=0`). El primer arranque con migraciones + seed **no se midió** (los volúmenes ya
  tenían datos).

### 1.2 Sonda del worker y del scheduler, y sus límites

```yaml
test: ["CMD-SHELL", "test \"$$(cat /proc/1/comm)\" = php && grep -qa 'queue:work' /proc/1/cmdline"]
```

Qué comprueba: que el **PID 1** del contenedor es el ejecutable `php` y que está ejecutando
`queue:work` (o `schedule:work`). Mientras el entrypoint todavía prepara (claves, espera a BD y
Redis, cachés) el PID 1 se llama `app-entrypoint` y la sonda falla; cuando el entrypoint hace
`exec`, pasa a ser `php`. Por eso "healthy" significa "el entrypoint terminó bien y el proceso
real está corriendo".

Por qué esta opción y no otras:

| Opción | Problema |
|---|---|
| `pgrep -f queue:work` | Durante el entrypoint también coincide (`queue:work` es un argumento del script), así que daría "healthy" antes de tiempo |
| `php artisan ...` que haga PING a Redis | Arranca Laravel en cada sonda (CPU y memoria) y mide la **dependencia** (Redis), no el worker |
| Latido (*heartbeat*): el worker escribe una marca de tiempo y la sonda comprueba que es reciente | La más fiable para detectar un worker colgado, pero exige cambiar el código de la app (fuera del alcance de esta tarea). Queda como mejora |
| **`/proc/1/comm` + `/proc/1/cmdline` (elegida)** | Sin paquetes extra, sin arrancar Laravel, sin secretos, funciona con `read_only` y `cap_drop: ALL` |

**Límites (importante):**

1. **No detecta un worker vivo pero colgado.** Si `php` sigue existiendo pero no consume la
   cola, la sonda dice healthy. Mitigan: `--timeout` del worker con `pcntl` (un job que pasa de
   60 s mata al proceso hijo del job y el worker termina, y entonces `restart` lo levanta) y
   `--max-time=3600` (el worker se renueva cada hora).
2. **Comprueba el proceso, no sus dependencias.** Con Redis caído el worker y el scheduler
   siguieron healthy (sección 5.2). Es intencional: mientras el proceso viva, Laravel reintenta.
3. **En Docker Compose, `unhealthy` no reinicia nada.** Docker solo reinicia cuando el proceso
   **termina**; el estado de salud sirve para el arranque ordenado (`depends_on`) y para ver el
   estado. (Reiniciar por `unhealthy` es propio de Swarm u orquestadores, no de Compose.)
   Observado: el worker se quedó `unhealthy` esperando a Redis y Docker no lo tocó.
4. **El scheduler solo se valida como proceso.** Las tareas diarias (`idempotency:prune`,
   `queue:prune-failed`) están programadas (`schedule:list`: "Next Due: 18 hours from now"),
   pero su ejecución real **no se verificó** (ocurre a medianoche UTC).

Límite análogo de la api: **`/up` no comprueba Redis ni la base**. Con Redis caído la api
siguió `healthy` mientras el menú público devolvía 500 (sección 5.2). Por eso el script de
resiliencia usa además una sonda funcional (menú público: lee PostgreSQL y su limitador de
peticiones usa la caché de Redis).

---

## 2. Hallazgos corregidos

| # | Hallazgo (Fase 0) | Estado | Evidencia |
|---|---|---|---|
| **H17** | Sin `restart`; el worker muere a la hora por `--max-time=3600` y nadie lo levanta | **Corregido** | Antes: worker `Exited (0)` tras 60 min, `restart=no restarts=0` (sección 4.1). Después: SIGTERM interno (misma salida limpia, código 0) → Docker lo reinicia solo en 2,7 s y queda healthy en 5,0 s (sección 5.2) |
| **H18** | Solo `db` tenía healthcheck | **Corregido** | Los 5 servicios `(healthy)`; `Healthcheck` definido en cada contenedor (sección 5.1) |
| **H19** | No había scheduler | **Corregido** (servicio creado en la Fase 1; en esta fase, healthcheck, `restart` y arranque ordenado) | `scheduler` healthy; `schedule:list` muestra las 2 tareas diarias; para en 0,5 s con código 0 al recibir SIGTERM. La ejecución real de las tareas no se verificó |
| **H26** | `redis-server` corría como root | **Corregido** | `docker compose top redis` → UID 999; `ps` → usuario `redis`; 0 procesos con la contraseña en su línea de comandos; AOF cargado (sección 3) |

Pendientes de fases anteriores que se cierran aquí:
- H12 (Fase 2): *"la prueba de señales es de la Fase 4"* → **parcialmente verificado**: el
  worker atiende SIGTERM y termina ordenadamente ("Worker STOPPED Interrupted", código 0, sin
  llegar al SIGKILL). **No verificado**: que termine un job **en curso** antes de salir (no había
  ninguno en ejecución durante la prueba).
- Fase 2, sección 6.1: la hora de vida del worker sin `restart` ya no aplica.

---

## 3. H26: Redis sin root

### 3.1 Causa y solución

La línea 11 del `docker-entrypoint.sh` oficial de `redis:7.4-alpine` solo baja de privilegios
si el primer argumento es `redis-server`:

```sh
if [ "$1" = 'redis-server' ] && [ "$(id -u)" = '0' ]; then
	find . \! -user redis -exec chown redis '{}' +
	exec /bin/setpriv --reuid redis --regid redis --clear-groups "$0" "$@"
fi
```

(En esta versión de la imagen se usa `setpriv`; ya no `su-exec` como suponía la Fase 3.)
Antes el comando era `sh -c "exec redis-server ..."`, así que el entrypoint no intervenía y
`redis-server` heredaba root. Ahora:

```yaml
command:
  - sh
  - -c
  - |
    set -eu
    pass="$$(printf '%s' "$$REDIS_PASSWORD" | sed 's/[\\"]/\\&/g')"
    exec docker-entrypoint.sh redis-server - --appendonly yes <<EOF
    requirepass "$$pass"
    EOF
```

- **Se vuelve a pasar por el entrypoint oficial** con `redis-server` como primer argumento: como
  root ajusta con `chown` el dueño de lo que haya en `/data` y **después** baja a usuario `redis`
  (uid 999) con `setpriv`. Es decir, **`redis-server` baja de privilegios tras ajustar los
  permisos de `/data`**.
- **La contraseña ya no es un argumento.** `redis-server -` lee configuración de la entrada
  estándar; aquí, un *heredoc* con `requirepass`. `printf` es un comando interno del shell (no
  crea proceso; comprobado con `type printf`) y `sed` recibe la clave por la tubería, no como
  argumento. `sed` escapa `\` y `"` para que cualquier valor sea válido dentro de las comillas.
  La propuesta de la Fase 3 la pasaba como argumento y dependía de que Redis reescribiera su
  título de proceso; esta no deja ni ese hueco.
- **AOF sin cambios**: `--appendonly yes` sobre el mismo volumen `redis_data`.

### 3.2 El volumen `redis_data` con archivos de root

`appendonlydir/` y `dump.rdb` eran de uid 0. Opciones presentadas:

| Opción | Efecto |
|---|---|
| **A. Dejar que el entrypoint oficial ajuste los permisos (elegida)** | No se borra nada. En el primer arranque hace `chown redis` solo de lo que no sea de `redis`; en los siguientes no hace nada (idempotente). El AOF se conserva |
| B. Recrear solo `redis_data` | Se pierden la caché y la lista negra de JWT (los tokens revocados volverían a valer hasta caducar) |
| C. `chown` manual con un contenedor efímero | Lo mismo que A, como paso aparte |

Resultado tras el cambio (`ls -ln /data`): todo pasó a uid 999; el grupo se queda en 0 porque
el entrypoint solo cambia el dueño (los permisos son `rw-------`/`rwx------`, así que basta).
Los logs de Redis muestran `DB loaded from append only file` con los archivos anteriores.

### 3.3 Prueba previa en un contenedor desechable

`docker run --rm --network none` con `REDIS_PASSWORD` ficticia que contiene `"`, `\`, un espacio
y `$` (para probar el escapado):

```
PID1: uid=999 comm=redis-server cmdline=redis-server *:6379
PING con clave correcta (REDISCLI_AUTH): PONG
PING sin clave: NOAUTH Authentication required.
PING con clave incorrecta: AUTH failed: WRONGPASS ...
sonda compose (exit): 0          sonda con clave incorrecta (exit): 1
appendonly: appendonly yes
busqueda de la clave en /proc/*/cmdline: 0 coincidencias (4 procesos revisados)
```

### 3.4 Evidencia en el perfil (después del `down`/`up`)

**No usar `whoami` dentro de redis como prueba**: `docker compose exec` entra con el usuario por
defecto del contenedor (root, porque el entrypoint necesita arrancar como root para el `chown`),
no con el del proceso `redis-server`. Por eso `whoami` muestra `root` aunque Redis corra como 999:

```
> docker compose exec -T redis whoami
root
```

La prueba correcta es el usuario del **proceso real**:

```
> docker compose top redis
SERVICE  #   UID  PID    PPID   C   STIME  TTY  TIME      CMD
redis    1   999  36719  36694  0   05:42  ?    00:00:00  redis-server *:6379

> docker compose exec -T redis sh -c 'ps -o user,pid,args'
USER     PID   COMMAND
redis        1 redis-server *:6379
root        53 ps -o user,pid,args
```

- `redis-server` es el PID 1, con usuario `redis` (UID 999), y su línea de comandos es solo
  `redis-server *:6379`: **sin la contraseña**. La línea `root ... ps` es el propio `ps` lanzado
  por `exec` (de nuevo, el usuario por defecto del contenedor).
- `/proc/1/status`: `Uid: 999 999 999 999`, `Gid: 1000 1000 1000 1000`.
- Búsqueda del valor de `REDIS_PASSWORD` en `/proc/*/cmdline`: **0 coincidencias**.

---

## 4. Evidencia "Antes"

### 4.1 Observado antes del cambio (en vivo, 2026-12-21 23:35, antes del primer `up`)

El perfil llevaba ~59 min en marcha con la configuración de la Fase 3:

```
SERVICE     STATUS                    STATE
api         Up 59 minutes             running
db          Up 59 minutes (healthy)   running
redis       Up 59 minutes             running
scheduler   Up 59 minutes             running
worker      Up 59 minutes             running

api       restart={"Name":"no"} health=none hc={"Test":["NONE"]}
worker    restart={"Name":"no"} health=none hc={"Test":["NONE"]}
scheduler restart={"Name":"no"} health=none hc={"Test":["NONE"]}
db        restart={"Name":"no"} health=healthy hc=pg_isready ...
redis     restart={"Name":"no"} health=none hc=null
```

- **H18**: solo `db` tenía healthcheck. api, worker y scheduler tenían `HEALTHCHECK NONE` (Fase 2)
  y redis ninguno.
- **H17**: ninguno tenía `restart`. Un minuto después, el worker cumplió `--max-time=3600` y
  **se detuvo solo, sin que nadie lo levantara**:

```
worker status=exited exit=0 started=2026-12-22T03:35:51Z finished=2026-12-22T04:35:54Z restart=no restarts=0

[entrypoint:worker] ejecutando: php artisan queue:work redis --tries=3 --sleep=3 --max-time=3600
  2026-12-22 04:35:54 Worker STOPPED Maximum run time exceeded

SERVICE     STATUS
worker      Exited (0) 33 seconds ago
```

Desde ese momento los pedidos nuevos habrían quedado en la cola sin generar comprobante. Esta
captura ya no se puede repetir con la configuración actual (el contenedor se recreó); queda
como texto. En el stack heredado el comportamiento es el mismo (sin `restart`; diagnóstico, H17).

- **H26**: `redis-server` con `uid=0` (Fase 3, sección 2.1).

---

## 5. Evidencia "Después"

### 5.1 Primer `up -d` con la nueva configuración (00:14, sin build)

```
Container ...-db-1 Started / Waiting      Container ...-redis-1 Started / Waiting
Container ...-db-1 Healthy                Container ...-redis-1 Healthy
Container ...-api-1 Starting / Started / Waiting
Container ...-api-1 Healthy
Container ...-worker-1 Starting           Container ...-scheduler-1 Starting
real 0m16.9s
```

`docker inspect` tras el `up`: los 5 con `restart=unless-stopped` y `health=healthy`; el worker
con `StopTimeout=90`. Historial de sondas de la api (`State.Health.Log`):

```
05:14:23  exit=7   (FrankenPHP aún no escucha: dentro de start_period, no cuenta)
05:14:25  exit=0   -> healthy
05:14:41  exit=0
05:14:56  exit=0
```

### 5.2 `scripts/probar-resiliencia.ps1`: línea de tiempo (00:39:59, `exit=0`)

```
== Prueba salida-worker: SIGTERM desde dentro, codigo 0 (como --max-time)
00:40:04.692  +4.9s  docker compose exec worker kill -TERM 1
00:40:06.270  +6.5s  worker  estado=restarting salud=unhealthy RestartCount=1
00:40:07.403  +7.7s  worker  estado=running    salud=starting  RestartCount=1
00:40:09.658  +9.9s  worker  estado=running    salud=healthy   RestartCount=1
             evento Docker 00:40:06.237  die    worker (codigo de salida 0)
             evento Docker 00:40:06.965  start  worker
RESULTADO salida-worker: OK - reinicio automatico: SI - running en 2.7s, healthy en 5.0s

== Prueba salida-redis
00:40:13.678  docker compose exec redis kill -TERM 1
00:40:14.400  redis  estado=restarting salud=unhealthy RestartCount=1
00:40:14.530  api    estado=running salud=healthy   (api, worker y scheduler siguen healthy)
00:40:14.818  api    GET /api/public/restaurants/la-perla/menu -> 500
00:40:15.959  redis  estado=running salud=starting
00:40:17.357  redis  estado=running salud=healthy
00:40:17.772  api    GET /api/public/restaurants/la-perla/menu -> 200
             evento Docker die redis (codigo de salida 0) / start redis
             RestartCount: redis 0->1; api, worker y scheduler sin cambios
RESULTADO salida-redis: OK - reinicio automatico: SI - healthy en 3.7s, menu 200 en 4.1s

== Prueba kill-worker: docker kill (SIGKILL)
00:40:21.039  docker kill worker   (politica de reinicio: unless-stopped)
00:40:21.522  worker  estado=exited salud=unhealthy
             evento Docker kill worker / die worker (codigo de salida 137)
00:40:43.049  tras 20s: Docker NO reinicio worker por su cuenta
00:40:43.143  docker start worker   (recuperacion manual)
00:40:46.933  worker  estado=running salud=healthy
RESULTADO kill-worker: OK - reinicio automatico: NO - tras docker start: healthy en 3.8s

== Prueba kill-redis: docker kill (SIGKILL)
00:40:50.616  docker kill redis
00:40:52.171  redis  estado=exited   (api, worker y scheduler siguen running/healthy)
00:40:56.490  api    GET .../menu -> 500
             evento Docker die redis (codigo de salida 137)
00:41:16.106  tras 20s: Docker NO reinicio redis por su cuenta
00:41:16.483  docker start redis
00:41:18.024  api    GET .../menu -> 200
00:41:19.134  redis  estado=running salud=healthy
RESULTADO kill-redis: OK - reinicio automatico: NO - healthy en 2.7s, menu 200 en 4.4s

== Prueba stop-worker: docker stop sobre el worker sano
00:41:23.524  docker stop worker
00:41:30.705  docker stop termino en 7.2s
             evento Docker kill worker (SIGTERM) 00:41:24.657 / die worker (codigo de salida 0) 00:41:30.690
             log del worker: "Worker STOPPED Interrupted"
00:41:51.149  tras 20s: Docker NO reinicio worker por su cuenta
00:41:55.095  (tras docker start) worker healthy
RESULTADO stop-worker: OK - reinicio automatico: NO - salida 0; healthy en 3.9s

Prueba        Resultado Docker reinicio solo Detalle
salida-worker OK        SI                   salida 0; running en 2.7s, healthy en 5.0s
salida-redis  OK        SI                   salida 0; running en 2.3s, healthy en 3.7s, menu 200 en 4.1s
kill-worker   OK        NO                   docker kill 0.4s, salida 137; tras docker start: healthy en 3.8s
kill-redis    OK        NO                   docker kill 1.5s, salida 137; tras docker start: healthy en 2.7s, menu 200 en 4.4s
stop-worker   OK        NO                   docker stop 7.2s, salida 0; tras docker start: healthy en 3.9s
RESULTADO: OK. Todos los servicios se recuperaron como se esperaba.
```

### 5.3 Qué hace `unless-stopped` con `docker kill` y con `docker stop` (comprobado, no supuesto)

| Cómo termina el proceso | Código | ¿Docker lo reinicia? (Engine 29.10.1) |
|---|---|---|
| Termina por sí mismo: `--max-time`, error, SIGTERM desde dentro | 0 (o el que sea) | **Sí**, en ~1 s (`RestartCount` +1) |
| **Muere de golpe por SIGKILL desde la VM**, sin la API de Docker (sección 5.3.1) | 137 | **Sí**, en ~1 s (`RestartCount` 0 → 1) |
| `docker kill` | 137 | **No**: se queda `Exited` (observado 20 s en worker y en redis, y varios minutos en la primera ejecución) |
| `docker stop` / `docker compose stop` | 0 (worker: apagado ordenado) | **No**: se queda `Exited` |

- En esta versión de Docker, **`docker kill` cuenta como parada manual**, igual que `docker stop`.
  La primera ejecución del script esperaba lo contrario (que `kill` provocara el reinicio) y
  falló: redis y worker quedaron `Exited (137)` con `RestartCount=0` durante minutos, y hubo
  que arrancarlos con `docker start`. El script se corrigió para registrar este comportamiento
  y medir la recuperación manual; la caída "sola" del proceso se simula con SIGTERM desde
  dentro del contenedor.
- **Por qué SIGTERM y no SIGKILL desde dentro**: el kernel no deja que un proceso del contenedor
  mate con SIGKILL al PID 1 de su propio espacio de nombres; SIGTERM sí llega porque `php`
  (con `pcntl`) y `redis-server` lo atienden.
- `docker stop` es la forma correcta de parar a propósito: Docker lo respeta hasta el siguiente
  `docker start`, `docker compose up` o el reinicio del motor de Docker.
- `docker start` pone `RestartCount` a 0 (se ve en las líneas "antes=1 despues=0").
- No se probó un cierre por falta de memoria (OOM) ni un reinicio del motor de Docker.
- Conclusión: lo que decide el reinicio **no es la señal ni el código de salida** (137 en los
  dos casos), sino **quién la ordena**. Si la parada pasa por la API de Docker (`kill`, `stop`),
  Docker la registra como manual y respeta `unless-stopped`; si el proceso muere por cualquier
  otra causa, Docker lo reinicia.

#### 5.3.1 Caída abrupta del worker sin pasar por la API de Docker (SIGKILL desde la VM)

Objetivo: simular un fallo real (como un OOM o un *segfault*) en el que el proceso muere de golpe
sin que nadie use `docker kill` ni `docker stop`. Se ejecutó **una sola vez**, con tu permiso,
después de comprobar que la cola estaba vacía (0 claves en las bases 0 y 1 de Redis) y sin otros
comandos de Docker en paralelo.

Comando (Windows PowerShell 5.1):

```powershell
$wpid = docker inspect pedidos-saas-hardened-worker-1 --format '{{.State.Pid}}'
docker run --rm --pid=host --network none --cap-drop ALL --cap-add KILL `
  --entrypoint sh -e P=$wpid redis:7.4-alpine `
  -c 'c=$(tr ''\0'' '' '' < /proc/$P/cmdline); echo PID $P: $c; case $c in *queue:work*) kill -KILL $P && echo SIGKILL enviado;; *) echo ABORTADO: no es el worker; exit 1;; esac'
```

- `{{.State.Pid}}` es el PID del worker visto desde la VM de Docker Desktop.
- El contenedor desechable comparte la lista de procesos de la VM (`--pid=host`), así que la
  señal la envía el núcleo directamente, **sin pasar por el motor de Docker**.
- Antes de matar comprueba que ese PID ejecuta `queue:work`; si no, aborta sin tocar nada.
- Mínimos privilegios: solo la capacidad `KILL`, sin red ni volúmenes, `--rm`, y una imagen ya
  descargada.
- **Riesgo**: `--pid=host` ve todos los procesos de la VM (otros proyectos, el propio motor de
  Docker). Lo mitiga la comprobación de `queue:work`; queda una ventana de milisegundos entre la
  comprobación y el `kill`. Se descartó `wsl -d docker-desktop` porque no se verificó que esa
  distro comparta la lista de procesos del motor.

Salida completa (2026-12-22 01:13):

```
ANTES   01:13:08.149  running salud=healthy RestartCount=0 StartedAt=2026-12-22T06:04:01.220323292Z Pid=49058
--- 01:13:08.489 docker run --pid=host ... kill -KILL 49058
PID 49058: php artisan queue:work redis --tries=3 --sleep=3 --max-time=3600
SIGKILL enviado
--- salida del contenedor efimero: exit=0  01:13:11.521
01:13:12.901  +  1,4s  running salud=starting RestartCount=1 StartedAt=2026-12-22T06:13:11.464823839Z Pid=53916
01:13:17.608  +  6,1s  running salud=healthy RestartCount=1 StartedAt=2026-12-22T06:13:11.464823839Z Pid=53916
--- eventos Docker del worker:
1797919991 die exitCode=137
1797919992 start exitCode=<no value>
1797919997 health_status: healthy exitCode=<no value>
DESPUES 01:13:42.137  running salud=healthy RestartCount=1 StartedAt=2026-12-22T06:13:11.464823839Z Pid=53916
```

| Medida | Resultado |
|---|---|
| Código de salida del evento `die` | **137** (128 + 9, SIGKILL) |
| ¿Docker lo reinició? | **Sí**, automáticamente (`start` ~1 s después del `die`; nuevo PID 53916) |
| `RestartCount` | **0 antes → 1 después** |
| Vuelta a `healthy` | ~6 s después del SIGKILL |
| Intervención manual | Ninguna |

(El `RestartCount=0` de partida se explica porque el contenedor se había creado o arrancado de
nuevo a las 06:04 UTC con `up`/`start`, que ponen el contador a 0; ese arranque no se hizo en
esta prueba.) El tiempo del contenedor desechable (~3 s) es su propio arranque; la muerte del
worker y su reinicio ocurren en el mismo segundo (`StartedAt` 06:13:11.46 UTC).

Así queda demostrado lo que `unless-stopped` debe cubrir de verdad: **un worker que muere de forma
abrupta por una causa ajena a Docker vuelve solo**, igual que el que sale con código 0 por
`--max-time`. La prueba quedó en el script como `sigkill-host-worker` (fuera de las pruebas
por defecto).

**Caso del worker y `--max-time`**: al cumplir la hora, el worker sale con código **0** sin que
Docker lo ordene. `unless-stopped` reinicia **sin mirar el código de salida** (con `on-failure`
no volvería, porque 0 no es un fallo). La prueba `salida-worker` reproduce esa misma salida
(SIGTERM interno → "Worker STOPPED", código 0) y Docker lo levantó en 2,7 s. No se esperó una
hora real con la nueva configuración.

**`stop_grace_period: 90s` del worker**: los jobs tienen `$timeout = 60` y la conexión Redis de
la cola `retry_after = 90` (`config/queue.php`). Al recibir SIGTERM el worker termina el job en
curso y sale; 90 s cubren el job más largo (60 s) antes de que Docker envíe SIGKILL, y coinciden
con `retry_after`, así que un job cortado por SIGKILL no se reintentaría antes de que el
worker estuviera parado. Observado: sin jobs en curso, el worker paró en ~6 s con código 0 (no
hizo falta el SIGKILL). El scheduler paró en 0,5 s con código 0 en el `down`, así que se le
deja la espera por defecto (10 s).

**La api ante una caída de Redis**: no se reinicia ni lo necesita. Mientras Redis no está
devuelve 500 en rutas que usan la caché, y vuelve a 200 en cuanto Redis está healthy (4,1 s y
4,4 s en las pruebas). El worker y el scheduler tampoco se reiniciaron por la caída de Redis.
En la primera ejecución, un worker arrancado **mientras Redis estaba parado** se quedó en el
entrypoint ("esperando a Redis (n/60)") y su sonda lo marcó `unhealthy`; al volver Redis,
terminó el entrypoint y pasó a healthy sin reiniciarse.

### 5.4 `down` (sin `-v`) y `up -d`: orden de parada y arranque (00:42)

`docker compose events`, resumido (hora local):

```
00:42:35.538 kill scheduler / kill worker        <- parada: primero los que dependen
00:42:35.783 die worker exit=0
00:42:36.027 die scheduler exit=0
00:42:36.153 kill api
00:42:37.979 die api
00:42:38.115 kill redis / kill db               <- al final, las dependencias
00:42:38.522 die redis exit=0
00:42:38.567 die db exit=0
00:42:41.5   create redis, db, api, scheduler, worker
00:42:42.378 start redis
00:42:43.534 health_status: healthy redis
00:42:43.578 start db
00:42:44.695 health_status: healthy db
00:42:45.793 start api                          <- solo con db y redis healthy
00:42:50.393 health_status: healthy api
00:42:52.307 start worker                       <- solo con la api healthy
00:42:53.174 start scheduler
00:42:54.457 health_status: healthy worker
00:42:55.273 health_status: healthy scheduler
```

(El evento `kill` de Docker en una parada es el envío de SIGTERM, no un SIGKILL.) `down` tardó
5,9 s y `up -d` 12,7 s. Después:

```
SERVICE     STATUS
api         Up 18 seconds (healthy)
db          Up 21 seconds (healthy)
redis       Up 21 seconds (healthy)
scheduler   Up 11 seconds (healthy)
worker      Up 12 seconds (healthy)
```

### 5.5 Prueba de humo y persistencia tras la recreación

```
[OK]    GET /up                                    HTTP 200
[OK]    POST /api/auth/login                       HTTP 200 usuario=admin@la-perla.test
[OK]    GET /api/auth/me                           HTTP 200 rol=admin tenant=la-perla
[OK]    POST /api/pedidos                          HTTP 201 id=7 estado=recibido
[OK]    PUT /api/pedidos/7/estado                  HTTP 200 estado=confirmado
[OK]    GET /api/pedidos/7/comprobante             HTTP 200 contiene numero=True
Resultado: TODO OK (pedido 7)
```

| Dato | Antes del `down` | Después del `up` |
|---|---|---|
| Volúmenes `pedidos-saas-hardened_*` | 4 | los mismos 4 (`pedidos-saas_postgres_data` también sigue) |
| Tenants | 2 | 2 |
| Pedidos | 6 (último id 6) | 6 + el de la prueba de humo = 7 (último id 7) |
| Comprobantes HTML en `app_storage` | 4 | 5 (el nuevo del pedido 7) |
| `app_key` / `jwt_secret` en `app_keys` | archivos de 03:21 | los mismos (03:21) |
| Seed demo | — | "ya hay 2 tenant(s): no se siembra" |
| Redis | AOF activo | `DB loaded from append only file` |

### 5.6 Recursos: `docker compose stats --no-stream`

```
NAME                                CPU %   MEM USAGE / LIMIT    MEM %   NET I/O           BLOCK I/O       PIDS
pedidos-saas-hardened-worker-1      0.00%   39.77MiB / 7.43GiB   0.52%   23.5kB / 91.6kB   86kB / 8.19kB   1
pedidos-saas-hardened-scheduler-1   0.18%   32.84MiB / 7.43GiB   0.43%   3.45kB / 3.09kB   0B / 0B         1
pedidos-saas-hardened-api-1         0.00%   70.64MiB / 7.43GiB   0.93%   56kB / 57.7kB     1.99MB / 0B     50
pedidos-saas-hardened-db-1          0.04%   24.95MiB / 7.43GiB   0.33%   42.9kB / 49.7kB   467kB / 422kB   7
pedidos-saas-hardened-redis-1       0.80%   6.027MiB / 7.43GiB   0.08%   107kB / 22.1kB    41kB / 0B       6
```

Unos **174 MiB en total** en reposo. Worker y scheduler tienen 1 solo proceso (el PID 1 `php`).
La columna LIMIT es la memoria de la máquina virtual de Docker Desktop: **no hay límites de
memoria ni de CPU** por servicio (`mem_limit`, `cpus`). No se pidió en esta fase; queda como
mejora posible.

---

## 6. db y redis no usan `cap_drop`, `read_only` ni `no-new-privileges`

El endurecimiento del bloque `x-app` (`cap_drop: [ALL]`, `no-new-privileges`, `read_only`,
`tmpfs`) se aplica **solo a api, worker y scheduler** (Fase 2, sección 6.1). db y redis no lo
llevan, por esto:

- Sus entrypoints oficiales **arrancan como root a propósito**: ajustan con `chown` sus
  directorios de datos y luego bajan a su usuario (`postgres`: herramienta no revisada en esta
  fase, pero el resultado sí, UID 70; `redis` con `setpriv`, sección 3.1). Para eso necesitan las capacidades `CHOWN`, `SETUID`, `SETGID` (y
  probablemente `DAC_OVERRIDE`/`FOWNER`). Con `cap_drop: [ALL]` el `chown` y el cambio de usuario
  fallarían. Justamente la corrección de H26 **depende** de que el entrypoint pueda hacer eso.
- `read_only` exigiría saber todas las rutas donde escriben fuera del volumen (PostgreSQL:
  socket y lock en `/var/run/postgresql`, `/tmp`; Redis: `/tmp`) y no se ha probado.
- En la Fase 2 se dejaron fuera por indicación expresa, para no cambiar db y redis.
- **Riesgo residual**: bajo. Ninguno publica puertos, viven solo en la red `backend`
  (`internal: true`), Redis exige contraseña y **los dos procesos ya corren sin root**
  (`docker compose top`: `postgres` con UID 70 y `redis-server` con UID 999). La mejora posible, **no aplicada ni probada**, sería
  `cap_drop: [ALL]` + `cap_add: [CHOWN, SETUID, SETGID, DAC_OVERRIDE, FOWNER]` y
  `no-new-privileges` en ambos.

---

## 7. Comandos para capturar la evidencia

Guárdala en `docs/informe/evidencias/fase_4/`. Son comandos de **Windows PowerShell 5.1**
(también sirven en PowerShell 7), desde la raíz del repo, y **no imprimen secretos**. Como en
la Fase 3: **no captures** `docker compose config` sin `--quiet` ni `docker inspect` completo
(`Config.Env` muestra las contraseñas); usa los `--format` de abajo. Con `-f compose.yaml`
desaparece el aviso de "multiple config files".

**C1. Estado y salud de los 5 servicios**

```powershell
docker compose -f compose.yaml ps --format "table {{.Service}}\t{{.Status}}"
foreach ($s in 'db','redis','api','worker','scheduler') { docker inspect "pedidos-saas-hardened-$s-1" --format "$s  health={{.State.Health.Status}}  restart={{.HostConfig.RestartPolicy.Name}}  StopTimeout={{.Config.StopTimeout}}  RestartCount={{.RestartCount}}" }
```

**C2. Las sondas definidas** (muestran `$REDIS_PASSWORD` como texto, nunca el valor)

```powershell
foreach ($s in 'db','redis','api','worker','scheduler') { "== $s"; docker inspect "pedidos-saas-hardened-$s-1" --format "{{json .Config.Healthcheck}}" }
docker inspect pedidos-saas-hardened-api-1 --format "{{range .State.Health.Log}}{{.Start}} exit={{.ExitCode}}{{println}}{{end}}"
```

**C3. H26: usuario del proceso real de Redis** (no uses `whoami`: ver sección 3.4)

```powershell
docker compose -f compose.yaml top redis
docker compose -f compose.yaml exec -T redis sh -c 'ps -o user,pid,args'
docker compose -f compose.yaml exec -T redis grep -E "^(Uid|Gid)" /proc/1/status
docker compose -f compose.yaml exec -T redis ls -ln /data
docker compose -f compose.yaml exec -T redis whoami    # muestra root: es el usuario de exec, no el de redis-server
```

Búsqueda de la contraseña en la lista de procesos (el script entra por la entrada estándar y
usa la variable del contenedor; nunca escribe ni muestra el valor):

```powershell
$sh = @'
n=0; for f in /proc/[0-9]*/cmdline; do grep -qF -e "$REDIS_PASSWORD" "$f" 2>/dev/null && n=$((n+1)); done
echo "procesos con la clave en su linea de comandos: $n"
'@
$sh -replace "`r", '' | docker compose -f compose.yaml exec -T redis sh -c 'tr -d ''\357\273\277'' | sh'
Remove-Variable sh
```

Esperado: `0`. El `tr -d` quita la marca BOM que Windows PowerShell 5.1 antepone al texto
enviado por la tubería (observado aquí incluso con `$OutputEncoding` sin BOM o ASCII: sin él,
`sh` responde `n=0: not found`). El mismo efecto podría afectar al comando E5 de la Fase 3
(PHP por la entrada estándar); no se volvió a probar.

PostgreSQL, para comparar (también sin root):

```powershell
docker compose -f compose.yaml top db
```

Observado: `UID 70` (usuario `postgres` de la imagen Alpine) en el proceso principal y en sus
procesos auxiliares.

**C4. Arranque ordenado** (dos ventanas de PowerShell)

Ventana 1 (déjala abierta; se corta con Ctrl+C):

```powershell
docker compose -f compose.yaml events
```

Ventana 2 (**sin `-v`**: los volúmenes y los datos se conservan):

```powershell
docker compose -f compose.yaml down
docker compose -f compose.yaml up -d
docker compose -f compose.yaml ps --format "table {{.Service}}\t{{.Status}}"
```

En la ventana 2 se ve `Waiting` → `Healthy` de db y redis antes de `Starting` de la api, y lo
mismo de la api antes de worker y scheduler. En la ventana 1, los `health_status: healthy`.

> **Nota (Git Bash):** si alrededor del `down`/`up` compruebas los registros con una consulta
> `psql` con comillas anidadas dentro de `sh -c '...'` (como en 06 §7.2), ejecútala en
> **Git Bash**: en Windows PowerShell 5.1 devuelve vacío. Los comandos de C4 no llevan comillas
> anidadas y funcionan en PowerShell.

**C5. Prueba de resiliencia** (la línea de tiempo es la captura principal; tarda unos 2 min)

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\probar-resiliencia.ps1; "exit=$LASTEXITCODE"
```

Solo una parte, por ejemplo la salida limpia del worker (H17) y el `docker kill`:

```powershell
.\scripts\probar-resiliencia.ps1 -Pruebas salida-worker,kill-worker
```

**C5b. Caída abrupta sin la API de Docker** (sección 5.3.1; usa `--pid=host`, por eso no va en
las pruebas por defecto). El script comprueba antes que todo esté healthy y que la cola esté
vacía, y solo mata si el PID ejecuta `queue:work`. No lances otros comandos de Docker mientras
corre (unos 15 s):

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\probar-resiliencia.ps1 -Pruebas sigkill-host-worker; "exit=$LASTEXITCODE"
```

Esperado: `contenedor efimero: SIGKILL enviado`, evento `die ... (codigo de salida 137)`,
`RestartCount antes=N despues=N+1`, `reinicio automatico: SI` y `exit=0`. Si Docker no lo
reiniciara, el script lo dice y no fuerza nada (`docker compose -f compose.yaml start worker`).

**C6. Prueba de humo y persistencia**

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\smoke-test.ps1; "exit=$LASTEXITCODE"
docker compose -f compose.yaml exec -T api sh -c 'find storage/app/private/receipts -name *.html | wc -l'
docker compose -f compose.yaml logs --no-log-prefix api | Select-String "APP_KEY|JWT_SECRET|SEED_DEMO|migrate"
docker compose -f compose.yaml logs --no-log-prefix redis | Select-String "append only file"
docker volume ls --format "{{.Name}}" | Select-String "pedidos-saas"
```

> **Nota (Git Bash):** las consultas con comillas anidadas dentro de `sh -c '...'` (por ejemplo,
> el recuento de pedidos con `psql` de 06 §7.2) se ejecutan en **Git Bash**: en Windows
> PowerShell 5.1 devuelven vacío (captura `persistencia_mismo_equipo/clon_limpio_mismo_equipo/clon-6-logs-stats.png`).
> Los comandos de C6 no llevan comillas anidadas (el `find` usa solo comillas simples
> exteriores) y funcionan en PowerShell.

**C7. Scheduler (H19)**

```powershell
docker compose -f compose.yaml exec -T scheduler php artisan schedule:list
```

**C8. Recursos**

```powershell
docker compose -f compose.yaml stats --no-stream --format "table {{.Name}}\t{{.CPUPerc}}\t{{.MemUsage}}\t{{.PIDs}}"
```

---

## 8. Archivos

| Archivo | Estado | Contenido |
|---|---|---|
| `compose.yaml` | modificado | Healthchecks de los 5 servicios; `depends_on` con `service_healthy`; `restart: unless-stopped` (en `x-app`, `db` y `redis`); `stop_grace_period: 90s` en el worker; Redis por el entrypoint oficial (sin root) y con la contraseña por stdin; `TODO(F4)` sustituidos |
| `scripts/probar-resiliencia.ps1` | nuevo (ASCII) | Pruebas `salida-worker`, `salida-redis`, `kill-worker`, `kill-redis`, `kill-db` (no por defecto), `stop-worker`, `sigkill-host-worker` (no por defecto: `--pid=host`, cola vacía y comprobación de `queue:work`); línea de tiempo con hora y segundos; eventos `die` con código de salida; sonda funcional de la api; resumen; `exit` 0/1. Parámetros `-Pruebas`, `-BaseUrl`, `-Slug`, `-TimeoutSeconds`, `-ObserveSeconds`. No lee `.env` |
| `docs/informe/05-fase4.md` | nuevo | Este informe |

`compose.dev.yaml` no se tocó: hereda todo del base (no redefine `command`, `healthcheck`,
`restart` ni `depends_on`).

---

## 9. Estado en que queda el entorno

- Perfil `pedidos-saas-hardened`: **en marcha**, los 5 servicios `healthy`, recreado con la
  configuración de esta fase. Contiene un pedido más (id 7) de la prueba de humo.
- Stack heredado `pedidos-saas`: **detenido** como lo dejó la Fase 3; no se tocó.
- Volúmenes: los 4 del perfil y los 3 del stack heredado, intactos.

## 10. No verificado

- El primer arranque de un clon limpio (migraciones + seed) dentro de `start_period: 120s`: no
  se midió; con la base ya migrada la api tarda ~4,5 s. Se valida en la Fase 5.
- Que el worker termine un job **en curso** al recibir SIGTERM (no había jobs en ejecución).
- ~~Una hora real de `--max-time` con la nueva configuración (se reprodujo la misma salida, código
  0, con SIGTERM interno).~~ **Verificado después (2026-12-22):** la captura
  `evidencias/cierre_mismo_equipo/Captura de pantalla 2026-12-22 023333.png` (`docker compose logs --tail 30
  worker`, tomada en este mismo equipo) muestra `07:18:50 Worker STOPPED Maximum run time exceeded`
  y, a continuación, un nuevo arranque del entrypoint sin intervención manual; después el worker
  procesa jobs (`GenerateOrderReceipt … DONE`). Ver 06-cierre.md, sección 6, criterio 8.
- La ejecución real de las tareas diarias del scheduler.
- Un OOM real o un reinicio del equipo completo. La muerte abrupta del proceso sí se probó con
  SIGKILL desde la VM (sección 5.3.1), que es lo que hace el núcleo en un OOM, pero no se provocó
  un OOM de verdad.
- ~~Un reinicio del motor de Docker~~ **Verificado después en este equipo (2026-12-22):** tras
  reiniciar el motor de Docker (Docker Desktop), `unless-stopped` volvió a levantar solos los 5
  servicios del perfil endurecido, y el contenedor antiguo, que no tiene política de reinicio,
  siguió detenido. Capturas en `evidencias/cierre_mismo_equipo/`:
  - `reinicio-motor-1-ps-al-volver.png`: `docker compose ps` con los 5 contenedores
    `pedidos-saas-hardened-*` en `Up About a minute (healthy)`, worker incluido. Su columna
    CREATED dice `20 hours ago`: son los **mismos** contenedores, reiniciados por Docker, no
    recreados. Solo la api publica `127.0.0.1:8080->8080/tcp`.
  - `reinicio-motor-2-contenedor-antiguo-detenido.png`:
    `docker ps -a --filter "name=pedidos-saas-db-1"` → `Exited (0) 23 hours ago`, sin puertos:
    el reinicio del motor no reabrió el 5433.
  - `reinicio-motor-3-ps-healthy.png`: el mismo `docker compose ps`, `Up 3 minutes (healthy)`
    en los 5.

  Límite: las capturas muestran el estado después del reinicio, no el reinicio en sí (se hizo
  desde Docker Desktop). En ninguna se ve un estado `health: starting`: en la primera, a "About a
  minute", los 5 ya estaban `healthy`.
- ~~La prueba `sigkill-host-worker` dentro del script, sin ejecutar~~ **Corregido (2026-12-22): sí
  se ejecutó y dio OK** (2026-12-22 01:17:57; captura `evidencias/fase_4/Captura de pantalla
  2026-12-22 011954.png`, con su continuación en `sigkill-host-worker-ok.png`): cola vacía,
  `SIGKILL enviado` al PID que ejecutaba `queue:work`, evento `die` con salida 137, `RestartCount`
  1 → 2, running en 2,4 s, healthy en 4,7 s, `RESULTADO: OK`, `exit=0`.
- `docker kill` a `db` (excluido a propósito; disponible en el script como `kill-db`).
- `scripts/probar-resiliencia.ps1` en PowerShell 7 (solo se ejecutó en Windows PowerShell 5.1).
- La mejora de capacidades para db y redis (sección 6) y el latido del worker (sección 1.2).
