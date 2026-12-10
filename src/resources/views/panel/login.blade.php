@extends('layouts.staff')

@section('title', 'Acceso del personal')

@section('content')
<main x-data="staffLogin()" class="grid min-h-screen lg:grid-cols-2">
    <section class="relative hidden flex-col justify-between overflow-hidden p-10 text-white lg:flex" style="background-color: var(--brand)">
        <div class="flex flex-col items-start gap-3">
            <a href="/" class="text-lg font-black tracking-wide">PEDIDOS SAAS</a>
            <a href="/" class="text-sm font-bold text-white/90 underline-offset-4 hover:text-white hover:underline">← Volver a restaurantes</a>
        </div>
        <div class="relative z-10 max-w-lg">
            <p class="mb-3 text-sm font-bold uppercase tracking-[0.2em] text-white/80">Portal del restaurante</p>
            <h1 class="text-5xl font-black leading-tight">Tu equipo, tus pedidos, en un solo lugar.</h1>
            <p class="mt-5 max-w-md text-lg leading-8 text-blue-100">Ingresa para revisar pedidos y mantener tu menú al día.</p>
        </div>
        <p class="text-sm text-white/80">Acceso reservado al personal del restaurante.</p>
        <div class="pointer-events-none absolute -bottom-28 -right-24 size-96 rounded-full border-[48px] border-white/5"></div>
    </section>

    <section class="flex items-center justify-center px-5 py-12 sm:px-10">
        <div class="w-full max-w-md">
            <nav class="mb-8 flex flex-wrap gap-x-5 gap-y-2 lg:hidden" aria-label="Volver">
                <a href="/" class="inline-flex items-center gap-2 text-sm font-bold text-slate-600 hover:text-slate-900">← Volver a restaurantes</a>
            </nav>
            <div class="mb-8">
                <p class="text-sm font-bold uppercase tracking-[0.18em]" style="color: var(--brand)">Bienvenido</p>
                <h2 class="mt-2 text-3xl font-black tracking-tight">Inicia sesión</h2>
                <p class="mt-2 text-slate-600">Usa el correo de tu cuenta del restaurante.</p>
            </div>

            <div x-show="checking" x-cloak class="mb-5 rounded-xl bg-white p-4 text-sm text-slate-600" role="status">Comprobando tu sesión…</div>
            <div x-show="error" x-cloak class="mb-5 rounded-xl border border-red-200 bg-red-50 p-4 text-sm font-medium text-red-900" role="alert" x-text="error"></div>

            <form @submit.prevent="login()" class="space-y-5">
                <label for="email" class="block text-sm font-bold">Correo electrónico
                    <input id="email" x-model.trim="email" type="email" name="email" autocomplete="username" required class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-4 py-3.5 text-base font-normal outline-none transition placeholder:text-slate-400 focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15" placeholder="nombre@restaurante.com">
                </label>
                <label for="password" class="block text-sm font-bold">Contraseña
                    <input id="password" x-model="password" type="password" name="password" autocomplete="current-password" required class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-4 py-3.5 text-base font-normal outline-none transition placeholder:text-slate-400 focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15" placeholder="Tu contraseña">
                </label>
                <button type="submit" :disabled="loading" class="flex w-full items-center justify-center gap-2 rounded-xl px-5 py-3.5 font-bold text-white transition hover:brightness-110 disabled:cursor-wait disabled:opacity-60" style="background-color: var(--brand)">
                    <span x-show="loading" class="size-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                    <span x-text="loading ? 'Ingresando…' : 'Iniciar sesión'"></span>
                </button>
            </form>
            <p class="mt-7 text-center text-xs text-slate-500">El acceso se mantiene solo en esta pestaña y se cierra al vencer el token.</p>
        </div>
    </section>
</main>
@endsection
