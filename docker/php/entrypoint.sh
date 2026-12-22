#!/bin/sh
# =============================================================================
# pedidos-saas · entrypoint de la imagen (api, worker y scheduler) · Fase 2
#
# Orden:
#   1. Detecta el rol por el comando: frankenphp → api, queue:work → worker,
#      schedule:work → scheduler; cualquier otro → cli.
#   2. APP_KEY y JWT_SECRET: si vienen con valor (desde .env) se respetan.
#      Si vienen vacíos, se leen del volumen app_keys; si allí tampoco están,
#      la api los genera (permisos 600) y los demás roles esperan a que existan.
#      Nunca se imprimen.
#   3. Espera a PostgreSQL (y a Redis).
#   4. Solo la api: migrate --force (nunca fresh) y, si SEED_DEMO=true y la
#      tabla tenants está vacía, los datos demo.
#   5. Enlace public/storage (ya viene creado en la imagen).
#   6. Solo con APP_ENV=production: config/route/event cache EN EL ARRANQUE,
#      dentro de bootstrap/cache del contenedor (permisos 600), nunca en la imagen.
#   7. exec del comando (queda como PID 1 y recibe SIGTERM directamente).
# =============================================================================
set -eu

cd /var/www/html

log()  { printf '[entrypoint:%s] %s\n' "${APP_ROLE:-?}" "$*" >&2; }
fail() { log "ERROR: $*"; exit 1; }

# --- 1. Rol ------------------------------------------------------------------
if [ -z "${APP_ROLE:-}" ]; then
    case " $* " in
        *" frankenphp "*)    APP_ROLE=api ;;
        *" queue:work "*)    APP_ROLE=worker ;;
        *" schedule:work "*) APP_ROLE=scheduler ;;
        *)                   APP_ROLE=cli ;;
    esac
fi
log "arrancando como usuario $(id -un) (uid $(id -u))."

# --- 2. Claves ---------------------------------------------------------------
KEYS_DIR="${APP_KEYS_DIR:-/var/lib/app-keys}"
KEYS_WAIT="${APP_KEYS_WAIT:-120}"

gen_app_key()    { php -r 'echo "base64:".base64_encode(random_bytes(32));'; }   # AES-256-CBC
gen_jwt_secret() { php -r 'echo bin2hex(random_bytes(32));'; }                  # HS256, 64 caracteres

# resolve_secret VARIABLE ARCHIVO GENERADOR
resolve_secret() {
    var="$1"; file="$KEYS_DIR/$2"; gen="$3"
    eval "current=\${$var:-}"
    if [ -n "$current" ]; then
        log "$var: se usa el valor definido en el entorno (.env)."
        return 0
    fi

    if [ -s "$file" ]; then
        log "$var: se usa el valor guardado en el volumen de claves."
    elif [ "$APP_ROLE" = "api" ]; then
        [ -d "$KEYS_DIR" ] && [ -w "$KEYS_DIR" ] \
            || fail "no se puede escribir en $KEYS_DIR para guardar $var."
        (
            umask 077
            tmp="$file.tmp.$$"
            "$gen" > "$tmp"
            mv -f "$tmp" "$file"     # mv es atómico: los demás nunca leen un archivo a medias
        )
        log "$var: generado y guardado en el volumen de claves (permisos 600)."
    else
        log "$var: esperando a que la api lo genere (máx. ${KEYS_WAIT}s)..."
        i=0
        while [ ! -s "$file" ]; do
            i=$((i + 1))
            [ "$i" -le "$KEYS_WAIT" ] || fail "$var no apareció en $KEYS_DIR. ¿Arrancó la api?"
            sleep 1
        done
        log "$var: disponible en el volumen de claves."
    fi

    value="$(cat "$file")"
    [ -n "$value" ] || fail "$var está vacío en $KEYS_DIR."
    eval "export $var=\"\$value\""
    unset value current
}

resolve_secret APP_KEY    app_key    gen_app_key
resolve_secret JWT_SECRET jwt_secret gen_jwt_secret

# --- 3. Dependencias -----------------------------------------------------------
wait_for() {
    name="$1"; tries="$2"; shift 2
    i=0
    until "$@"; do
        i=$((i + 1))
        [ "$i" -lt "$tries" ] || fail "$name no responde tras $tries intentos."
        log "esperando a $name ($i/$tries)..."
        sleep 2
    done
    log "$name disponible."
}

