# Pedidos SaaS

Backend API-first para pedidos en línea de restaurantes, desarrollado con Laravel.

## Entorno local

Requiere Docker Desktop con Docker Compose. Ejecuta `docker compose up --build`
y luego `docker compose exec app php artisan migrate --force`.
La API queda disponible en `http://localhost:8000/api/estado` y PostgreSQL en
el puerto `5433` del host.

## Autenticación JWT

El secreto JWT vive en `src/.env` y no se guarda en Git. Si necesitas generarlo
de nuevo, ejecuta `docker compose exec app php artisan jwt:secret --force`.
Los tokens vencen después de 60 minutos.

- `POST /api/auth/login`: recibe `email` y `password`; devuelve `access_token`,
  `token_type` y `expires_in`. Se permiten hasta 5 intentos por minuto y por IP.
- `GET /api/auth/me`: requiere `Authorization: Bearer <access_token>`; devuelve
  usuario, rol y restaurante.
- `POST /api/auth/logout`: requiere el mismo encabezado e invalida el token.

Usuarios de demostración (contraseña `password`):

- `admin@la-perla.test` y `empleado@la-perla.test`
- `admin@don-mario.test` y `empleado@don-mario.test`

## Pruebas

Las pruebas usan una base PostgreSQL separada llamada `pedidos_saas_test`.
Créala una vez con `docker compose exec db createdb -U pedidos pedidos_saas_test`
y ejecuta `docker compose exec app php artisan test`. La configuración de PHPUnit
fuerza esa base y el caso base aborta si detecta otro nombre.

## Aislamiento multitenant

En rutas protegidas, primero se valida el JWT. El middleware compara el
`tenant_id` firmado con el tenant actual del usuario y establece el contexto
solo para esa petición. No se toma el tenant del body ni de la URL. Si el token
ya no corresponde al tenant del usuario en la base, la petición se rechaza.

Los modelos `Product`, `Order` y `OrderItem` aplican un filtro global: sin
contexto tenant no devuelven filas. El middleware tenant se ejecuta antes del
binding de modelos, por eso un producto de otro restaurante responde 404.
Los roles se leen del usuario actual en la base: admin y empleado pueden
consultar productos; solo admin puede crearlos.

- `GET /api/products` y `GET /api/products/{id}`: admin y empleado.
- `POST /api/products`: solo admin. Acepta `name`, `description`, `price` y
  `available`; `tenant_id` enviado por el cliente se ignora y se asigna desde
  el contexto autenticado.
