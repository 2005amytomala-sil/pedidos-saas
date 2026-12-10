import Alpine from 'alpinejs';

const LOGIN_PATH = '/panel/login';
const TOKEN_KEY = 'pedidos_saas_access_token';
const EXPIRY_KEY = 'pedidos_saas_token_expires_at';

function clearStaffSession() {
    sessionStorage.removeItem(TOKEN_KEY);
    sessionStorage.removeItem(EXPIRY_KEY);
}

function goToLogin() {
    clearStaffSession();
    if (window.location.pathname !== LOGIN_PATH) window.location.replace(LOGIN_PATH);
}

async function apiRequest(path, options = {}) {
    const token = sessionStorage.getItem(TOKEN_KEY);
    const expiry = Number(sessionStorage.getItem(EXPIRY_KEY) || 0);
    if (!token || (expiry && Date.now() >= expiry)) {
        goToLogin();
        throw new Error('Tu sesión terminó. Vuelve a iniciar sesión.');
    }

    const headers = new Headers(options.headers || {});
    headers.set('Accept', 'application/json');
    headers.set('Authorization', `Bearer ${token}`);
    if (options.body && !(options.body instanceof FormData) && !headers.has('Content-Type')) headers.set('Content-Type', 'application/json');

    const { responseType, ...fetchOptions } = options;
    const response = await fetch(path, { ...fetchOptions, headers });
    let payload = {};
    try {
        payload = responseType === 'text' ? await response.text() : await response.json();
    } catch {
        payload = {};
    }

    if (response.status === 401) {
        goToLogin();
        throw new Error('Tu sesión terminó. Vuelve a iniciar sesión.');
    }
    if (!response.ok) {
        const validationMessage = payload.errors ? Object.values(payload.errors).flat().join(' ') : '';
        const error = new Error(validationMessage || payload.message || 'No se pudo completar la solicitud.');
        error.status = response.status;
        throw error;
    }

    return payload;
}

function safeColor(value, fallback) {
    return typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value) ? value : fallback;
}

Alpine.data('staffLogin', () => ({
    email: '',
    password: '',
    loading: false,
    checking: true,
    error: '',

    async init() {
        const token = sessionStorage.getItem(TOKEN_KEY);
        const expiry = Number(sessionStorage.getItem(EXPIRY_KEY) || 0);
        if (token && expiry > Date.now()) {
            try {
                await apiRequest('/api/auth/me');
                window.location.replace('/panel');
                return;
            } catch (error) {
                if (error.status && error.status !== 401) this.error = error.message;
            }
        } else {
            clearStaffSession();
        }
        this.checking = false;
    },

    async login() {
        if (this.loading) return;
        this.loading = true;
        this.error = '';
        try {
            const response = await fetch('/api/auth/login', {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
                body: JSON.stringify({ email: this.email, password: this.password }),
            });
            const payload = await response.json();
            if (!response.ok) {
                const validationMessage = payload.errors ? Object.values(payload.errors).flat().join(' ') : '';
                throw new Error(validationMessage || payload.message || 'No pudimos iniciar sesión.');
            }
            sessionStorage.setItem(TOKEN_KEY, payload.access_token);
            sessionStorage.setItem(EXPIRY_KEY, String(Date.now() + payload.expires_in * 1000));
            window.location.assign('/panel');
        } catch (error) {
            this.error = error.message || 'No pudimos conectar con el servidor.';
        } finally {
            this.loading = false;
        }
    },
}));

