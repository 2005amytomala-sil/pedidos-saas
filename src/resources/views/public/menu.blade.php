<!doctype html>
<html lang="es" style="--brand: {{ $colors['primary'] }}; --page: {{ $colors['background'] }}; --surface: {{ $colors['surface'] }}; --ink: {{ $colors['text'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="{{ $colors['primary'] }}">
    <title>{{ $restaurantName }} | Menú y pedidos</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-[var(--page)] text-[var(--ink)] antialiased">
    <div x-data="publicRestaurantMenu($el.dataset.restaurantSlug)" data-restaurant-slug="{{ $slug }}">
        <header class="border-b border-black/5 bg-[var(--surface)]">
            <div class="mx-auto flex max-w-6xl flex-col gap-3 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                <a href="/" class="flex items-center gap-3" aria-label="Ir al inicio">
                    <span class="grid size-11 place-items-center rounded-2xl text-lg font-black text-white" style="background-color: var(--brand)" aria-hidden="true">{{ substr($restaurantName, 0, 1) }}</span>
                    <span>
                        <span class="block text-lg font-bold leading-tight">{{ $restaurantName }}</span>
                        <span class="text-xs font-medium text-slate-500">Menú y pedidos en línea</span>
                    </span>
                </a>
                <nav x-cloak x-show="staffModeChecked" class="flex items-center justify-between gap-3 text-xs font-bold sm:gap-5 sm:text-sm" aria-label="Navegación">
                    <a x-show="staffMode" href="/panel" class="rounded-lg px-3 py-2 text-white" style="background-color: var(--brand)">Volver al panel</a>
                    <div x-show="!staffMode" class="flex items-center justify-between gap-3 sm:gap-5">
                        <a href="/" class="text-slate-600 hover:text-slate-900">Restaurantes</a>
                        <a href="/panel/login?restaurant={{ urlencode($slug) }}" class="rounded-lg px-3 py-2 text-white" style="background-color: var(--brand)">Acceso del personal</a>
                    </div>
                </nav>
            </div>
        </header>

        <main class="mx-auto max-w-6xl px-4 pb-28 pt-8 sm:px-6 sm:pt-12 lg:pb-12">
            <section class="mb-8 max-w-2xl sm:mb-10">
                <p class="mb-2 text-sm font-bold uppercase tracking-[0.18em]" style="color: var(--brand)">Hecho para disfrutar</p>
                <h1 class="text-3xl font-black tracking-tight sm:text-5xl" x-text="staffMode ? 'Menú de consulta' : 'Pide tus favoritos'"></h1>
                <p class="mt-3 text-base leading-7 text-slate-600 sm:text-lg" x-text="staffMode ? 'Consulta los productos disponibles.' : 'Elige lo que te gusta, revisa tu carrito y envía tu pedido.'"></p>
            </section>

            <div x-show="loading" class="mb-6 flex items-center gap-3 rounded-2xl bg-[var(--surface)] p-5 text-sm font-medium shadow-sm" role="status">
                <span class="size-5 animate-spin rounded-full border-2 border-slate-200 border-t-[var(--brand)]"></span>
                Cargando el menú…
            </div>
            <div x-show="error" x-cloak class="mb-6 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm font-medium text-red-900" role="alert">
                <p x-text="error"></p>
                <button type="button" x-show="!products.length" @click="loadMenu()" class="mt-3 font-bold underline underline-offset-4">Volver a intentar</button>
            </div>

            <template x-if="receipt">
                <section class="mx-auto max-w-xl rounded-3xl bg-[var(--surface)] p-7 text-center shadow-lg shadow-slate-900/5 sm:p-10" aria-live="polite">
                    <span class="mx-auto mb-5 grid size-16 place-items-center rounded-full bg-emerald-100 text-3xl text-emerald-800" aria-hidden="true">✓</span>
                    <p class="text-sm font-bold uppercase tracking-widest text-emerald-800">Pedido recibido</p>
                    <h2 class="mt-2 text-3xl font-black">¡Gracias!</h2>
                    <p class="mt-3 text-slate-600">Tu número de pedido es</p>
                    <p class="mt-2 text-2xl font-black tracking-widest" style="color: var(--brand)" x-text="receipt"></p>
                    <p class="mt-4 font-semibold" x-text="`Método: ${receiptPaymentMethod === 'transferencia' ? 'Transferencia' : 'Efectivo'}`"></p>
                    <p class="mt-1 text-sm text-slate-600" x-text="`Estado del pago: ${receiptPaymentStatus === 'pagado' ? 'Pagado' : receiptPaymentStatus === 'reembolsado' ? 'Reembolsado' : 'Pendiente'}`"></p>
                    <p x-show="trackingError" class="mt-2 text-sm text-amber-800" x-text="trackingError"></p>
                    <button type="button" @click="refreshPaymentStatus()" :disabled="trackingLoading" class="mt-3 text-sm font-bold underline underline-offset-4 disabled:opacity-60" style="color: var(--brand)" x-text="trackingLoading ? 'Consultando…' : 'Actualizar estado del pago'"></button>
                    <button type="button" @click="startAnotherOrder()" class="mt-7 w-full rounded-xl px-5 py-3 font-bold text-white transition hover:brightness-110 sm:w-auto" style="background-color: var(--brand)">Hacer otro pedido</button>
                </section>
            </template>

            <div x-show="!receipt" class="grid gap-8 lg:items-start" :class="staffMode ? 'lg:grid-cols-1' : 'lg:grid-cols-[minmax(0,1fr)_360px]'">
                <section aria-labelledby="menu-title">
                    <div class="mb-4 flex items-end justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-slate-500">Preparado con cariño</p>
                            <h2 id="menu-title" class="text-2xl font-extrabold">Nuestro menú</h2>
                        </div>
                        <span class="text-sm text-slate-500" x-show="products.length" x-text="`${products.length} opciones`"></span>
                    </div>

                    <div class="mb-5 grid gap-3 sm:grid-cols-[minmax(0,1fr)_14rem]">
                        <label class="sr-only" for="menu-search">Buscar productos</label>
                        <input id="menu-search" x-model="searchTerm" @input.debounce.300ms="refreshMenu()" type="search" class="w-full rounded-xl border border-slate-300 bg-[var(--surface)] px-4 py-3 text-sm outline-none focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15" placeholder="Buscar en el menú">
                        <label class="sr-only" for="menu-category">Filtrar por categoría</label>
                        <select id="menu-category" x-model="categoryFilter" @change="refreshMenu()" class="w-full rounded-xl border border-slate-300 bg-[var(--surface)] px-4 py-3 text-sm font-semibold outline-none focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15">
                            <option value="">Todas las categorías</option>
                            <template x-for="category in categories" :key="category">
                                <option :value="category" x-text="category"></option>
                            </template>
                        </select>
                    </div>

                    <div x-show="!loading && !error && products.length === 0" class="rounded-2xl border border-dashed border-slate-300 bg-[var(--surface)] p-8 text-center">
                        <p class="font-bold" x-text="searchTerm || categoryFilter ? 'No encontramos productos con esos filtros.' : 'El menú estará disponible pronto.'"></p>
                        <p class="mt-1 text-sm text-slate-500">Prueba otra categoría o vuelve a visitarnos pronto.</p>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <template x-for="product in products" :key="product.id">
                            <article class="flex min-h-48 flex-col rounded-2xl bg-[var(--surface)] p-5 shadow-sm ring-1 ring-black/5 transition hover:-translate-y-0.5 hover:shadow-md">
                                <div class="mb-4 aspect-[4/3] overflow-hidden rounded-xl bg-[var(--page)]">
                                    <img x-show="product.image_url" :src="product.image_url" :alt="product.name" loading="lazy" @@error="product.image_url = null" class="size-full object-cover">
                                    <span x-show="!product.image_url" class="grid size-full place-items-center text-4xl" aria-hidden="true">🍽</span>
                                </div>
                                <div class="mb-4 flex items-start justify-between gap-3">
                                    <div class="flex flex-wrap justify-end gap-2">
                                        <span class="rounded-full bg-[var(--page)] px-2.5 py-1 text-xs font-bold" style="color: var(--brand)" x-text="product.category"></span>
                                        <span class="rounded-full px-3 py-1 text-sm font-extrabold" style="background-color: var(--page); color: var(--brand)" x-text="money(Number(product.price))"></span>
                                        <span x-show="product.stock_status === 'agotado'" class="rounded-full bg-red-100 px-2.5 py-1 text-xs font-bold text-red-800">Agotado</span>
                                        <span x-show="product.stock_status === 'ultimas_unidades'" class="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-bold text-amber-900">Últimas unidades</span>
                                    </div>
                                </div>
                                <h3 class="text-lg font-bold leading-snug" x-text="product.name"></h3>
                                <p class="mt-1 flex-1 text-sm leading-6 text-slate-600" x-text="product.description || 'Una opción deliciosa preparada al momento.'"></p>
                                <div class="mt-4 flex items-center justify-between border-t border-slate-100 pt-3">
                                    <span x-show="staffMode" class="text-sm font-semibold text-slate-500">Solo consulta</span>
                                    <template x-if="!staffMode">
                                        <div class="flex w-full items-center justify-between">
                                            <span class="text-sm font-semibold text-slate-600" x-show="quantity(product.id) > 0" x-text="`En carrito: ${quantity(product.id)}`"></span>
                                            <span x-show="quantity(product.id) === 0 && product.stock_status !== 'agotado'" class="text-sm text-slate-400">Disponible</span>
                                            <button type="button" @click="changeQuantity(product.id, 1)" :disabled="checkingStock[product.id] || product.stock_status === 'agotado'" class="ml-auto rounded-lg px-4 py-2 text-sm font-bold text-white transition hover:brightness-110 focus:outline-none focus:ring-2 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-70" :style="product.stock_status === 'agotado' ? 'background-color: #64748b' : 'background-color: var(--brand)'" :aria-label="product.stock_status === 'agotado' ? `${product.name} agotado` : `Agregar ${product.name} al carrito`" x-text="product.stock_status === 'agotado' ? 'Agotado' : checkingStock[product.id] ? 'Comprobando…' : 'Agregar +'"></button>
                                        </div>
                                    </template>
                                </div>
                                <p x-show="!staffMode && stockErrors[product.id]" x-cloak class="mt-2 text-right text-sm font-semibold text-red-700" role="alert" x-text="stockErrors[product.id]"></p>
                            </article>
                        </template>
                    </div>
                    <div x-show="hasMore && !loading" class="mt-5 text-center">
                        <button type="button" @click="loadMenu({ append: true })" :disabled="loadingMore" class="rounded-xl border border-slate-300 bg-[var(--surface)] px-5 py-3 text-sm font-bold transition hover:border-[var(--brand)] disabled:opacity-60">
                            <span x-text="loadingMore ? 'Cargando…' : 'Cargar más productos'"></span>
                        </button>
                    </div>
                </section>

                <template x-if="!staffMode">
                <div>
                <div x-show="cartOpen && !isDesktop" x-cloak @click="cartOpen = false" class="fixed inset-0 z-40 bg-slate-950/45 lg:hidden" aria-hidden="true"></div>
                <aside x-show="cartOpen || isDesktop" x-cloak class="fixed inset-x-0 bottom-0 z-50 max-h-[88vh] overflow-y-auto rounded-t-3xl bg-[var(--surface)] p-5 shadow-2xl ring-1 ring-black/5 sm:p-6 lg:sticky lg:inset-x-auto lg:bottom-auto lg:top-6 lg:max-h-[calc(100vh-3rem)] lg:rounded-3xl lg:shadow-md" aria-labelledby="cart-title">
                    <div class="flex items-center justify-between">
                        <h2 id="cart-title" class="text-xl font-extrabold">Tu carrito</h2>
                        <div class="flex items-center gap-3">
                            <span class="rounded-full px-2.5 py-1 text-xs font-bold text-white" style="background-color: var(--brand)" x-text="cartCount"></span>
                            <button type="button" @click="cartOpen = false" class="grid size-9 place-items-center rounded-lg bg-slate-100 font-bold lg:hidden" aria-label="Cerrar carrito">×</button>
                        </div>
                    </div>

                    <div x-show="cartItems.length === 0" class="my-6 rounded-2xl bg-[var(--page)] px-4 py-6 text-center">
                        <span class="text-3xl" aria-hidden="true">🛍</span>
                        <p class="mt-2 font-bold">Tu carrito está vacío</p>
                        <p class="mt-1 text-sm text-slate-600">Agrega algo rico del menú.</p>
                    </div>

                    <ul x-show="cartItems.length > 0" class="my-5 divide-y divide-slate-100">
                        <template x-for="item in cartItems" :key="item.id">
                            <li class="flex items-center justify-between gap-3 py-3">
                                <div class="min-w-0">
                                    <p class="truncate font-bold" x-text="item.name"></p>
                                    <p class="text-sm text-slate-500" x-text="`${money(Number(item.price))} c/u`"></p>
                                </div>
                                <div class="flex shrink-0 items-center gap-2">
                                    <button type="button" @click="changeQuantity(item.id, -1)" class="grid size-8 place-items-center rounded-lg bg-[var(--page)] font-bold" :aria-label="`Quitar una unidad de ${item.name}`">−</button>
                                    <span class="w-5 text-center text-sm font-bold" x-text="item.quantity"></span>
                                    <button type="button" @click="changeQuantity(item.id, 1)" class="grid size-8 place-items-center rounded-lg bg-[var(--page)] font-bold" :aria-label="`Agregar una unidad de ${item.name}`">+</button>
                                </div>
                            </li>
                        </template>
                    </ul>

                    <div class="flex items-center justify-between border-t border-slate-200 py-4">
                        <span class="font-semibold">Total estimado</span>
                        <span class="text-xl font-black" style="color: var(--brand)" x-text="money(estimatedTotal)"></span>
                    </div>
                    <p class="mb-4 text-xs leading-5 text-slate-500">El total final se confirma al recibir el pedido.</p>

                    <fieldset class="mb-4 space-y-2">
                        <legend class="mb-2 text-sm font-bold">Método de pago</legend>
                        <label class="flex items-center gap-2 rounded-lg bg-[var(--page)] p-3 text-sm font-semibold">
                            <input type="radio" x-model="paymentMethod" value="efectivo" class="accent-[var(--brand)]">
                            Efectivo al recibir
                        </label>
                        <label class="flex items-center gap-2 rounded-lg bg-[var(--page)] p-3 text-sm font-semibold">
                            <input type="radio" x-model="paymentMethod" value="transferencia" class="accent-[var(--brand)]">
                            Transferencia
                        </label>
                    </fieldset>
                    <form @submit.prevent="submitOrder()" class="space-y-3">
                        <label class="block text-sm font-semibold" for="customer-name">Tu nombre
                            <input id="customer-name" x-model.trim="customerName" required maxlength="255" autocomplete="name" class="mt-1.5 w-full rounded-xl border border-slate-300 bg-white px-3.5 py-3 text-base font-normal outline-none transition placeholder:text-slate-400 focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15" placeholder="¿Cómo te llamas?">
                        </label>
                        <label class="block text-sm font-semibold" for="customer-phone">Teléfono
                            <input id="customer-phone" x-model.trim="customerPhone" required maxlength="30" autocomplete="tel" type="tel" class="mt-1.5 w-full rounded-xl border border-slate-300 bg-white px-3.5 py-3 text-base font-normal outline-none transition placeholder:text-slate-400 focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15" placeholder="Tu número de contacto">
                        </label>
                        <label class="block text-sm font-semibold" for="customer-email">Correo electrónico (opcional)
                            <input id="customer-email" x-model.trim="customerEmail" maxlength="254" autocomplete="email" type="email" class="mt-1.5 w-full rounded-xl border border-slate-300 bg-white px-3.5 py-3 text-base font-normal outline-none transition placeholder:text-slate-400 focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15" placeholder="tu@correo.com">
                        </label>
                        <button type="submit" :disabled="cartItems.length === 0 || sending || loading || checkingAnyStock" class="flex w-full items-center justify-center gap-2 rounded-xl px-5 py-3.5 font-bold text-white transition hover:brightness-110 disabled:cursor-not-allowed disabled:opacity-50" style="background-color: var(--brand)">
                            <span x-show="sending" class="size-4 animate-spin rounded-full border-2 border-white/40 border-t-white"></span>
                            <span x-text="sending ? 'Enviando pedido…' : 'Enviar pedido'"></span>
                        </button>
                    </form>
                    <p class="mt-4 text-center text-xs text-slate-500">Tu pedido se enviará directamente a {{ $restaurantName }}.</p>
                </aside>
                </div>
                </template>
            </div>
        </main>

        <template x-if="!staffMode">
        <button type="button" x-show="!isDesktop && !cartOpen && !receipt" x-cloak @click="cartOpen = true" class="fixed inset-x-4 bottom-4 z-30 flex items-center justify-between rounded-2xl px-5 py-4 font-bold text-white shadow-xl lg:hidden" style="background-color: var(--brand)">
            <span x-text="`Ver carrito · ${cartCount} productos`"></span>
            <span x-text="money(estimatedTotal)"></span>
        </button>
        </template>

        <footer class="mx-auto max-w-6xl px-4 pb-8 text-center text-xs text-slate-500 sm:px-6">
            © {{ date('Y') }} {{ $restaurantName }} · Pedido en línea
        </footer>
    </div>
</body>
</html>
