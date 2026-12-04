# Requerimientos por pasos

## Paso 2: entorno base

- [x] Crear `docker-compose.yml` con PHP 8.4, PostgreSQL 16, volúmenes, puertos y healthcheck.
- [x] Crear Laravel 13 dentro de contenedores, sin PHP ni Composer en Windows.
- [x] Configurar `.env` para PostgreSQL, generar `APP_KEY` y ejecutar migraciones.
- [x] Mantener el proyecto solo API, sin Breeze, Sanctum ni frontend.
- [x] Registrar `routes/api.php` y exponer `GET /api/estado` en JSON.
- [x] Crear `.gitignore`, `.dockerignore` y `README.md`.
- [x] Verificar arranque de servicios, migraciones y endpoint.

## Paso 3: modelo de datos

- [x] Crear migraciones para tenants, usuarios, productos, pedidos y líneas de pedido.
- [x] Añadir roles de usuario y enum de estados del pedido, con estado inicial `recibido`.
- [x] Aplicar claves foráneas compuestas por tenant y restricciones de cantidades y precios.
- [x] Crear modelos Eloquent con relaciones y casts.
- [x] Crear seeder idempotente para La Perla y Don Mario, con usuarios, productos y pedidos de prueba.
- [x] Verificar migraciones, segunda ejecución del seeder, relaciones, casts y restricciones de integridad.
