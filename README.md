# Pedidos SaaS

Backend API-first para pedidos en línea de restaurantes, desarrollado con Laravel.

## Arquitectura y despliegue con Docker (borrador · Fase 1)

> **Estado:** borrador. La estructura de Compose está lista, pero la imagen
> `docker/php/Dockerfile` se crea en la Fase 2: hasta entonces `docker compose up`
> del perfil endurecido **no funciona**. Las secciones siguientes ("Instalación
> desde cero" y posteriores) describen el stack heredado (`docker-compose.yml`).

### Perfiles

| Archivo | Proyecto Compose | Para qué |
|---|---|---|
| `compose.yaml` | `pedidos-saas-hardened` | Perfil endurecido: sin código montado, sin Vite, solo la API publicada |
| `compose.yaml` + `compose.dev.yaml` | `pedidos-saas-dev` | Desarrollo: monta `./src`, añade Vite y PostgreSQL en `127.0.0.1` |
| `docker-compose.yml` (heredado) | `pedidos-saas` | Stack anterior; se retirará con aprobación |

Cada perfil tiene **volúmenes propios** (`<proyecto>_postgres_data`, etc.).
La base de desarrollo heredada `pedidos-saas_postgres_data` no se usa ni se toca.

### Servicios y red

```
           Host Windows
                │
        127.0.0.1:${APP_PORT:-8080}        ← único puerto publicado
                │
 ┌──────────────┼───────────── red frontend (bridge) ─────────────┐
 │        ┌─────▼─────┐                                            │
 │        │   api     │ FrankenPHP (modo clásico) :8080            │
 │        └─────┬─────┘                                            │
 └──────────────┼────────────────────────────────────────────────┘
 ┌──────────────┼─────── red backend (internal: true, sin Internet) ─┐
 │   ┌────────┐ │ ┌───────────┐                                      │
 │   │ worker │ │ │ scheduler │   queue:work redis / schedule:work   │
 │   └───┬────┘ │ └─────┬─────┘                                      │
 │       ▼      ▼       ▼                                            │
 │   ┌──────────────┐  ┌──────────────┐                              │
 │   │ db :5432     │  │ redis :6379  │   solo "expose", sin puertos │
 │   │ postgres:16  │  │ AOF + pass   │   en el host                 │
 │   └──────────────┘  └──────────────┘                              │
 └───────────────────────────────────────────────────────────────────┘
```

| Servicio | Imagen | Redes | Puerto en el host | Volúmenes |
|---|---|---|---|---|
| `api` | `docker/php/Dockerfile` (Fase 2) | frontend, backend | `127.0.0.1:${APP_PORT:-8080}` → 8080 | `app_storage`, `app_keys` |
| `worker` | la misma | backend | ninguno | `app_storage`, `app_keys` (solo lectura) |
| `scheduler` | la misma | backend | ninguno | `app_storage`, `app_keys` (solo lectura) |
| `db` | `postgres:16-alpine` | backend | ninguno | `postgres_data` |
| `redis` | `redis:7.4-alpine` | backend | ninguno | `redis_data` |

En desarrollo (`compose.dev.yaml`) se añaden `vite` en `127.0.0.1:${VITE_PORT:-5173}`
y PostgreSQL en `127.0.0.1:${DEV_DB_PORT:-5434}` (5434 para no chocar con el 5433 del stack heredado).

Los comprobantes de pedido se generan como **HTML imprimible** (no PDF) en
`storage/app/private/receipts/`; el worker los escribe y la API los lee del volumen `app_storage`.

### Configuración (`.env`)

Un único `.env` en la raíz, copiado de `.env.example`. Compose lo usa para
interpolar `compose.yaml` y como `env_file` de api, worker y scheduler.
Las credenciales tienen una sola fuente de verdad: `POSTGRES_*` y `REDIS_PASSWORD`;
las variables `DB_*`/`REDIS_PASSWORD` de Laravel se derivan en `compose.yaml`.
`APP_KEY` y `JWT_SECRET` van vacíos: los generará el entrypoint (Fase 2).

### Despliegue (objetivo al terminar la Fase 2)

```powershell
git clone <repo> ; cd pedidos-saas
Copy-Item .env.example .env        # cambia los valores CAMBIAR_...
docker compose up -d --build       # perfil endurecido
docker compose ps
```

Desarrollo:

```powershell
docker compose -f compose.yaml -f compose.dev.yaml up -d --build
```

> **Ojo:** con `compose.yaml` presente, un `docker compose ...` sin `-f` usa el
> perfil endurecido. Para manejar el stack heredado mientras exista, usa
> `docker compose -f docker-compose.yml ...`.

## Instalación desde cero

Requiere Docker Desktop con Docker Compose. Desde PowerShell, en la raíz del
repositorio, copia la configuración local y prepara las dependencias PHP dentro
del contenedor. `.env.example` contiene valores locales para Compose, no claves
reales; genera tus propias claves antes de iniciar la aplicación.

```powershell
Copy-Item src/.env.example src/.env
docker compose build app
docker compose run --rm --no-deps app composer install --no-interaction
docker compose run --rm --no-deps app php artisan key:generate --force
docker compose run --rm --no-deps app php artisan jwt:secret --force
docker compose up --build -d
docker compose exec -T app php artisan migrate --force
docker compose exec -T app php artisan db:seed --class=RestaurantDemoSeeder --force
docker compose exec -T db createdb -U pedidos pedidos_saas_test
docker compose exec -T app php artisan test
docker compose exec -T vite npm run build
```

El servicio `vite` instala las dependencias JavaScript al arrancar. La base
`pedidos_saas_test` se crea una sola vez; si ya existe, omite `createdb`.
La base normal de desarrollo es `pedidos_saas`; no uses `migrate:fresh` ni
`migrate:rollback` contra ella. El `.env` local no se versiona; cambia los
valores de demostración antes de desplegar.

## Servicios locales

Requiere Docker Desktop con Docker Compose. Ejecuta `docker compose up --build`;
el servicio `vite` instala las dependencias JavaScript y sirve los recursos en
el puerto `5173`, sin instalar Node en Windows. Luego ejecuta
`docker compose exec app php artisan migrate --force` y
`docker compose exec app php artisan db:seed --class=RestaurantDemoSeeder --force`.
La API queda en `http://localhost:8000`, PostgreSQL en el puerto `5433`, y los
menús públicos en `http://localhost:8000/la-perla` y
`http://localhost:8000/don-mario`.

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

## Pruebas (ejecución segura)

Las pruebas usan una base PostgreSQL aislada, `pedidos_saas_test`, y se ejecutan
**solo en el perfil de desarrollo** (la imagen endurecida no trae pruebas ni PHPUnit):

```powershell
$dev = @('-f', 'compose.yaml', '-f', 'compose.dev.yaml')
# Una sola vez: crear la base de pruebas en el db de DESARROLLO
docker compose @dev exec -T db sh -c 'createdb -U $POSTGRES_USER pedidos_saas_test'
# Ejecutar (with-keys carga APP_KEY y JWT_SECRET del volumen sin mostrarlos)
docker compose @dev exec -T api with-keys php artisan test
```

Protección (hallazgo H27, `docs/informe/06-cierre.md`): `phpunit.xml` fuerza con
`<server>` y `<env>` la base `pedidos_saas_test`, la caché `array`, la cola `sync`,
las sesiones `array` y `APP_DEBUG=false`, de modo que las pruebas nunca usan la base,
el Redis ni el worker de desarrollo. Además `tests/TestCase.php` aborta antes de
ejecutar nada si `$_SERVER`, `$_ENV`, `getenv()` o la configuración de Laravel
apuntan a otra base. No pases `-e DB_DATABASE=...` ni edites `phpunit.xml` para
cambiar la base: la guardia lo impedirá a propósito.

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
- `POST /api/products`: solo admin. Acepta `name`, `category`, `description`,
  `price` y `available`; `tenant_id` enviado por el cliente se ignora y se
  asigna desde el contexto autenticado.

## Productos y pedidos (paso 6)

### Equivalencia de estados del caso práctico

| Estado genérico | Estado en restaurante | Motivo |
|---|---|---|
| `pendiente` | `recibido` | El pedido llegó y espera que el restaurante lo acepte. |
| `pagado` | `confirmado` (aproximación operativa) | El restaurante aceptó el pedido. El sistema no procesa pagos, así que este estado no demuestra que hubo un cobro. |
| `procesando` | `en_preparacion` | La cocina prepara los productos. |
| `enviado` | `listo` y luego `entregado` | El flujo separa que el pedido esté preparado del momento en que el cliente lo recibe. |
| `cancelado` | `cancelado` | Se conserva la condición terminal; la cancelación depende del rol y del estado actual. |

La adaptación es adecuada para un restaurante sin pago en línea: `confirmado`
significa aceptación operativa, no pago liquidado. `listo` y `entregado`
separan preparación y entrega al cliente.

Solo el admin puede modificar (`PATCH /api/products/{id}`) o eliminar
(`DELETE /api/products/{id}`) productos. En el PATCH se pueden enviar `name`,
`description`, `price` o `available`; un producto usado en un pedido no se
puede eliminar (409). Tanto admin como empleado pueden crear y consultar
pedidos y cambiar su estado.

- `POST /api/orders`: requiere `customer_name`, `customer_phone`, `payment_method`
  (`efectivo` o `transferencia`) e `items`
  (cada línea con `product_id` y `quantity`). El servidor toma el precio vigente
  y calcula el total. Productos ajenos o no disponibles producen 422.
- `GET /api/orders?status=recibido&per_page=15`: lista paginada, filtrable por
  estado.
- `GET /api/orders/{id}`: devuelve el pedido, sus líneas y el historial.
- `POST /api/orders/{id}/payment`: admin o empleado del mismo restaurante registra
  un pago simulado con `{"reference":"TRX-123"}` (la referencia es opcional).
  Repetir la confirmación no cambia el primer registro; un pedido cancelado responde 409.
- `PATCH /api/orders/{id}/status`: recibe `{"status":"confirmado"}`. El camino
  normal es `recibido`, `confirmado`, `en_preparacion`, `listo`, `entregado`.
  Solo admin puede cancelar pedidos recibidos o confirmados. Un salto inválido
  devuelve 409. El historial guarda autor, estados y fecha.

Los pedidos nuevos siempre empiezan con pago `pendiente`; los campos de estado,
fecha, referencia y tenant que el cliente agregue al cuerpo no se toman como fuente
de verdad. Una transferencia debe registrarse pagada antes de `en_preparacion`; un
pago en efectivo debe registrarse antes de `entregado`. Cancelar un pedido pagado
lo marca `reembolsado` y devuelve sus existencias en la misma transacciÃ³n.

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
  -Body (@{ name = 'Ceviche demo'; description = 'Ceviche fresco'; price = 8.50; available = $true; stock = 10 } | ConvertTo-Json)
```

Crea el pedido, lista pedidos, revisa el detalle y avanza por los estados:

```powershell
$order = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/orders `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ customer_name = 'Ana'; customer_phone = '0991234567'; payment_method = 'efectivo'; items = @(@{ product_id = $product.data.id; quantity = 2 }) } | ConvertTo-Json -Depth 5)
$orderId = $order.data.id
Invoke-RestMethod -Uri 'http://localhost:8000/api/orders?status=recibido' -Headers $headers
Invoke-RestMethod -Uri "http://localhost:8000/api/orders/$orderId" -Headers $headers
foreach ($status in @('confirmado', 'en_preparacion', 'listo')) {
  Invoke-RestMethod -Method Patch -Uri "http://localhost:8000/api/orders/$orderId/status" `
  -Headers $headers -ContentType 'application/json' -Body (@{ status = $status } | ConvertTo-Json)
}
Invoke-RestMethod -Method Post -Uri "http://localhost:8000/api/orders/$orderId/payment" `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ reference = 'EF-123' } | ConvertTo-Json)
Invoke-RestMethod -Method Patch -Uri "http://localhost:8000/api/orders/$orderId/status" `
  -Headers $headers -ContentType 'application/json' -Body (@{ status = 'entregado' } | ConvertTo-Json)
