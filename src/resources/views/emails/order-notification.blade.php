<!doctype html>
<html lang="es">
<head><meta charset="utf-8"><title>Actualización de pedido</title></head>
<body style="font-family:Arial,sans-serif;color:#172033;max-width:640px;margin:24px auto;padding:24px">
    <h1 style="color:#0B2A4A">{{ $restaurantName }}</h1>
    <p>Tu pedido <strong>{{ $orderNumber }}</strong> tiene una actualización.</p>
    <p>Evento: <strong>{{ str_replace('_', ' ', $event) }}</strong></p>
    <p>Estado: <strong>{{ str_replace('_', ' ', $destination) }}</strong></p>
    <ul>
        @foreach ($items as $item)
            <li>{{ $item['quantity'] }} × {{ $item['name'] }} — ${{ $item['unit_price'] }}</li>
        @endforeach
    </ul>
    <p>Total: <strong>${{ $total }}</strong></p>
    <p>Pago: {{ $paymentStatus }}</p>
</body>
</html>
