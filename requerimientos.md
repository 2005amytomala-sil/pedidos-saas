# Requerimientos por pasos

## Paso 2: entorno base

- [x] Crear `docker-compose.yml` con PHP 8.4, PostgreSQL 16, volúmenes, puertos y healthcheck. (Sustituido por `compose.yaml` + `compose.dev.yaml`; `docker-compose.yml` se retiró en el cierre, ver `docs/informe/06-cierre.md`.)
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

## Paso 7B: login y panel del personal

- [x] Crear login JWT en /panel/login; guardar el token en sessionStorage, atender vencimiento y permitir logout.
- [x] Cargar identidad, restaurante y colores desde /api/auth/me; no seleccionar tenant desde la URL.
- [x] Crear lista de pedidos con filtro, paginacion, refresco cada 15 segundos, numero publico, detalle e historial.
- [x] Mostrar solo transiciones validas y limitar cancelacion a admin con confirmacion.
- [x] Crear herramientas de productos para admin; mantener respuestas 403 de API para empleado.
- [x] Mostrar los datos con x-text, estados de carga/error/vacio y diseno responsive.
- [x] Verificar con pedidos_saas_test, compilar Vite y actualizar README.

## Paso 8A: instalación, errores seguros y menú de consulta del personal

- [x] `APP_DEBUG=false` en `.env.example` y `.env`; pruebas 403, 404 y 422 sin datos internos.
- [ ] Instalación limpia documentada; la ejecución completa en copia temporal no quedó verificada de extremo a extremo.
- [x] Equivalencia de estados documentada, incluida la aclaración de que `confirmado` no prueba un pago.
- [ ] Menú valida JWT con `/api/auth/me`; mismo tenant ve consulta y regreso al panel sin carrito ni formulario. Implementado y compilado; falta verificarlo en navegador.
- [x] Suite completa y build Vite aprobados.

## Correcciones y mejoras visuales del frontend

- [x] Definir color neutro para el login y mantener visible el formulario mientras se valida la sesion.
- [x] Evitar inicializacion Alpine duplicada; agregar portada de restaurantes y enlaces entre menu, login y panel.
- [x] Agregar categoria a productos con migracion, seeder, validacion y edicion desde el panel.
- [x] Filtrar y buscar productos en la API publica con paginacion; preservar el carrito al filtrar o cargar mas.
- [x] Fijar carrito en escritorio y ofrecer boton flotante con total y cantidad en celular.
- [x] Revisar estados, navegacion responsive, pruebas de base separada y compilacion Vite.

## Paso 8B-1: inventario y pago simulado

- [x] Migracion versionada: stock nullable/no negativo, movimientos con claves compuestas por tenant y pago con backfill. Rollback/reaplicacion y backfill de entregado/recibido verificados en pedidos_saas_test.
- [x] Creacion autenticada y publica: productos bloqueados por id, lineas repetidas agrupadas, descuento atomico, 409 sin pedido parcial y auditoria de venta.
- [x] Cancelacion admin: reposicion una sola vez, movimiento de cancelacion y reembolso atomico cuando ya estaba pagado.
- [x] Admin crea/ajusta stock con historial; empleado recibe 403 al intentar modificarlo.
- [x] Metodo de pago obligatorio, pendiente inicial, confirmacion repetible sin cambios, 409 en cancelados y reglas de transferencia/efectivo.
- [x] Panel/menu implementados para stock y pago; API no entrega conteo exacto salvo 409 de compra insuficiente, seguimiento publico no incluye datos privados. Vite compila.
- [x] Seeder ejecutado dos veces en pedidos_saas_test; conteos iguales: 2 tenants, 8 productos, 2 pedidos y 4 movimientos.
- [x] Suite completa y build Vite aprobados. La concurrencia simultanea no se ejecutó; se implementaron bloqueos de filas por id ascendente.
- [ ] Verificacion visual en navegador pendiente; pruebas feature cubren el HTML/API y Vite compila.

## Paso 8B-2: idempotencia y rutas REST en español

- [x] Clave opcional validada entre 8 y 128 caracteres; persistencia de ruta, hash, respuesta, pedido y vencimiento de 24 horas con índice único `(tenant_id, route, key)`.
- [x] POST público y autenticado: replay de la misma respuesta sin crear pedido ni descontar stock; payload diferente da 422; errores de validación/stock no guardan clave.
- [x] Pruebas de tenant independiente, dos claves diferentes, alias español/inglés y limpieza con `Prunable`, ejecutadas por la suite sobre `pedidos_saas_test`.
- [x] Limpieza manual mediante `idempotency:prune`; la entrada diaria del scheduler está definida, pero el contenedor no ejecuta un proceso scheduler automáticamente.
- [x] El menú reutiliza la clave tras error de red, la renueva tras éxito y desactiva el envío mientras espera; el comportamiento ya estaba implementado.
- [x] `apiResource` en español para crear/listar/detallar; rutas `PUT .../estado` (`estado`) y `POST .../pago`, con middleware y Actions compartidos. Las rutas en inglés se conservan.
- [x] Estado repetido: 200 sin duplicar historial; aislamiento 404, salto inválido 409 y pago repetible comprobados en pruebas.
- [x] README documenta tabla de equivalencias, semántica, ejemplos PowerShell y compatibilidad.
- [x] Suite completa: 55 pruebas y 388 aserciones; Vite build aprobado.
- [ ] Concurrencia real de POST simultáneos no ejecutada en esta verificación; el índice único PostgreSQL y el manejo de conflicto están implementados, y el cambio de estado bloquea la fila.
- [ ] Migración no aplicada a `pedidos_saas`; la migración se aplicó al ejecutar la suite contra `pedidos_saas_test`.

## Paso 8C: imagenes de productos, jobs y notificaciones

- [x] Resolucion por nombre normalizado: tildes, `ñ`, mayusculas, espacios y
  extensiones admitidas; fallback entre imagen subida, convencional y `null`.
- [x] Subida admin validada (JPG/JPEG/PNG/WEBP, 2 MB y dimensiones razonables),
  nombres generados, aislamiento por tenant, vista previa, reemplazo y retirada.
- [x] Cola database, tablas existentes de Laravel, servicio Docker `queue`,
  `storage:link` al arrancar y documentacion para volumen persistente en Railway
  y worker separado. (Sustituido en el endurecimiento con Docker: la cola y la caché
  van ahora en Redis, el servicio se llama `worker`, hay un servicio `scheduler` y
  `storage/` vive en el volumen nombrado `app_storage`; no hay despliegue en Railway.
  Ver `README.md` y `docs/informe/06-cierre.md`.)
- [x] Correo opcional del cliente, historial idempotente y eventos de creacion,
  primer pago, cambio efectivo de estado y cancelacion.
- [x] Jobs con after-commit, reintentos, backoff, contexto tenant aislado, correo
  por mailer `log` y comprobante HTML imprimible (sin PDF).
- [x] Endpoint autenticado de notificaciones, historial en el panel y acceso
  autenticado al comprobante; el seguimiento publico no muestra correo.
- [x] Pruebas focalizadas de imagen, permisos, tenant, idempotencia, stock,
  eventos, reintentos, cola sync y comprobante.
- [ ] Recorrido HTTP completo con worker y migraciones aditivas en la base de
  desarrollo pendiente de la verificacion final.
