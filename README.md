# Pedidos SaaS

Backend API-first para pedidos en línea de restaurantes, desarrollado con Laravel.

## Entorno local

Requiere Docker Desktop con Docker Compose. Ejecuta `docker compose up --build`
y luego `docker compose exec app php artisan migrate --force`.
La API queda disponible en `http://localhost:8000/api/estado` y PostgreSQL en
el puerto `5433` del host.