```

La prueba automatizada usa solo `pedidos_saas_test`, protegida por la
configuración de PHPUnit y el caso base de pruebas.

## Menú público (paso 7A)

Cada restaurante tiene colores almacenados en `tenants`; el seeder asigna azul
marino y fondo claro a La Perla, y naranja y fondo cálido a Don Mario. La vista
Blade compartida usa esos valores como variables CSS. El texto oscuro conserva
contraste sobre los fondos, y los botones blancos sobre ambos colores principales.

- `GET /api/public/restaurants/{slug}/menu`: devuelve nombre, colores, categorías
  y productos disponibles. Admite `category`, `search`, `page` y `per_page`.
- `POST /api/public/restaurants/{slug}/orders`: acepta nombre, teléfono e items.
  No requiere cuenta; el slug fija el restaurante. El precio y el total se
  recalculan en el servidor y la respuesta solo incluye un número de pedido
  aleatorio, no el ID interno, el total ni el teléfono. El historial registra
  `changed_by = null` para este pedido de cliente.
- `GET /{slug}`: página del menú y carrito. Un restaurante inexistente devuelve
  404. Los menús tienen límite de 60 solicitudes por minuto y la creación de
  pedidos, 8 por minuto por dirección IP.
- `GET /`: muestra los restaurantes y un enlace al acceso del personal. Cada
  menú también enlaza a esta página y al login.

Ejemplo PowerShell para consultar el menú y enviar un pedido de invitado:

```powershell
$slug = 'la-perla'
$menu = Invoke-RestMethod -Uri "http://localhost:8000/api/public/restaurants/$slug/menu"
$product = $menu.products[0]
$body = @{
  customer_name = 'Ana'
  customer_phone = '0991234567'
  payment_method = 'efectivo'
  items = @(@{ product_id = $product.id; quantity = 2 })
} | ConvertTo-Json -Depth 5
$receipt = Invoke-RestMethod -Method Post `
  -Uri "http://localhost:8000/api/public/restaurants/$slug/orders" `
  -ContentType 'application/json' -Body $body
