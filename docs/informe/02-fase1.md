# 02 · Fase 1: auditoría aplicada y orquestación con Compose

Proyecto: **pedidos-saas**. Fecha: 2026-12-21. Rama: `docker/fase-1-auditoria-compose`.
Base: [01-diagnostico.md](01-diagnostico.md).

Alcance: solo archivos de configuración y documentación. No se hizo build, up ni down,
no se ejecutó ninguna operación de Git que modifique algo, no se tocó ningún volumen
y no se borró ni movió ningún archivo existente. Los secretos se nombran por variable.

---

## 1. Decisiones aplicadas

| # | Decisión | Dónde se refleja |
|---|---|---|
| 1 | FrankenPHP Alpine, modo clásico (sin worker mode); se valida sin root en el 8080 en la Fase 2 (si falla: PHP-FPM + Nginx) | `compose.yaml` (`api`, `TODO(F2)`) |
| 2 | Scheduler como 5.º servicio, misma imagen, `schedule:work` | `compose.yaml` (`scheduler`) |
| 3 | Comprobantes documentados como HTML; sin PDF | `README.md` |
| 4 | `name: pedidos-saas-hardened`; desarrollo con `name: pedidos-saas-dev`; el volumen `pedidos-saas_postgres_data` no se referencia en ningún archivo nuevo | `compose.yaml`, `compose.dev.yaml` |
| 5 | `.env.example` con marcadores falsos (`CAMBIAR_..._no_usar`), una fuente de verdad por credencial, `APP_KEY`/`JWT_SECRET` vacíos | `.env.example`, `compose.yaml` (`environment` de `x-app`) |
| 6 | API publicada solo como `127.0.0.1:${APP_PORT:-8080}:8080` | `compose.yaml` (`api.ports`) |

Cómo funciona la "fuente única de verdad": el `.env` de la raíz solo define
`POSTGRES_DB`, `POSTGRES_USER`, `POSTGRES_PASSWORD` y `REDIS_PASSWORD`. `compose.yaml` las usa
para `db` y `redis` y las **traduce** a `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` y `REDIS_PASSWORD`
para api, worker y scheduler. Si falta alguna, Compose se niega a arrancar (`${VAR:?mensaje}`).
`src/.env.example` deja `DB_PASSWORD` y `REDIS_PASSWORD` vacíos con un comentario que lo explica.

---

## 2. Estado de los hallazgos del diagnóstico

### 2.1 Corregidos en la Fase 1 (a nivel de configuración)

| # | Hallazgo | Qué se hizo |
|---|---|---|
| H2 | `src/.env.example` traía la contraseña real de desarrollo | `DB_PASSWORD=` vacío (lo inyecta Compose). Sigue en el historial de Git: ver 4.3 |
| H6 | Vite publicado en `0.0.0.0:5173` | No existe en `compose.yaml`; en `compose.dev.yaml` va en `127.0.0.1:${VITE_PORT:-5173}` y solo en la red `frontend` |
| H16 | Sin red propia ni separación | Redes `frontend` y `backend` (`internal: true`); `db` y `redis` solo en `backend`. La verificación práctica es de la Fase 3 |
| H23 | `docker-compose.yml` sin `name:` ni `env_file`, dev y endurecido mezclados | `compose.yaml` (con `name:` y `env_file`) y `compose.dev.yaml` separados. `docker-compose.yml` sigue existiendo: ver 4.4 |
| H25 | "Recibo PDF" vs comprobante HTML | Decisión: se documenta como HTML imprimible (`README.md`) |

### 2.2 Corregidos parcialmente (falta una fase posterior)