Alpine.data('staffPanel', () => ({
    user: null,
    restaurant: null,
    activeTab: 'orders',
    orders: [],
    ordersLoading: true,
    ordersRefreshing: false,
    ordersError: '',
    orderStatusFilter: '',
    orderPage: 1,
    orderRequestSequence: 0,
    orderPagination: { current_page: 1, last_page: 1, total: 0 },
    selectedOrder: null,
    notificationHistory: [],
    detailLoading: false,
    detailError: '',
    changingStatus: false,
    products: [],
    productsLoading: false,
    productsError: '',
    productFormOpen: false,
    productSaving: false,
    paymentSaving: false,
    paymentReference: '',
    editingProductId: null,
    productForm: { name: '', category: '', description: '', price: '', available: true },
    productImageFile: null,
    productImagePreview: null,
    productHasCustomImage: false,
    removeProductImage: false,
    refreshTimer: null,

    async init() {
        if (!sessionStorage.getItem(TOKEN_KEY)) {
            goToLogin();
            return;
        }
        try {
            const identity = await apiRequest('/api/auth/me');
            this.user = identity.user;
            this.user.role = identity.role;
            this.restaurant = identity.restaurant;
            const defaults = { primary: '#0B2A4A', background: '#F2F6FA', surface: '#FFFFFF', text: '#172033' };
            const colors = this.restaurant.colors || {};
            document.documentElement.style.setProperty('--brand', safeColor(colors.primary, defaults.primary));
            document.documentElement.style.setProperty('--page', safeColor(colors.background, defaults.background));
            document.documentElement.style.setProperty('--surface', safeColor(colors.surface, defaults.surface));
            document.documentElement.style.setProperty('--ink', safeColor(colors.text, defaults.text));
            await this.loadOrders();
            this.refreshTimer = window.setInterval(() => {
                if (document.visibilityState === 'visible' && this.user) this.loadOrders({ quiet: true });
            }, 15000);
        } catch (error) {
            this.ordersError = error.message;
        }
    },

    destroy() {
        if (this.refreshTimer) window.clearInterval(this.refreshTimer);
    },

    get isAdmin() {
        return this.user?.role === 'admin';
    },

    money(amount) {
        return new Intl.NumberFormat('es-EC', { style: 'currency', currency: 'USD' }).format(Number(amount || 0));
    },

    statusLabel(status) {
        return ({
            recibido: 'Recibido', confirmado: 'Confirmado', en_preparacion: 'En preparación',
            listo: 'Listo', entregado: 'Entregado', cancelado: 'Cancelado',
        })[status] || status;
    },

    paymentMethodLabel(method) {
        return method === 'transferencia' ? 'Transferencia' : 'Efectivo';
    },

    paymentStatusLabel(status) {
        return ({ pendiente: 'Pendiente', pagado: 'Pagado', reembolsado: 'Reembolsado' })[status] || status;
    },

    async loadOrders({ quiet = false } = {}) {
        const requestSequence = ++this.orderRequestSequence;
        this.ordersError = '';
        if (quiet) this.ordersRefreshing = true;
        else this.ordersLoading = true;
        const params = new URLSearchParams({ page: String(this.orderPage), per_page: '15' });
        if (this.orderStatusFilter) params.set('status', this.orderStatusFilter);
        try {
            const response = await apiRequest(`/api/orders?${params.toString()}`);
            if (requestSequence !== this.orderRequestSequence) return;
            this.orders = response.data;
            this.orderPagination = response.meta;
        } catch (error) {
            if (requestSequence === this.orderRequestSequence) this.ordersError = error.message;
        } finally {
            if (requestSequence === this.orderRequestSequence) {
                this.ordersLoading = false;
                this.ordersRefreshing = false;
            }
        }
    },

    changeOrderFilter() {
        this.orderPage = 1;
        this.loadOrders();
    },

    changeOrderPage(page) {
        if (page < 1 || page > this.orderPagination.last_page) return;
        this.orderPage = page;
        this.loadOrders();
    },

    async openOrder(id) {
        this.selectedOrder = null;
        this.notificationHistory = [];
        this.paymentReference = '';
        this.detailLoading = true;
        this.detailError = '';
        try {
            const response = await apiRequest(`/api/orders/${id}`);
            this.selectedOrder = response.data;
            const notifications = await apiRequest(`/api/pedidos/${id}/notificaciones`);
            this.notificationHistory = notifications.data || [];
        } catch (error) {
            this.detailError = error.message;
        } finally {
            this.detailLoading = false;
        }
    },

    allowedTransitions(status) {
        const next = {
            recibido: ['confirmado'], confirmado: ['en_preparacion'],
            en_preparacion: ['listo'], listo: ['entregado'],
        }[status] || [];
        if (this.isAdmin && ['recibido', 'confirmado'].includes(status)) next.push('cancelado');
        return next;
    },

    async changeStatus(status) {
        if (!this.selectedOrder || this.changingStatus) return;
        if (status === 'cancelado' && !window.confirm('¿Confirmas que deseas cancelar este pedido?')) return;
        this.changingStatus = true;
        this.detailError = '';
        try {
            await apiRequest(`/api/orders/${this.selectedOrder.id}/status`, {
                method: 'PATCH', body: JSON.stringify({ status }),
            });
            await this.openOrder(this.selectedOrder.id);
            await this.loadOrders({ quiet: true });
        } catch (error) {
            this.detailError = error.message;
        } finally {
            this.changingStatus = false;
        }
    },

    async registerPayment() {
        if (!this.selectedOrder || this.paymentSaving) return;
        this.paymentSaving = true;
        this.detailError = '';
        try {
            await apiRequest(`/api/orders/${this.selectedOrder.id}/payment`, {
                method: 'POST',
                body: JSON.stringify({ reference: this.paymentReference.trim() || null }),
            });
            this.paymentReference = '';
            await this.openOrder(this.selectedOrder.id);
            await this.loadOrders({ quiet: true });
        } catch (error) {
            this.detailError = error.message;
        } finally {
            this.paymentSaving = false;
        }
    },

    async viewReceipt() {
        if (!this.selectedOrder) return;
        const tab = window.open('about:blank', '_blank');
        if (!tab) {
            this.detailError = 'Permite las ventanas emergentes para abrir el comprobante.';
            return;
        }
        tab.opener = null;
        try {
            const html = await apiRequest(`/api/pedidos/${this.selectedOrder.id}/comprobante`, { responseType: 'text', headers: { Accept: 'text/html' } });
            if (!html) throw new Error('El comprobante todavía se está generando. Inténtalo de nuevo en unos segundos.');
            const blobUrl = URL.createObjectURL(new Blob([html], { type: 'text/html' }));
            tab.location.href = blobUrl;
            window.setTimeout(() => URL.revokeObjectURL(blobUrl), 60000);
        } catch (error) {
            tab.close();
            this.detailError = error.message || 'No pudimos abrir el comprobante.';
        }
    },

    async loadProducts() {
        if (!this.isAdmin) return;
        this.activeTab = 'products';
        this.productsLoading = true;
        this.productsError = '';
        try {
            const response = await apiRequest('/api/products');
            this.products = response.data;
        } catch (error) {
            this.productsError = error.message;
        } finally {
            this.productsLoading = false;
        }
    },

    resetProductForm(product = null) {
        if (this.productImagePreview?.startsWith('blob:')) URL.revokeObjectURL(this.productImagePreview);
        const imageInput = document.getElementById('product-image');
        if (imageInput) imageInput.value = '';
        this.editingProductId = product?.id || null;
        this.productForm = product
            ? { name: product.name, category: product.category || '', description: product.description || '', price: product.price, available: product.available, stock: product.stock ?? '' }
            : { name: '', category: '', description: '', price: '', available: true, stock: '' };
        this.productImageFile = null;
        this.productImagePreview = product?.image_url || null;
        this.productHasCustomImage = Boolean(product?.has_custom_image);
        this.removeProductImage = false;
        this.productFormOpen = true;
        this.productsError = '';
    },

    selectProductImage(event) {
        const file = event.target.files?.[0] || null;
        if (!file) return;
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 2 * 1024 * 1024) {
            this.productsError = 'Selecciona JPG, JPEG, PNG o WEBP de máximo 2 MB.';
            event.target.value = '';
            return;
        }
        if (this.productImagePreview?.startsWith('blob:')) URL.revokeObjectURL(this.productImagePreview);
        this.productImageFile = file;
        this.productImagePreview = URL.createObjectURL(file);
        this.removeProductImage = false;
        this.productsError = '';
    },

    clearProductImage() {
        if (this.productImagePreview?.startsWith('blob:')) URL.revokeObjectURL(this.productImagePreview);
        this.productImageFile = null;
        this.productImagePreview = null;
        this.removeProductImage = this.productHasCustomImage;
    },

    async saveProduct() {
        if (!this.isAdmin || this.productSaving) return;
        this.productSaving = true;
        this.productsError = '';
        const payload = {
            name: this.productForm.name,
            category: this.productForm.category,
            description: this.productForm.description || null,
            price: Number(this.productForm.price),
            available: Boolean(this.productForm.available),
            stock: this.productForm.stock === '' ? null : Number(this.productForm.stock),
        };
        try {
            const path = this.editingProductId ? `/api/products/${this.editingProductId}` : '/api/products';
            const saved = await apiRequest(path, { method: this.editingProductId ? 'PATCH' : 'POST', body: JSON.stringify(payload) });
            const productId = this.editingProductId || saved.data?.id;
            this.editingProductId = productId;
            if (this.productImageFile) {
                const form = new FormData();
                form.append('image', this.productImageFile);
                await apiRequest(`/api/products/${productId}/image`, { method: 'POST', body: form });
            } else if (this.removeProductImage && productId) {
                await apiRequest(`/api/products/${productId}/image`, { method: 'DELETE' });
            }
            this.productFormOpen = false;
            await this.loadProducts();
        } catch (error) {
            this.productsError = error.message;
        } finally {
            this.productSaving = false;
        }
    },

    async toggleAvailability(product) {
        if (!this.isAdmin) return;
        this.productsError = '';
        try {
            await apiRequest(`/api/products/${product.id}`, {
                method: 'PATCH', body: JSON.stringify({ available: !product.available }),
            });
            await this.loadProducts();
        } catch (error) {
            this.productsError = error.message;
        }
    },

    async logout() {
        const token = sessionStorage.getItem(TOKEN_KEY);
        try {
            if (token) {
                await fetch('/api/auth/logout', {
                    method: 'POST',
                    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
                });
            }
        } finally {
            goToLogin();
        }
    },
}));

window.Alpine = Alpine;
Alpine.start();