$receipt.order_number
$track = Invoke-RestMethod -Uri "http://localhost:8000/api/public/restaurants/$slug/orders/$($receipt.order_number)"
$track.payment_status
```

Los importes del carrito son estimados para orientar al cliente; el backend
vuelve a consultar los productos del restaurante y determina el total final.

## Panel del personal (paso 7B)

Abre `http://localhost:8000/panel/login` e inicia sesion con el correo y la
contrasena de demostracion documentados arriba. El token JWT y su vencimiento
se guardan en `sessionStorage` de esa pestana. Al vencer, ser rechazado por la
API o cerrar sesion, el panel regresa al login. No se guarda un tenant en la
URL: el panel obtiene usuario, restaurante, rol y tema desde `GET /api/auth/me`.

- Admin y empleado ven pedidos. La lista permite filtrar por estado, paginar y
  se actualiza cada 15 segundos. El detalle muestra el numero aleatorio de
  confirmacion del cliente, lineas, total e historial; los pedidos de cliente
  muestran el actor como "Cliente sin cuenta".
- Los botones de estado siguen las transiciones permitidas por la API. Cancelar
  solo aparece para admin y pide confirmacion antes de enviar la solicitud.
- Solo admin ve la seccion Productos, donde puede listar, crear, editar y
  activar o pausar productos y asignar su categoria. La API conserva las
  respuestas 403 para escrituras no autorizadas.