| # | Hallazgo | Hecho en la Fase 1 | Falta |
|---|---|---|---|
| H1 | Contraseña de PostgreSQL literal en el compose | `compose.yaml` y `compose.dev.yaml` no tienen ninguna contraseña (comprobado: 0 coincidencias con el valor heredado en los archivos nuevos) | Sigue en `docker-compose.yml` (archivo heredado, pendiente de tu aprobación para retirarlo) y en el historial de Git → **rotarla** (ver 4.3) |
| H3 | `src/.env` podía entrar en la imagen | `.dockerignore` excluye `.env`, `.env.*`, `**/.env`, `**/.env.*`, `*.key`, `*.pem`, `auth.json` | Comprobar con el build de la Fase 2 que no hay `.env` dentro de la imagen |
| H4 | `.dockerignore` incompleto | Excluye `storage` (manteniendo sus `.gitignore`), `public/build`, `public/hot`, `public/storage`, `bootstrap/cache/*.php`, `tests`, `phpunit.xml`, `.phpunit.*`, `*.sql` (p. ej. `respaldo-dev.sql`), `docs`, compose | Verificar en la Fase 2 (tamaño del contexto y contenido de la imagen) |
| H5 | PostgreSQL en `0.0.0.0:5433` | `db` sin `ports` en `compose.yaml` (solo `expose`); en dev solo `127.0.0.1:${DEV_DB_PORT:-5434}` | Prueba con `Test-NetConnection` en la Fase 3 |
| H9 | La imagen depende del bind mount | `compose.yaml` no monta código | El Dockerfile de la Fase 2 debe copiar código y `vendor` |
| H15 | No hay Redis | Servicio `redis` (contraseña + AOF + volumen); `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`, `REDIS_CLIENT=phpredis`, `REDIS_HOST=redis` en `compose.yaml` y en `src/.env.example` | Extensión `phpredis` en la imagen (Fase 2) |
| H19 | No hay scheduler | Servicio `scheduler` con `schedule:work` | Healthcheck y `restart` (Fase 4) |
| H20 | `storage/` sin volumen nombrado | Volumen `app_storage` compartido por api, worker y scheduler | Permisos para el usuario no root (Fase 2) |
| H21 | Puesta en marcha manual | Estructura para "copiar `.env` y `up`": `.env.example` raíz, `env_file`, volumen `app_keys` | Entrypoint que genera claves, migra y siembra (Fase 2); prueba en otra máquina (Fase 5) |
| H22 | `APP_ENV=local`, `LOG_LEVEL=debug`, logs a archivo | `.env.example` raíz: `APP_ENV=production`, `LOG_CHANNEL=stderr`, `LOG_LEVEL=info` | `src/.env.example` (uso local) conserva `local`/`stack`/`debug`; confirmar en la Fase 2 que los logs salen en `docker compose logs` |
| H24 | Usuarios demo con contraseña trivial | `SEED_DEMO=false` por defecto en `.env.example` | El entrypoint debe respetarlo (Fase 2) |

### 2.3 Sin cambios en esta fase (corresponden a otra)

| # | Fase | Marca en `compose.yaml` |
|---|---|---|
| H7 (root), H8 (imagen 966 MB), H10 (`artisan serve`), H11 (`redis`), H12 (`pcntl`), H13 (`dockerfile` huérfano), H14 (`start.sh`) | 2 | `TODO(F2)` |
| H17 (`restart`, worker que muere a la hora), H18 (healthchecks) | 4 | `TODO(F4)` |

Nota sobre H17: hasta la Fase 4, el `worker` del perfil endurecido **no tiene `restart`** y se
detendrá a la hora por `--max-time=3600`. Es intencional para no adelantar la Fase 4.

---

## 3. Archivos

| Archivo | Estado | Contenido |
|---|---|---|
| `compose.yaml` | nuevo | Perfil endurecido: api, worker, scheduler, db, redis; redes y volúmenes; `TODO(F2/F3/F4)` |
| `compose.dev.yaml` | nuevo | Override de desarrollo: bind `./src`, `vendor` en volumen, `vite`, PostgreSQL en `127.0.0.1` |
| `.env.example` | nuevo | Variables de Compose y de Laravel, sin secretos reales |
| `.gitattributes` | nuevo | `eol=lf` para `*.sh`, `Dockerfile`, `Caddyfile`, `*.ini`, `*.conf` |
| `docs/informe/02-fase1.md` | nuevo | Este informe |
| `.dockerignore` | modificado | Ampliado (ver H3/H4) |
| `src/.env.example` | modificado | Redis para colas y caché, `REDIS_HOST=redis`, contraseñas vacías, `APP_URL` al 8080 |
| `README.md` | modificado | Sección nueva "Arquitectura y despliegue con Docker (borrador · Fase 1)" al principio; el resto sin cambios |

`docker/php/Dockerfile` **no existe todavía** (se crea en la Fase 2). `docker compose config`
no lo exige, pero `build`/`up` del perfil endurecido fallarán hasta entonces.

---

## 4. Avisos importantes

### 4.1 `docker compose` sin `-f` ya usa `compose.yaml` (verificado)

Con `compose.yaml` y `docker-compose.yml` en la misma carpeta, Compose avisa
*"Found multiple config files"* y **elige `compose.yaml`** (proyecto `pedidos-saas-hardened`).
Para manejar tu stack heredado (proyecto `pedidos-saas`, con tu base de desarrollo) mientras exista:

```powershell
docker compose -f docker-compose.yml ps
```

> **Ya no aplica (2026-12-22):** `docker-compose.yml` se retiró en el cierre
> ([06-cierre.md](06-cierre.md), sección 3). Ahora `docker compose` sin `-f` usa `compose.yaml`
> sin avisos.

### 4.2 El perfil de desarrollo arranca con una base vacía

