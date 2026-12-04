# Requerimientos por pasos

## Paso 2: entorno base

- [x] Crear `docker-compose.yml` con PHP 8.4, PostgreSQL 16, volúmenes, puertos y healthcheck.
- [x] Crear Laravel 13 dentro de contenedores, sin PHP ni Composer en Windows.
- [x] Configurar `.env` para PostgreSQL, generar `APP_KEY` y ejecutar migraciones.
- [x] Mantener el proyecto solo API, sin Breeze, Sanctum ni frontend.
- [x] Registrar `routes/api.php` y exponer `GET /api/estado` en JSON.
- [x] Crear `.gitignore`, `.dockerignore` y `README.md`.
- [x] Verificar arranque de servicios, migraciones y endpoint.