- El panel toma los colores del restaurante autenticado. Empleado y admin
  comparten la vista; las opciones administrativas se muestran segun el rol
  devuelto por la API. Los datos se insertan como texto, no como HTML.

El frontend usa el servicio `vite` de Docker en `http://localhost:5173`; no hace
falta instalar Node en Windows. Las pruebas del panel se ejecutan con
`docker compose exec app php artisan test` y usan `pedidos_saas_test`.

El login usa un tema gris neutro hasta validar la cuenta. El menu ofrece filtros
por categoria, busqueda y el boton “Cargar mas”; los productos ya agregados
permanecen en el carrito al cambiar filtros. En pantallas grandes el carrito
queda fijo al desplazarse; en celular se abre desde el boton inferior con cantidad
y total estimado.

## Inventario y pago simulado (paso 8B-1)

`products.stock` es un entero nullable: `null` significa sin limite y `0` agotado.
Un stock finito no puede ser negativo. El panel permite fijarlo o ajustarlo como
admin; cada ajuste queda en `stock_movements`. Crear un pedido bloquea sus productos
en orden ascendente de id, agrupa lineas repetidas, valida y descuenta dentro de una
transaccion. Si falta inventario, responde 409 con producto, cantidad solicitada y
disponible, y revierte el pedido completo. Cancelar, solo por admin en los estados
iniciales, devuelve las unidades y registra el movimiento dentro de la misma
transaccion.

