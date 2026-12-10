<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Comprobante {{ $order->public_number }}</title>
    <style>
        body{font-family:Arial,sans-serif;color:#172033;max-width:720px;margin:32px auto;padding:24px}
        h1{color:#0B2A4A}.muted{color:#64748b}table{width:100%;border-collapse:collapse;margin:24px 0}
        th,td{text-align:left;padding:10px;border-bottom:1px solid #e2e8f0}.right{text-align:right}
        .total{font-size:1.25rem;font-weight:700;text-align:right}.print{margin-top:24px;padding:10px 16px}
        @media print{.print{display:none}body{margin:0;padding:0}}
    </style>
</head>
<body>
    <h1>{{ $order->tenant->name }}</h1>
    <p class="muted">Comprobante de pedido</p>
    <p><strong>Número:</strong> {{ $order->public_number }}</p>
    <p><strong>Estado:</strong> {{ $order->status->value }}</p>
    <p><strong>Pago:</strong> {{ $order->payment_method->value }} / {{ $order->payment_status->value }}</p>
    <table>
        <thead><tr><th>Producto</th><th>Cantidad</th><th>Precio</th><th class="right">Subtotal</th></tr></thead>
        <tbody>
            @foreach ($order->items as $item)
                <tr>
                    <td>{{ $item->product?->name }}</td><td>{{ $item->quantity }}</td>
                    <td>${{ $item->unit_price }}</td><td class="right">${{ number_format((float) $item->unit_price * $item->quantity, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <p class="total">Total: ${{ $order->total }}</p>
    <p class="muted">Este documento es un comprobante HTML imprimible. No es un comprobante tributario.</p>
    <button class="print" onclick="window.print()">Imprimir / Guardar como PDF</button>
</body>
</html>
