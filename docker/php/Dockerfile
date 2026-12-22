# syntax=docker/dockerfile:1
# =============================================================================
# pedidos-saas · imagen ÚNICA para api, worker y scheduler (Fase 2)
#
# Etapas:
#   1. php-base : FrankenPHP Alpine + extensiones (pdo_pgsql, redis, pcntl, intl,
#                 zip, opcache). Base común del builder y del runtime, así las
#                 extensiones con las que Composer resuelve son las mismas que
#                 las de producción.
#   2. vendor   : Composer --no-dev --optimize-autoloader (Composer solo vive aquí).
#   3. assets   : Node compila los assets de Vite (Node solo vive aquí).
#   4. runtime  : php-base + código + vendor/ + public/build. Sin Composer, git,
#                 Node, pruebas ni ningún .env. Usuario appuser (no root).
#
# Construir:  docker compose build api      (contexto = raíz del repo)
# =============================================================================

ARG FRANKENPHP_IMAGE=dunglas/frankenphp:1-php8.4-alpine
ARG NODE_IMAGE=node:22-alpine

# -----------------------------------------------------------------------------
# 1) php-base
# -----------------------------------------------------------------------------
FROM ${FRANKENPHP_IMAGE} AS php-base

# install-php-extensions viene con la imagen de FrankenPHP: instala las
# dependencias de compilación, compila y las borra en la misma capa.
RUN set -eux; \
    install-php-extensions pdo_pgsql redis pcntl intl zip opcache; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php/php.ini $PHP_INI_DIR/conf.d/zz-app.ini

# -----------------------------------------------------------------------------
# 2) vendor: dependencias PHP de producción
# -----------------------------------------------------------------------------
FROM php-base AS vendor

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1 \
    COMPOSER_HOME=/tmp/composer

RUN install-php-extensions @composer-2

WORKDIR /app

# Primero solo composer.json/lock: esta capa se reutiliza mientras no cambien.
COPY src/composer.json src/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress

# Luego el código (.dockerignore deja fuera .env, tests, vendor, node_modules,
# storage con datos, bootstrap/cache/*.php, public/build y public/hot).
COPY src/ ./
RUN set -eux; \
    composer install --no-dev --optimize-autoloader --prefer-dist --no-progress; \
    # Archivos que solo sirven para desarrollo o para Node: fuera del runtime.
    rm -rf package.json package-lock.json .npmrc vite.config.js .editorconfig .gitattributes \
           "$COMPOSER_HOME"; \
    # Los archivos llegan desde Windows con bit de ejecución: se normaliza aquí
    # (no en el runtime, para no duplicar el código en otra capa).
    # Directorios 755 y archivos 644; artisan se invoca con "php artisan".
    find /app -type d -exec chmod 0755 {} +; \
    find /app -type f -exec chmod 0644 {} +

# -----------------------------------------------------------------------------
# 3) assets: build de Vite (Tailwind 4 + Alpine)
# -----------------------------------------------------------------------------
FROM ${NODE_IMAGE} AS assets

WORKDIR /app

# .npmrc trae ignore-scripts=true: npm ci no ejecuta scripts de instalación.
COPY src/package.json src/package-lock.json src/.npmrc ./
RUN npm ci --no-audit --no-fund

COPY src/ ./
# resources/css/app.css hace @source a las vistas de paginación de Laravel
# (dentro de vendor/): se copian solo esas vistas desde la etapa vendor.
COPY --from=vendor /app/vendor/laravel/framework/src/Illuminate/Pagination/resources/views \
                   ./vendor/laravel/framework/src/Illuminate/Pagination/resources/views
RUN npm run build

# -----------------------------------------------------------------------------
# 4) runtime
# -----------------------------------------------------------------------------
FROM php-base AS runtime

ARG APP_UID=1000
ARG APP_GID=1000

# XDG_*: Caddy guarda aquí sus datos y su configuración (deben ser escribibles).
ENV APP_KEYS_DIR=/var/lib/app-keys \
    PHP_OPCACHE_VALIDATE_TIMESTAMPS=0 \
    XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data

RUN set -eux; \
    addgroup -S -g "${APP_GID}" appuser; \
    adduser  -S -D -H -u "${APP_UID}" -G appuser -s /sbin/nologin appuser; \
    # La imagen oficial da a frankenphp la capacidad NET_BIND_SERVICE (para
    # puertos < 1024). Escuchamos en 8080: se quita, así el binario funciona
    # sin root y también con cap_drop: [ALL] + no-new-privileges.
    setcap -r /usr/local/bin/frankenphp; \
    # El instalador de extensiones no hace falta en producción.
    rm -f /usr/local/bin/install-php-extensions; \
    mkdir -p /data/caddy /config/caddy "${APP_KEYS_DIR}"; \
    chown -R appuser:appuser /data/caddy /config/caddy "${APP_KEYS_DIR}"; \
    chmod 700 "${APP_KEYS_DIR}"

COPY docker/frankenphp/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/php/entrypoint.sh /usr/local/bin/app-entrypoint
# Respaldo por si el .sh o el Caddyfile llegan con CRLF desde Windows.
RUN sed -i 's/\r$//' /usr/local/bin/app-entrypoint /etc/frankenphp/Caddyfile \
    && chmod 0755 /usr/local/bin/app-entrypoint

WORKDIR /var/www/html

# Código + vendor (dueño root, solo lectura para appuser) y assets compilados.
COPY --from=vendor /app ./
COPY --from=assets /app/public/build ./public/build

# Solo storage/ y bootstrap/cache/ son escribibles por appuser.
# El enlace public/storage se crea aquí porque public/ no es escribible en runtime.
# La imagen oficial de PHP deja /var/www/html como www-data con 1777 (escribible
# por cualquiera): se devuelve a root:root 0755.
RUN set -eux; \
    chown root:root /var/www/html; \
    chmod 0755 /var/www/html; \
    mkdir -p storage/app/private storage/app/public \
             storage/framework/cache/data storage/framework/sessions \
             storage/framework/views storage/framework/testing \
             storage/logs bootstrap/cache; \
    ln -sfn /var/www/html/storage/app/public public/storage; \
    chown -R appuser:appuser storage bootstrap/cache; \
    chmod -R u=rwX,g=rX,o= storage bootstrap/cache

USER appuser

EXPOSE 8080

# La imagen base trae un HEALTHCHECK contra la API de administración de Caddy
# (localhost:2019), que aquí está desactivada (admin off): fallaría siempre y
# worker/scheduler lo heredarían. Se anula; el healthcheck real de cada
# servicio se define en compose.yaml en la Fase 4.
HEALTHCHECK NONE

ENTRYPOINT ["app-entrypoint"]
# Por defecto: la API (FrankenPHP en modo clásico). worker y scheduler
# cambian solo el command en compose.yaml.
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
