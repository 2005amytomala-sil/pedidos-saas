<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Restaurantes | Pedidos SaaS</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 antialiased">
    <header class="border-b border-slate-200 bg-white">
        <div class="mx-auto flex max-w-6xl items-center justify-between gap-4 px-4 py-4 sm:px-6">
            <a href="/" class="text-lg font-black tracking-tight">Pedidos SaaS</a>
            <a href="/panel/login" class="rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm font-bold transition hover:bg-slate-50 sm:px-4">Acceso del personal</a>
        </div>
    </header>

    <main class="mx-auto max-w-6xl px-4 py-10 sm:px-6 sm:py-16">
        <div class="mx-auto mb-8 max-w-2xl text-center">
            <p class="text-sm font-bold uppercase tracking-[0.18em] text-slate-500">Comida de tus restaurantes favoritos</p>
            <h1 class="mt-2 text-3xl font-black tracking-tight sm:text-5xl">¿Qué se te antoja hoy?</h1>
            <p class="mt-3 text-base leading-7 text-slate-600">Elige un restaurante para ver su menú y hacer un pedido.</p>
        </div>

        @if ($restaurants->isEmpty())
            <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center">
                <p class="font-bold">No hay restaurantes disponibles todavía.</p>
            </div>
        @else
            <div class="flex flex-wrap justify-center gap-4">
                @foreach ($restaurants as $restaurant)
                    <a href="/{{ $restaurant->slug }}" class="group w-full max-w-sm overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm transition hover:-translate-y-1 hover:shadow-lg sm:w-[calc(50%-0.5rem)] lg:w-[calc(33.333%-0.75rem)]" style="--brand: {{ $themes[$restaurant->slug]['primary'] }}">
                        <div class="relative h-52 overflow-hidden">
                            <img src="/images/restaurants/{{ $restaurant->slug }}.jpg" alt="Platillos de {{ $restaurant->name }}" class="size-full object-cover transition duration-500 group-hover:scale-105" loading="lazy">
                            <div class="absolute inset-0 bg-gradient-to-t from-slate-950/75 via-slate-950/10 to-transparent"></div>
                            <span class="absolute bottom-4 left-5 text-2xl font-black text-white drop-shadow">{{ $restaurant->name }}</span>
                        </div>
                        <div class="flex items-center justify-between gap-3 p-5">
                            <span class="text-sm font-medium text-slate-600">Ver menú y pedir</span>
                            <span class="grid size-10 place-items-center rounded-full text-lg font-bold text-white transition group-hover:translate-x-1" style="background-color: var(--brand)" aria-hidden="true">→</span>
                        </div>
                    </a>
                @endforeach
            </div>
        @endif
    </main>
</body>
</html>