El menu publico solo expone `stock_status`: `agotado`, `ultimas_unidades` para un
stock de 1 a 5, o `disponible`; nunca muestra el conteo exacto. Al agregar unidades,
el navegador consulta una respuesta booleana en disponibilidad. El backend vuelve
a validar al confirmar el pedido, porque otra compra podria consumir existencias.

Al pedir se elige efectivo o transferencia. Todo pedido empieza con pago
`pendiente`; `payment_status`, `paid_at`, referencia y tenant enviados por el cliente
no cambian el estado inicial. Admin o empleado del mismo restaurante confirman el
pago mediante `POST /api/orders/{id}/payment` con una referencia opcional. Repetir
la confirmacion no altera el primer pago. Transferencia debe estar pagada antes de
`en_preparacion`; efectivo antes de `entregado`. Cancelar un pedido pagado lo marca
`reembolsado` y repone el stock de forma atomica en la misma transaccion. La migracion
clasifica pedidos anteriores como efectivo y marca pagados los ya entregados.

La respuesta publica de creacion incluye solo el numero de confirmacion, el metodo
y el estado inicial del pago; no devuelve id interno, nombre, telefono, total ni
referencia.

El seguimiento publico por el numero de confirmacion usa:

```text
GET /api/public/restaurants/{slug}/orders/{order_number}
```

Devuelve estado del pedido, metodo y estado del pago y fecha de pago. No devuelve
nombre, telefono, total ni referencia. El menu consulta este endpoint desde la
confirmacion del pedido y permite actualizar el estado manualmente.

Para probar inventario desde PowerShell, crea un producto con stock finito y
consulta su stock en la API autenticada:

```powershell
$product = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/products `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ name = 'Pizza con stock'; category = 'Pizzas'; price = 9; stock = 3 } | ConvertTo-Json)

$order = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/orders `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ customer_name = 'Ana'; customer_phone = '0991234567'; payment_method = 'transferencia'; items = @(@{ product_id = $product.data.id; quantity = 2 }) } | ConvertTo-Json -Depth 5)
$orderId = $order.data.id

Invoke-RestMethod -Method Patch -Uri "http://localhost:8000/api/orders/$orderId/status" `
  -Headers $headers -ContentType 'application/json' -Body (@{ status = 'confirmado' } | ConvertTo-Json)
Invoke-RestMethod -Method Post -Uri "http://localhost:8000/api/orders/$orderId/payment" `
  -Headers $headers -ContentType 'application/json' -Body (@{ reference = 'TRX-2026-001' } | ConvertTo-Json)
Invoke-RestMethod -Method Patch -Uri "http://localhost:8000/api/orders/$orderId/status" `
  -Headers $headers -ContentType 'application/json' -Body (@{ status = 'en_preparacion' } | ConvertTo-Json)
```

Para comprobar una cancelacion pagada y el reembolso automatico, crea otro pedido
en estado inicial, registra el pago y cancela como admin:

```powershell
$cancelOrder = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/orders `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ customer_name = 'Luis'; customer_phone = '0997654321'; payment_method = 'efectivo'; items = @(@{ product_id = $product.data.id; quantity = 1 }) } | ConvertTo-Json -Depth 5)
$cancelId = $cancelOrder.data.id
Invoke-RestMethod -Method Post -Uri "http://localhost:8000/api/orders/$cancelId/payment" `
  -Headers $headers -ContentType 'application/json' -Body (@{} | ConvertTo-Json)
