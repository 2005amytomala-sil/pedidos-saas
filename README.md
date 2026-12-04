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

## Productos y pedidos (paso 6)

Solo el admin puede modificar (`PATCH /api/products/{id}`) o eliminar
(`DELETE /api/products/{id}`) productos. En el PATCH se pueden enviar `name`,
`description`, `price` o `available`; un producto usado en un pedido no se
puede eliminar (409). Tanto admin como empleado pueden crear y consultar
pedidos y cambiar su estado.

- `POST /api/orders`: requiere `customer_name`, `customer_phone` e `items`
  (cada línea con `product_id` y `quantity`). El servidor toma el precio vigente
  y calcula el total. Productos ajenos o no disponibles producen 422.
- `GET /api/orders?status=recibido&per_page=15`: lista paginada, filtrable por
  estado.
- `GET /api/orders/{id}`: devuelve el pedido, sus líneas y el historial.
- `PATCH /api/orders/{id}/status`: recibe `{"status":"confirmado"}`. El camino
  normal es `recibido`, `confirmado`, `en_preparacion`, `listo`, `entregado`.
  Solo admin puede cancelar pedidos recibidos o confirmados. Un salto inválido
  devuelve 409. El historial guarda autor, estados y fecha.

### Probar un pedido desde PowerShell

Con Docker en marcha, inicia sesión como admin y guarda el token:

```powershell
$login = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/auth/login `
  -ContentType 'application/json' `
  -Body (@{ email = 'admin@la-perla.test'; password = 'password' } | ConvertTo-Json)
$headers = @{ Authorization = "Bearer $($login.access_token)" }
```

Crea un producto (puedes omitirlo y usar uno de `GET /api/products`):

```powershell
$product = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/products `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ name = 'Ceviche demo'; description = 'Ceviche fresco'; price = 8.50; available = $true } | ConvertTo-Json)
```

Crea el pedido, lista pedidos, revisa el detalle y avanza por los estados:

```powershell
$order = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/orders `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ customer_name = 'Ana'; customer_phone = '0991234567'; items = @(@{ product_id = $product.data.id; quantity = 2 }) } | ConvertTo-Json -Depth 5)
$orderId = $order.data.id
Invoke-RestMethod -Uri 'http://localhost:8000/api/orders?status=recibido' -Headers $headers
Invoke-RestMethod -Uri "http://localhost:8000/api/orders/$orderId" -Headers $headers
foreach ($status in @('confirmado', 'en_preparacion', 'listo', 'entregado')) {
  Invoke-RestMethod -Method Patch -Uri "http://localhost:8000/api/orders/$orderId/status" `
    -Headers $headers -ContentType 'application/json' -Body (@{ status = $status } | ConvertTo-Json)
}
```

La prueba automatizada usa solo `pedidos_saas_test`, protegida por la
configuración de PHPUnit y el caso base de pruebas.