`compose.dev.yaml` usa el proyecto `pedidos-saas-dev`, así que crea `pedidos-saas-dev_postgres_data`
(nuevo y vacío). Tu base actual `pedidos-saas_postgres_data` no se toca. Si quieres esos datos en el
perfil nuevo habría que restaurar un volcado (no lo hago sin tu aprobación).

### 4.3 La contraseña heredada debe considerarse expuesta

Su valor está en el historial de Git (en `docker-compose.yml` y en `src/.env.example`). Quitarla de los
archivos no la borra del historial. Recomendación: **no reutilizarla** en el `.env` nuevo y,
cuando retires el stack heredado, cambiarla también ahí. Reescribir el historial no se propone
(es una operación de Git destructiva y la decides tú).

### 4.4 Propuesta de eliminación (pendiente de tu aprobación; no se borró nada)

| Archivo | Por qué | Cuándo |
|---|---|---|
| `docker-compose.yml` | Sustituido por `compose.yaml` + `compose.dev.yaml`; contiene la contraseña literal (H1) | Cuando ya no necesites el stack heredado (antes, respaldar la base) |
| `dockerfile` (raíz) | Huérfano y roto (H13) | Fase 2 |
| `docker/app/Dockerfile`, `docker/app/start.sh` | Sustituidos por `docker/php/` (H14) | Fase 2 |

### 4.5 Detalles de fines de línea

`docker/app/start.sh` y `dockerfile` están en Git con LF, pero en tu copia de trabajo tienen CRLF
(`git ls-files --eol`). Con el nuevo `.gitattributes` Git los seguirá guardando con LF; no
deberían aparecer como modificados (no verificado: depende de `git status` en tu equipo).
No se añadió `* text=auto` en la raíz para no provocar renormalizaciones masivas.

---

## 5. Evidencia "Después" que debes capturar

Guárdala en `docs/informe/evidencias/fase_1/`. Todos los comandos son de **PowerShell**, desde la raíz
del repo, y **no imprimen valores de secretos**. Antes, crea tu `.env` con tus propios valores:

```powershell
Copy-Item .env.example .env
notepad .env      # cambia POSTGRES_PASSWORD y REDIS_PASSWORD (sin el carácter $)
```

> **Nunca captures** la salida de `docker compose config` **sin** `--quiet`, `--services`,
> `--networks`, `--volumes` o `--images`: muestra las contraseñas resueltas. Tampoco abras `.env` en una captura.

**E1. Archivos nuevos y cambios**

```powershell
Get-ChildItem compose.yaml, compose.dev.yaml, .env.example, .gitattributes, .dockerignore | Select-Object Name, Length, LastWriteTime
git status --short
git diff --stat
```

**E2. Validación estática de los dos perfiles** (esperado: `exit=0` dos veces)

```powershell
docker compose -f compose.yaml config --quiet; "exit=$LASTEXITCODE"
docker compose -f compose.yaml -f compose.dev.yaml config --quiet; "exit=$LASTEXITCODE"
```

**E3. Servicios, redes y volúmenes declarados** (solo nombres)

```powershell
docker compose -f compose.yaml config --services
docker compose -f compose.yaml config --networks
docker compose -f compose.yaml config --volumes
docker compose -f compose.yaml -f compose.dev.yaml config --services
```

Esperado: `api worker scheduler db redis`; `frontend backend`;
`postgres_data redis_data app_storage app_keys`; en dev, además `vite`.

**E4. Nombre de proyecto, puertos publicados, red interna y ausencia de bind mounts**

```powershell
foreach ($f in @(@('compose.yaml'), @('compose.yaml','compose.dev.yaml'))) {
  $cfg = docker compose $($f | ForEach-Object { '-f', $_ }) config --format json | ConvertFrom-Json
  "== proyecto: $($cfg.name)"
  $cfg.services.PSObject.Properties | ForEach-Object {
    $p = (@($_.Value.ports) | Where-Object { $_ } | ForEach-Object { "$($_.host_ip):$($_.published)->$($_.target)" }) -join ', '
    $b = ($_.Value.volumes | Where-Object type -eq 'bind' | ForEach-Object target) -join ', '
    "{0,-10} puertos=[{1}] bind=[{2}]" -f $_.Name, $p, $b
  }
  "backend.internal = $($cfg.networks.backend.internal)"
}
Remove-Variable cfg
```

Esperado en `pedidos-saas-hardened`: solo `api puertos=[127.0.0.1:8080->8080]`, ningún `bind`,
`backend.internal = True`. En `pedidos-saas-dev`: además `vite 127.0.0.1:5173`, `db 127.0.0.1:5434`
y `bind=[/var/www/html]` en api, worker, scheduler y vite.

**E5. Secretos fuera de Git y de los archivos nuevos**