Invoke-RestMethod -Method Patch -Uri "http://localhost:8000/api/orders/$cancelId/status" `
  -Headers $headers -ContentType 'application/json' -Body (@{ status = 'cancelado' } | ConvertTo-Json)
```

## Paso 8B-2: idempotencia y rutas REST en español

Las rutas en español son las principales para integraciones nuevas; las rutas
inglesas se mantienen para no romper el frontend existente. Todas reutilizan el
mismo controlador, Actions, Resources y middleware JWT + tenant. Crear/listar/ver
y actualizar estados permite admin y empleado del restaurante; cancelar requiere
admin. Un pedido ajeno responde 404.

| Operación principal en español | Ruta de compatibilidad en inglés | Uso |
|---|---|---|
| `POST /api/pedidos` | `POST /api/orders` | Crear pedido autenticado |
| `GET /api/pedidos` | `GET /api/orders` | Listar pedidos del tenant |
| `GET /api/pedidos/{pedido}` | `GET /api/orders/{order}` | Ver pedido |
| `PUT /api/pedidos/{pedido}/estado` | `PATCH /api/orders/{order}/status` | Cambiar estado; en español recibe `estado` |
| `POST /api/pedidos/{pedido}/pago` | `POST /api/orders/{order}/payment` | Registrar pago, repetible sin cambiar el primer registro |

Los dos POST aceptan el encabezado opcional `Idempotency-Key`. Con la misma
clave (8–128 caracteres) dentro del mismo tenant y ruta lógica y el mismo payload
normalizado, el servidor devuelve el código y cuerpo guardados, añade
`Idempotent-Replayed: true` y no vuelve a crear el pedido ni a descontar stock.
También se emite `Idempotent-Replay: true` por compatibilidad. La misma clave con
otro contenido responde 422. Errores de validación o de stock no consumen la
clave. El índice único de PostgreSQL es `(tenant_id, route, key)`; la inserción y
la respuesta exitosa se guardan en una transacción. Las claves vencen a las 24
horas. La poda usa Eloquent `Prunable`; el comando manual es:

```powershell
docker compose exec -T app php artisan idempotency:prune
```

La tarea diaria está registrada en el scheduler de Laravel. El contenedor actual
no ejecuta un proceso de scheduler, por lo que para automatizarla hay que correr
`php artisan schedule:work` o configurar cron que invoque `schedule:run` cada minuto.

Ejemplo de replay autenticado desde PowerShell (usa un producto existente):

```powershell
$idempotencyKey = [guid]::NewGuid().ToString()
$orderHeaders = $headers.Clone()
$orderHeaders['Idempotency-Key'] = $idempotencyKey
$orderBody = @{
  customer_name = 'Ana'
  customer_phone = '0991234567'
  payment_method = 'efectivo'
  items = @(@{ product_id = 1; quantity = 1 })
} | ConvertTo-Json -Depth 5
$first = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/orders `
  -Headers $orderHeaders -ContentType 'application/json' -Body $orderBody
$replay = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/orders `
  -Headers $orderHeaders -ContentType 'application/json' -Body $orderBody
```

La segunda llamada devuelve el mismo pedido y no descuenta stock otra vez.

La normalización combina líneas repetidas del mismo producto y las ordena. El
canal público y el autenticado tienen ámbitos separados para evitar que un
replay público reciba una respuesta privada. Los alias español e inglés del
pedido autenticado comparten el mismo ámbito. El menú genera un UUID por intento,
conserva esa clave si falla la red, desactiva el botón mientras envía y la
descarta tras recibir éxito.

