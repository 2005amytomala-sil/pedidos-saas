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

## Paso 5: aislamiento multitenant y roles

- [x] Verificar el tenant del claim JWT contra el tenant actual del usuario y mantenerlo solo durante la petición.
- [x] Aplicar scope global seguro por defecto a productos, pedidos y líneas; hacer explícitos los bypasses del seeder y pruebas.
- [x] Ejecutar middleware tenant después de autenticar y antes del route model binding.
- [x] Comprobar permisos de lectura para admin/empleado y escritura solo para admin usando el rol actual de la base.
- [x] Implementar listado, detalle y creación validada de productos; ignorar `tenant_id` del body.
- [x] Verificar 404 al consultar producto ajeno y ausencia de mezcla entre peticiones consecutivas.
- [x] Verificar pruebas con `pedidos_saas_test`, incluida seguridad de la base de desarrollo.
- [x] Actualizar README con aislamiento, roles y endpoints de productos.

## Paso 6: flujo de pedidos

- [x] Agregar edición/disponibilidad admin de productos y evitar borrar productos usados.
- [x] Crear pedidos transaccionalmente con precios y total calculados en servidor.
- [x] Añadir listado paginado con filtro, detalle con líneas y cambio de estado.
- [x] Restringir transiciones, cancelación admin y serializar cambios concurrentes con bloqueo de fila.
- [x] Guardar historial de estado con actor, origen, destino y fecha.
- [x] Probar flujo, validaciones, permisos y aislamiento usando `pedidos_saas_test`.
- [x] Actualizar README con ejemplos PowerShell y verificar migración, endpoints y pruebas.

## Paso 7A: menu publico del cliente

- [x] Añadir servicio Docker Node/Vite, Tailwind CSS v4 y Alpine.js sin requerir Node en Windows.
- [x] Guardar colores por restaurante y asignar los temas de La Perla y Don Mario desde el seeder.
- [x] Exponer menu y creacion de pedidos por slug con limite de solicitudes y sin datos privados.
- [x] Reutilizar la creacion transaccional; calcular precios y total en servidor y permitir historial sin usuario.
- [x] Crear pagina Blade responsive con productos, carrito, formulario, carga, errores y confirmacion.
- [x] Verificar 404, validaciones, aislamiento, historial opcional, limite de solicitudes y compilacion con la base de pruebas.
- [x] Actualizar README con endpoints, Docker/Vite y ejemplo PowerShell.
