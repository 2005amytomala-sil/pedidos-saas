<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0B2A4A">
    <title>@yield('title', 'Panel del restaurante')</title>
    <style>
        :root { --brand: #475569; --page: #F1F5F9; --surface: #FFFFFF; --ink: #0F172A; }
    </style>
    @vite(['resources/css/app.css', 'resources/js/panel.js'])
</head>
<body class="min-h-screen bg-[var(--page)] text-[var(--ink)] antialiased">
    @yield('content')
</body>
</html>
