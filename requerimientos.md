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

## Paso 4: autenticación con JWT

- [x] Verificar compatibilidad de `php-open-source-saver/jwt-auth` con PHP 8.4 y Laravel 13, e instalar sin ignorar requisitos.
- [x] Configurar guard `api`, secreto JWT fuera de Git y expiración del token.
- [x] Incluir `tenant_id` y `role` en el token.
- [x] Implementar login, consulta de usuario/restaurante y cierre de sesión.
- [x] Responder en JSON con 401/422 y limitar intentos de login.
- [x] Crear pruebas automatizadas que usan solo `pedidos_saas_test`.
- [x] Verificar los casos de autenticación y la protección de la base de desarrollo.
- [x] Actualizar README con uso, pruebas y correos de demostración.
