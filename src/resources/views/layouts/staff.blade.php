<!doctype html>
<html lang="es" style="--brand: {{ $colors['primary'] }}; --page: {{ $colors['background'] }}; --surface: {{ $colors['surface'] }}; --ink: {{ $colors['text'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="{{ $colors['primary'] }}">
    <title>@yield('title', 'Panel del restaurante')</title>
    @vite(['resources/css/app.css', 'resources/js/panel.js'])
</head>
<body class="min-h-screen bg-[var(--page)] text-[var(--ink)] antialiased">
    @yield('content')
</body>
</html>