```powershell
git ls-files | Select-String -Pattern '(^|/)\.env$'          # esperado: nada
git check-ignore -v .env src/.env                            # ambos ignorados
Select-String -Path .env.example -Pattern '^(POSTGRES_PASSWORD|REDIS_PASSWORD|APP_KEY|JWT_SECRET)='
Select-String -Path src/.env.example -Pattern '^(DB_PASSWORD|REDIS_PASSWORD|REDIS_CLIENT|REDIS_HOST|QUEUE_CONNECTION|CACHE_STORE)='
# La contraseña heredada no aparece en los archivos nuevos (solo muestra el número):
$old = (Select-String -Path docker-compose.yml -Pattern 'POSTGRES_PASSWORD:\s*(\S+)').Matches[0].Groups[1].Value
(Select-String -Path compose.yaml, compose.dev.yaml, .env.example, src/.env.example, README.md, docs/informe/*.md -SimpleMatch $old | Measure-Object).Count   # esperado: 0
Remove-Variable old
```

> **Ya no aplica (2026-12-22):** las tres últimas líneas leían la contraseña heredada de
> `docker-compose.yml`, que se retiró en el cierre. El recuento se hizo en esta fase (0
> coincidencias, sección 7). El valor sigue en el historial de Git (ver 4.3).

**E6. Fines de línea**

```powershell
git check-attr eol -- docker/app/start.sh docker/php/entrypoint.sh   # esperado: eol: lf
```

> **Nota (2026-12-22):** `docker/app/start.sh` se borró en la Fase 2. `git check-attr` sigue
> respondiendo según `.gitattributes` aunque el archivo no exista; lo que importa hoy es
> `docker/php/entrypoint.sh`.

**E7. Pendiente para el primer `up` (Fase 2):** `docker network ls` y `docker volume ls` filtrando
por `pedidos-saas-hardened` (redes y volúmenes propios, y `pedidos-saas_postgres_data` intacto).
No se pueden capturar ahora porque requieren crear el proyecto.

---

## 6. No verificado

- Que Compose construya la imagen **una sola vez** para api, worker y scheduler (comparten `build` e `image`). Fase 2.
- Que FrankenPHP funcione sin root en el 8080 (decisión 1). Fase 2.
- Que `.dockerignore` deje fuera todo lo listado (necesita un build). Fase 2.
- Que con el bind mount de Windows (`compose.dev.yaml`) el usuario no root pueda escribir en `storage/`. Fase 2.
- Que, en desarrollo, un `APP_KEY=` vacío venido de `.env` raíz tape el de `src/.env` (el entorno del
  contenedor tiene prioridad sobre `src/.env` en Laravel; con valor vacío no se probó). Lo resolverá el entrypoint.
- Que la red `backend` con `internal: true` no tenga salida a Internet (Fase 3).
- Que `redis:7.4-alpine` y `postgres:16-alpine` existan para la arquitectura de la máquina ajena (Fase 5).

---

## 7. Validación estática realizada (2026-12-21)

Hecha en una **copia aislada** fuera del repo (carpeta temporal de la sesión) con `compose.yaml`,
`compose.dev.yaml` y un `.env` copiado de `.env.example` (solo marcadores falsos). No se creó
ningún `.env` en el repo. Docker Compose v5.8.1.

| Prueba | Resultado |
|---|---|
| `docker compose -f compose.yaml config --quiet` | `exit=0` |
| `docker compose -f compose.yaml -f compose.dev.yaml config --quiet` | `exit=0` |
| `--services` (endurecido) | `redis db api scheduler worker` |
| `--services` (dev) | `redis db api scheduler vite worker` |
| `--networks` | `backend frontend` |
| `--volumes` (endurecido) | `postgres_data redis_data app_storage app_keys` |
| `--volumes` (dev) | los anteriores + `dev_vendor`, `vite_node_modules` |
| Script E4, endurecido | proyecto `pedidos-saas-hardened`; solo `api` publica `127.0.0.1:8080->8080`; ningún bind mount; `backend.internal = True`; worker y scheduler montan `app_keys` en `:ro` |
| Script E4, dev | proyecto `pedidos-saas-dev`; `db 127.0.0.1:5434->5432`, `vite 127.0.0.1:5173->5173`; bind `/var/www/html` en api, worker, scheduler y vite |
| Prueba negativa: `.env` sin `POSTGRES_PASSWORD` | `exit=1`, *"required variable POSTGRES_PASSWORD is missing a value: Define POSTGRES_PASSWORD en .env"* |
| Sin `-f` en la raíz del repo (`config --no-interpolate --services`) | avisa *"Found multiple config files"* y usa `compose.yaml` |
| La contraseña heredada en los archivos nuevos o modificados | 0 coincidencias (solo se contó, no se imprimió) |