`PUT /api/pedidos/{pedido}/estado` recibe `{"estado":"confirmado"}`; el alias
inglés `PATCH /api/orders/{order}/status` recibe `{"status":"confirmado"}`.
Repetir el estado actual devuelve 200 sin añadir historial, restituir stock ni
reembolsar otra vez. La transición bloquea la fila del pedido. Un salto inválido devuelve
409; cancelar sigue siendo exclusivo del admin. Equivalencia del caso: `pendiente`
→ `recibido`, `pagado` → `confirmado` (aceptación operativa, el pago se confirma
aparte), `procesando` → `en_preparacion`, `enviado` → `listo` y después
`entregado`, `cancelado` → `cancelado`. Transferencia requiere pago antes de
preparar; efectivo antes de entregar. Cancelar repone el stock una vez y marca
reembolsado un pago que ya estaba pagado.

Ejemplo PowerShell para enviar el mismo pedido dos veces con la misma clave y
cambiar su estado por el endpoint español:

```powershell
$key = [guid]::NewGuid().ToString()
$headers['Idempotency-Key'] = $key
$body = @{ customer_name = 'Ana'; customer_phone = '0991234567'; payment_method = 'efectivo'; items = @(@{ product_id = 1; quantity = 1 }) } | ConvertTo-Json -Depth 5
$first = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/pedidos -Headers $headers -ContentType 'application/json' -Body $body
$replay = Invoke-RestMethod -Method Post -Uri http://localhost:8000/api/pedidos -Headers $headers -ContentType 'application/json' -Body $body
$id = $first.data.id
Invoke-RestMethod -Method Put -Uri "http://localhost:8000/api/pedidos/$id/estado" -Headers $headers -ContentType 'application/json' -Body (@{ estado = 'confirmado' } | ConvertTo-Json)
```

## Imagenes, notificaciones y colas (paso 8C)

El panel permite al admin subir o quitar una imagen de cada producto. Se aceptan
JPG, JPEG, PNG y WEBP de hasta 2 MB y dimensiones maximas de 4096 x 4096. Los
archivos reciben un nombre aleatorio y se guardan en
`storage/app/public/products/{tenant_id}/`; `storage:link` se ejecuta durante
el arranque del contenedor. Sin imagen personalizada, el menu busca una imagen
en `public/images/restaurants` normalizando tildes, `ñ`, mayusculas y espacios.
Los archivos existentes se conservan; no se renombran automaticamente.

En Railway, monta un volumen persistente en
`/var/www/html/storage/app/public` (o en la ruta equivalente de la aplicacion).
Sin ese volumen las imagenes subidas se pierden al recrear o desplegar el
servicio. Si el servicio de cola tambien necesita compartir archivos con el
servicio web, ambos deben usar almacenamiento compartido.

La cola usa PostgreSQL mediante `QUEUE_CONNECTION=database`; no requiere Redis.
En desarrollo, inicia el worker con:

```powershell
docker compose up -d queue
# Alternativa dentro del contenedor app:
docker compose exec -T app php artisan queue:work --tries=3 --max-time=3600
```

En Railway configura un segundo servicio desde el mismo repositorio, con las
mismas variables de entorno y el comando
`php artisan queue:work --tries=3 --max-time=3600`. La aplicacion usa
`MAIL_MAILER=log` por defecto: no envia correo SMTP real; los mensajes se
escriben en `storage/logs/laravel.log`. Configura un mailer real solo cuando
quieras enviar correos a clientes.

Los pedidos aceptan `customer_email` opcional. Sin correo se conserva un evento
con estado `omitida`; con correo se registran intentos y resultado en
`order_notifications`. Las tareas se despachan tras confirmar la transaccion,
incluidas creacion, primer pago, transiciones efectivas y cancelacion. El panel
muestra el historial y permite abrir el comprobante. `GET
/api/pedidos/{id}/notificaciones` y `GET /api/pedidos/{id}/comprobante` requieren
JWT y pertenecen al tenant autenticado. El comprobante se genera como HTML
imprimible; no se instalo ni se genero un PDF.

El scheduler registra la poda diaria de jobs fallidos antiguos. Para ejecutarlo
en un entorno sin scheduler administrado, configura cron para invocar
`php artisan schedule:run` cada minuto.