db_ready() {
    php -r '
        $dsn = sprintf("pgsql:host=%s;port=%s;dbname=%s",
            getenv("DB_HOST") ?: "db", getenv("DB_PORT") ?: "5432", getenv("DB_DATABASE"));
        try { new PDO($dsn, getenv("DB_USERNAME"), getenv("DB_PASSWORD"), [PDO::ATTR_TIMEOUT => 3]); }
        catch (Throwable $e) { exit(1); }
    ' 2>/dev/null
}

redis_ready() {
    php -r '
        try {
            $r = new Redis();
            if (!$r->connect(getenv("REDIS_HOST") ?: "redis", (int) (getenv("REDIS_PORT") ?: 6379), 2.0)) exit(1);
            $p = getenv("REDIS_PASSWORD");
            if ($p !== false && $p !== "" && !$r->auth($p)) exit(1);
            $r->ping();
        } catch (Throwable $e) { exit(1); }
    ' 2>/dev/null
}

wait_for "PostgreSQL" "${DB_WAIT_TRIES:-60}" db_ready
if [ -n "${REDIS_HOST:-}" ]; then
    wait_for "Redis" "${REDIS_WAIT_TRIES:-60}" redis_ready
fi

# --- Carpetas escribibles --------------------------------------------------------
[ -w storage ]         || fail "storage/ no es escribible por $(id -un)."
[ -w bootstrap/cache ] || fail "bootstrap/cache/ no es escribible por $(id -un)."
# Si el volumen app_storage es nuevo o viene de una versión anterior, faltan carpetas.
mkdir -p storage/app/private storage/app/public storage/framework/cache/data \
         storage/framework/sessions storage/framework/views storage/logs

# Una caché de configuración de un arranque anterior del mismo contenedor
# podría tener credenciales viejas: se borra antes de usar artisan.
php artisan config:clear --no-interaction >/dev/null

# --- 4. Migraciones y datos demo (solo api) -------------------------------------
if [ "$APP_ROLE" = "api" ]; then
    log "aplicando migraciones (migrate --force)..."
    php artisan migrate --force --no-interaction

    if [ "${SEED_DEMO:-false}" = "true" ]; then
        tenants="$(php -r '
            $dsn = sprintf("pgsql:host=%s;port=%s;dbname=%s",
                getenv("DB_HOST") ?: "db", getenv("DB_PORT") ?: "5432", getenv("DB_DATABASE"));
            $pdo = new PDO($dsn, getenv("DB_USERNAME"), getenv("DB_PASSWORD"));
            echo (int) $pdo->query("SELECT COUNT(*) FROM tenants")->fetchColumn();
        ')"
        if [ "$tenants" = "0" ]; then
            log "SEED_DEMO=true y la base está vacía: cargando datos demo..."
            php artisan db:seed --force --no-interaction
        else
            log "SEED_DEMO=true pero ya hay $tenants tenant(s): no se siembra."
        fi
    fi
fi

# --- 5. Enlace public/storage ---------------------------------------------------
if [ ! -e public/storage ] && [ ! -L public/storage ]; then
    if [ -w public ]; then
        php artisan storage:link --no-interaction
    else
        log "aviso: falta public/storage y public/ no es escribible (debería venir en la imagen)."
    fi
fi

# --- 6. Cachés de arranque (solo producción) ------------------------------------
if [ "${APP_ENV:-production}" = "production" ]; then
    (
        umask 077
        php artisan config:cache --no-interaction >/dev/null
        php artisan event:cache  --no-interaction >/dev/null
        if [ "$APP_ROLE" = "api" ]; then
            php artisan route:cache --no-interaction >/dev/null
        fi
    )
    if [ "$APP_ROLE" = "api" ]; then
        log "cachés de config, eventos y rutas creadas en bootstrap/cache (solo en este contenedor)."
    else
        log "cachés de config y eventos creadas en bootstrap/cache (solo en este contenedor)."
    fi
fi

# --- 7. Comando final ----------------------------------------------------------
log "ejecutando: $*"
exec "$@"
