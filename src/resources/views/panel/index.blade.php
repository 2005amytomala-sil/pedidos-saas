@extends('layouts.staff')

@section('title', 'Panel del restaurante')

@section('content')
<div x-data="staffPanel()" x-cloak>
    <header class="border-b border-black/5 bg-[var(--surface)]">
        <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-3 px-4 py-4 sm:px-6">
            <div class="min-w-0">
                <span class="mr-2 inline-grid size-8 place-items-center rounded-lg text-sm font-black text-white" style="background-color: var(--brand)" aria-hidden="true" x-text="restaurant?.name?.charAt(0) || 'R'"></span>
                <p class="truncate text-lg font-black" x-text="restaurant?.name || 'Panel del restaurante'"></p>
                <p class="text-xs font-medium text-slate-500">Gestión de pedidos</p>
            </div>
            <div class="flex w-full shrink-0 items-center justify-between gap-2 sm:w-auto sm:justify-end sm:gap-3">
                <div class="hidden text-right sm:block">
                    <p class="max-w-48 truncate text-sm font-bold" x-text="user?.name"></p>
                    <p class="text-xs capitalize text-slate-500" x-text="user?.role"></p>
                </div>
                <a x-show="restaurant?.slug" :href="`/${restaurant.slug}`" class="rounded-xl border border-slate-300 px-3.5 py-2 text-sm font-bold transition hover:bg-slate-50">Ver menú</a>
                <button type="button" @click="logout()" class="rounded-xl border border-slate-300 px-3.5 py-2 text-sm font-bold transition hover:bg-slate-50">Cerrar sesión</button>
            </div>
        </div>
    </header>

    <main class="mx-auto max-w-7xl px-4 py-6 sm:px-6 sm:py-9">
        <div x-show="!user && !ordersError" class="rounded-2xl bg-[var(--surface)] p-6 text-sm text-slate-600" role="status">Cargando tu panel…</div>
        <div x-show="ordersError && !user" class="rounded-2xl border border-red-200 bg-red-50 p-5 text-sm text-red-900" role="alert">
            <p x-text="ordersError"></p>
            <a href="/panel/login" class="mt-3 inline-block font-bold underline">Volver al inicio de sesión</a>
        </div>

        <template x-if="user">
            <div>
                <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <p class="text-sm font-bold uppercase tracking-[0.16em]" style="color: var(--brand)" x-text="restaurant?.name"></p>
                        <h1 class="mt-1 text-3xl font-black tracking-tight">Hola, <span x-text="user.name"></span></h1>
                    </div>
                    <nav class="flex w-full gap-2 rounded-xl bg-black/5 p-1 sm:w-auto" aria-label="Secciones del panel">
                        <button type="button" @click="activeTab = 'orders'" :aria-current="activeTab === 'orders' ? 'page' : null" class="flex-1 rounded-lg px-4 py-2.5 text-sm font-bold transition sm:flex-none" :class="activeTab === 'orders' ? 'bg-white shadow-sm' : 'text-slate-600'">Pedidos</button>
                        <template x-if="isAdmin">
                            <button type="button" @click="loadProducts()" :aria-current="activeTab === 'products' ? 'page' : null" class="flex-1 rounded-lg px-4 py-2.5 text-sm font-bold transition sm:flex-none" :class="activeTab === 'products' ? 'bg-white shadow-sm' : 'text-slate-600'">Productos</button>
                        </template>
                    </nav>
                </div>

                <section x-show="activeTab === 'orders'" aria-labelledby="orders-heading">
                    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 id="orders-heading" class="text-xl font-extrabold">Pedidos</h2>
                            <p class="mt-1 text-sm text-slate-500">La lista se actualiza cada 15 segundos <span x-show="ordersRefreshing" aria-live="polite">· Actualizando…</span></p>
                        </div>
                        <div class="flex gap-2">
                            <label class="sr-only" for="order-status-filter">Filtrar por estado</label>
                            <select id="order-status-filter" x-model="orderStatusFilter" @change="changeOrderFilter()" class="min-w-44 rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-sm font-semibold outline-none focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15">
                                <option value="">Todos los estados</option>
                                <option value="recibido">Recibido</option>
                                <option value="confirmado">Confirmado</option>
                                <option value="en_preparacion">En preparación</option>
                                <option value="listo">Listo</option>
                                <option value="entregado">Entregado</option>
                                <option value="cancelado">Cancelado</option>
                            </select>
                            <button type="button" @click="loadOrders()" class="rounded-xl border border-slate-300 bg-white px-3.5 py-2.5 text-sm font-bold">Actualizar</button>
                        </div>
                    </div>

                    <div x-show="ordersError" class="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert" x-text="ordersError"></div>
                    <div x-show="ordersLoading" class="rounded-2xl bg-[var(--surface)] p-6 text-sm text-slate-600" role="status">Cargando pedidos…</div>
                    <div x-show="!ordersLoading && !ordersError && orders.length === 0" class="rounded-2xl border border-dashed border-slate-300 bg-[var(--surface)] p-10 text-center">
                        <p class="text-lg font-bold">No hay pedidos para mostrar</p>
                        <p class="mt-1 text-sm text-slate-500">Cuando llegue un pedido, aparecerá aquí.</p>
                    </div>
                    <div x-show="!ordersLoading && orders.length > 0" class="overflow-hidden rounded-2xl bg-[var(--surface)] shadow-sm ring-1 ring-black/5">
                        <ul class="divide-y divide-slate-100">
                            <template x-for="order in orders" :key="order.id">
                                <li>
                                    <button type="button" @click="openOrder(order.id)" class="flex w-full flex-col gap-3 p-4 text-left transition hover:bg-slate-50 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                                        <span class="min-w-0">
                                            <span class="flex flex-wrap items-center gap-2">
                                                <span class="font-extrabold" x-text="`Pedido ${order.order_number || 'anterior'}`"></span>
                                                <span class="rounded-full bg-[var(--page)] px-2.5 py-1 text-xs font-bold" style="color: var(--brand)" x-text="statusLabel(order.status)"></span>
                                            </span>
                                            <span class="mt-1 block truncate text-sm text-slate-600" x-text="`${order.customer_name} · ${order.customer_phone}`"></span>
                                            <span class="mt-1 block text-xs font-semibold text-slate-500" x-text="`${paymentMethodLabel(order.payment_method)} · Pago ${paymentStatusLabel(order.payment_status)}`"></span>
                                        </span>
                                        <span class="flex items-center justify-between gap-5 sm:justify-end">
                                            <span class="text-xs text-slate-500" x-text="`${order.items?.length || 0} productos`"></span>
                                            <span class="font-extrabold" x-text="money(order.total)"></span>
                                            <span class="text-slate-400" aria-hidden="true">→</span>
                                        </span>
                                    </button>
                                </li>
                            </template>
                        </ul>
                    </div>

                    <div x-show="orderPagination.last_page > 1" class="mt-4 flex items-center justify-between rounded-xl bg-[var(--surface)] px-4 py-3">
                        <button type="button" @click="changeOrderPage(orderPage - 1)" :disabled="orderPage <= 1" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-bold disabled:opacity-40">Anterior</button>
                        <span class="text-sm font-medium text-slate-600" x-text="`Página ${orderPagination.current_page} de ${orderPagination.last_page}`"></span>
                        <button type="button" @click="changeOrderPage(orderPage + 1)" :disabled="orderPage >= orderPagination.last_page" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-bold disabled:opacity-40">Siguiente</button>
                    </div>
                </section>

                <section x-show="activeTab === 'products' && isAdmin" aria-labelledby="products-heading">
                    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                        <div>
                            <h2 id="products-heading" class="text-xl font-extrabold">Productos</h2>
                            <p class="mt-1 text-sm text-slate-500">Administra el menú que ven tus clientes.</p>
                        </div>
                        <button type="button" @click="resetProductForm()" class="rounded-xl px-4 py-2.5 text-sm font-bold text-white" style="background-color: var(--brand)">Agregar producto</button>
                    </div>
                    <div x-show="productsError" class="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert" x-text="productsError"></div>
                    <div x-show="productsLoading" class="rounded-2xl bg-[var(--surface)] p-6 text-sm text-slate-600" role="status">Cargando productos…</div>
                    <div x-show="!productsLoading && products.length === 0" class="rounded-2xl border border-dashed border-slate-300 bg-[var(--surface)] p-10 text-center">
                        <p class="font-bold">Aún no hay productos</p>
                        <p class="mt-1 text-sm text-slate-500">Agrega el primero para completar el menú.</p>
                    </div>
                    <div x-show="!productsLoading && products.length > 0" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        <template x-for="product in products" :key="product.id">
                            <article class="rounded-2xl bg-[var(--surface)] p-5 shadow-sm ring-1 ring-black/5">
                                <template x-if="product.image_url">
                                    <img :src="product.image_url" :alt="product.name" loading="lazy" class="mb-4 aspect-[4/3] w-full rounded-xl object-cover">
                                </template>
                                <div x-show="!product.image_url" class="mb-4 grid aspect-[4/3] w-full place-items-center rounded-xl bg-[var(--page)] text-4xl" aria-hidden="true">🍽</div>
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <h3 class="max-w-full truncate font-extrabold" x-text="product.name"></h3>
                                            <span class="rounded-full bg-[var(--page)] px-2 py-0.5 text-xs font-bold" style="color: var(--brand)" x-text="product.category"></span>
                                        </div>
                                        <p class="mt-1 line-clamp-2 min-h-10 text-sm leading-5 text-slate-600" x-text="product.description || 'Sin descripción' "></p>
                                    </div>
                                    <span class="shrink-0 font-extrabold" x-text="money(product.price)"></span>
                                </div>
                                <div class="mt-4 flex items-center justify-between gap-2 border-t border-slate-100 pt-3">
                                    <div>
                                        <span class="text-xs font-bold" :class="product.available ? 'text-emerald-700' : 'text-slate-500'" x-text="product.available ? 'Disponible' : 'Pausado'"></span>
                                        <span class="ml-2 text-xs font-bold" :class="product.stock !== null && product.stock > 0 && product.stock <= 5 ? 'text-amber-800' : 'text-slate-500'" x-text="product.stock === null ? 'Sin límite' : product.stock === 0 ? 'Agotado' : `Stock: ${product.stock}`"></span>
                                        <span x-show="product.stock !== null && product.stock > 0 && product.stock <= 5" class="ml-1 text-xs font-bold text-amber-800">Stock bajo</span>
                                    </div>
                                    <div class="flex gap-2">
                                        <button type="button" @click="toggleAvailability(product)" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-bold" x-text="product.available ? 'Desactivar' : 'Activar'"></button>
                                        <button type="button" @click="resetProductForm(product)" class="rounded-lg px-3 py-2 text-xs font-bold text-white" style="background-color: var(--brand)">Editar</button>
                                    </div>
                                </div>
                            </article>
                        </template>
                    </div>
                </section>
            </div>
        </template>
    </main>

    <div x-show="productFormOpen && isAdmin" x-cloak class="fixed inset-0 z-40 flex items-end justify-center bg-slate-950/50 p-0 sm:items-center sm:p-5" role="presentation" @click.self="productFormOpen = false">
        <section class="max-h-[92vh] w-full max-w-lg overflow-y-auto rounded-t-3xl bg-[var(--surface)] p-5 shadow-2xl sm:rounded-3xl sm:p-7" role="dialog" aria-modal="true" aria-labelledby="product-form-title">
            <div class="mb-5 flex items-start justify-between gap-3">
                <div>
                    <h2 id="product-form-title" class="text-xl font-black" x-text="editingProductId ? 'Editar producto' : 'Nuevo producto'"></h2>
                    <p class="mt-1 text-sm text-slate-500">Los campos se guardan en el menú del restaurante.</p>
                </div>
                <button type="button" @click="productFormOpen = false" class="grid size-9 place-items-center rounded-lg bg-slate-100 font-bold" aria-label="Cerrar">×</button>
            </div>
            <form @submit.prevent="saveProduct()" class="space-y-4">
                <label class="block text-sm font-bold">Nombre
                    <input x-model.trim="productForm.name" maxlength="255" required class="mt-1.5 w-full rounded-xl border border-slate-300 px-3.5 py-3 font-normal outline-none focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15">
                </label>
                <label class="block text-sm font-bold">Categoría
                    <input x-model.trim="productForm.category" maxlength="100" required class="mt-1.5 w-full rounded-xl border border-slate-300 px-3.5 py-3 font-normal outline-none focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15" placeholder="Ej. Pizzas">
                </label>
                <label class="block text-sm font-bold">Descripción
                    <textarea x-model.trim="productForm.description" maxlength="2000" rows="3" class="mt-1.5 w-full rounded-xl border border-slate-300 px-3.5 py-3 font-normal outline-none focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15"></textarea>
                </label>
                <label class="block text-sm font-bold">Precio
                    <input x-model="productForm.price" type="number" min="0.01" step="0.01" required class="mt-1.5 w-full rounded-xl border border-slate-300 px-3.5 py-3 font-normal outline-none focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15">
                </label>
                <div class="space-y-2">
                    <label for="product-image" class="block text-sm font-bold">Imagen del producto (máximo 2 MB)</label>
                    <input id="product-image" type="file" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" @change="selectProductImage($event)" class="block w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm">
                    <template x-if="productImagePreview">
                        <img :src="productImagePreview" :alt="productForm.name || 'Vista previa del producto'" class="aspect-[4/3] w-full rounded-xl object-cover">
                    </template>
                    <div x-show="!productImagePreview" class="grid aspect-[4/3] place-items-center rounded-xl bg-[var(--page)] text-4xl" aria-hidden="true">🍽</div>
                    <button x-show="productHasCustomImage || productImageFile" type="button" @click="clearProductImage()" class="text-sm font-bold text-red-700 underline">Quitar imagen subida</button>
                    <div x-show="productsError" class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-900" role="alert" x-text="productsError"></div>
                </div>
                <label class="block text-sm font-bold">Stock (vacío = sin límite)
                    <input x-model="productForm.stock" type="number" min="0" step="1" class="mt-1.5 w-full rounded-xl border border-slate-300 px-3.5 py-3 font-normal outline-none focus:border-[var(--brand)] focus:ring-2 focus:ring-[var(--brand)]/15" placeholder="Sin límite">
                </label>
                <label class="flex items-center gap-3 rounded-xl bg-[var(--page)] p-3.5 text-sm font-bold">
                    <input x-model="productForm.available" type="checkbox" class="size-4 accent-[var(--brand)]">
                    Disponible para pedidos
                </label>
                <div class="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:justify-end">
                    <button type="button" @click="productFormOpen = false" class="rounded-xl border border-slate-300 px-4 py-3 text-sm font-bold">Volver</button>
                    <button type="submit" :disabled="productSaving" class="rounded-xl px-4 py-3 text-sm font-bold text-white disabled:opacity-60" style="background-color: var(--brand)" x-text="productSaving ? 'Guardando…' : 'Guardar producto'"></button>
                </div>
            </form>
        </section>
    </div>

    <div x-show="selectedOrder || detailLoading || detailError" x-cloak class="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/50 p-0 sm:items-center sm:p-5" role="presentation" @click.self="selectedOrder = null; detailError = ''">
        <section class="max-h-[94vh] w-full max-w-2xl overflow-y-auto rounded-t-3xl bg-[var(--surface)] p-5 shadow-2xl sm:rounded-3xl sm:p-7" role="dialog" aria-modal="true" aria-labelledby="order-detail-title">
            <div class="mb-5 flex items-start justify-between gap-3">
                <div>
                    <h2 id="order-detail-title" class="text-xl font-black" x-text="selectedOrder ? `Pedido ${selectedOrder.order_number || 'anterior'}` : 'Detalle del pedido'"></h2>
                    <p class="mt-1 text-sm text-slate-500" x-show="selectedOrder" x-text="selectedOrder?.customer_name"></p>
                </div>
                <button type="button" @click="selectedOrder = null; detailError = ''" class="grid size-9 shrink-0 place-items-center rounded-lg bg-slate-100 font-bold" aria-label="Cerrar detalle">×</button>
            </div>
            <div x-show="detailLoading" class="py-8 text-center text-sm text-slate-600" role="status">Cargando detalle…</div>
            <div x-show="detailError" class="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900" role="alert" x-text="detailError"></div>
            <template x-if="selectedOrder">
                <div>
                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-[var(--page)] p-4">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-wide text-slate-500">Estado</p>
                            <p class="mt-1 font-extrabold" style="color: var(--brand)" x-text="statusLabel(selectedOrder.status)"></p>
                        </div>
                        <div class="text-right">
                            <p class="text-xs font-bold uppercase tracking-wide text-slate-500">Total</p>
                            <p class="mt-1 text-xl font-black" x-text="money(selectedOrder.total)"></p>
                        </div>
                    </div>
                    <div class="mt-4 rounded-xl border border-slate-200 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="font-bold" x-text="`Pago: ${paymentMethodLabel(selectedOrder.payment_method)}`"></p>
                            <span class="rounded-full bg-[var(--page)] px-3 py-1 text-sm font-bold" style="color: var(--brand)" x-text="paymentStatusLabel(selectedOrder.payment_status)"></span>
                        </div>
                        <p x-show="selectedOrder.payment_reference" class="mt-1 text-sm text-slate-600" x-text="`Referencia: ${selectedOrder.payment_reference}`"></p>
                        <p x-show="selectedOrder.paid_at" class="mt-1 text-xs text-slate-500" x-text="`Registrado: ${new Date(selectedOrder.paid_at).toLocaleString('es-EC')}`"></p>
                        <p x-show="selectedOrder.payment_confirmed_by" class="mt-1 text-xs text-slate-500" x-text="`Confirmó: ${selectedOrder.payment_confirmed_by?.name}`"></p>
                        <div x-show="selectedOrder.payment_status === 'pendiente' && selectedOrder.status !== 'cancelado'" class="mt-3 flex flex-col gap-2 sm:flex-row">
                            <input x-model="paymentReference" maxlength="255" class="min-w-0 flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="Referencia (opcional)">
                            <button type="button" @click="registerPayment()" :disabled="paymentSaving" class="rounded-lg px-4 py-2 text-sm font-bold text-white disabled:opacity-60" style="background-color: var(--brand)" x-text="paymentSaving ? 'Registrando…' : 'Registrar pago'"></button>
                        </div>
                    </div>
                    <div class="mt-5">
                        <h3 class="font-extrabold">Productos</h3>
                        <ul class="mt-2 divide-y divide-slate-100 rounded-xl border border-slate-100 px-3">
                            <template x-for="item in selectedOrder.items" :key="item.id">
                                <li class="flex items-center justify-between gap-3 py-3 text-sm">
                                    <span class="min-w-0"><span class="font-bold" x-text="item.product_name"></span><span class="ml-2 text-slate-500" x-text="`× ${item.quantity}`"></span></span>
                                    <span class="shrink-0 font-semibold" x-text="money(Number(item.unit_price) * item.quantity)"></span>
                                </li>
                            </template>
                        </ul>
                    </div>
                    <div class="mt-5">
                        <h3 class="font-extrabold">Historial del pedido</h3>
                        <ol class="mt-3 space-y-3 border-l-2 border-slate-200 pl-4">
                            <template x-for="(event, index) in selectedOrder.status_history" :key="`${event.to}-${index}`">
                                <li class="relative text-sm before:absolute before:-left-[22px] before:top-1.5 before:size-2.5 before:rounded-full before:bg-[var(--brand)]">
                                    <p class="font-bold"><span x-text="event.from ? statusLabel(event.from) : 'Pedido creado'"></span><span> → </span><span x-text="statusLabel(event.to)"></span></p>
                                    <p class="mt-0.5 text-slate-500"><span x-text="event.changed_by?.name || 'Cliente sin cuenta'"></span><span> · </span><time x-text="new Date(event.changed_at).toLocaleString('es-EC')"></time></p>
                                </li>
                            </template>
                        </ol>
                        <p x-show="selectedOrder.status_history.length === 0" class="mt-2 text-sm text-slate-500">No hay cambios registrados.</p>
                    </div>
                    <div class="mt-5">
                        <h3 class="font-extrabold">Notificaciones al cliente</h3>
                        <ul class="mt-2 space-y-2">
                            <template x-for="notification in notificationHistory" :key="notification.id">
                                <li class="rounded-xl bg-[var(--page)] p-3 text-sm">
                                    <p class="font-bold" x-text="`${notification.event.replaceAll('_', ' ')} · ${notification.destination.replaceAll('_', ' ')}`"></p>
                                    <p class="text-slate-600" x-text="`${notification.channel} · ${notification.status} · ${notification.recipient || 'sin correo'}`"></p>
                                    <p x-show="notification.error" class="mt-1 text-xs text-red-700" x-text="notification.error"></p>
                                </li>
                            </template>
                        </ul>
                        <p x-show="notificationHistory.length === 0" class="mt-2 text-sm text-slate-500">Aún no hay notificaciones registradas.</p>
                    </div>
                    <div class="mt-5 border-t border-slate-200 pt-4">
                        <button type="button" @click="viewReceipt()" class="rounded-xl px-4 py-2.5 text-sm font-bold text-white" style="background-color: var(--brand)">Ver comprobante</button>
                    </div>
                    <div x-show="allowedTransitions(selectedOrder.status).length" class="mt-6 border-t border-slate-200 pt-5">
                        <p class="mb-3 text-sm font-bold">Cambiar estado</p>
                        <div class="flex flex-wrap gap-2">
                            <template x-for="target in allowedTransitions(selectedOrder.status)" :key="target">
                                <button type="button" @click="changeStatus(target)" :disabled="changingStatus" class="rounded-xl px-3.5 py-2.5 text-sm font-bold transition disabled:opacity-50" :class="target === 'cancelado' ? 'border border-red-300 text-red-800 hover:bg-red-50' : 'text-white hover:brightness-110'" :style="target === 'cancelado' ? '' : 'background-color: var(--brand)'" x-text="target === 'cancelado' ? 'Cancelar pedido' : `Marcar ${statusLabel(target).toLowerCase()}`"></button>
                            </template>
                        </div>
                    </div>
                </div>
            </template>
        </section>
    </div>
</div>
@endsection
