import Alpine from 'alpinejs';

Alpine.data('publicRestaurantMenu', (slug) => ({
    slug,
    restaurant: null,
    products: [],
    productCatalog: {},
    categories: [],
    categoryFilter: '',
    searchTerm: '',
    menuPage: 1,
    hasMore: false,
    menuRequestSequence: 0,
    quantities: {},
    checkingStock: {},
    stockErrors: {},
    customerName: '',
    customerPhone: '',
    customerEmail: '',
    paymentMethod: 'efectivo',
    receiptPaymentMethod: null,
    receiptPaymentStatus: null,
    trackingLoading: false,
    trackingError: '',
    loading: true,
    loadingMore: false,
    sending: false,
    pendingIdempotencyKey: null,
    error: '',
    receipt: null,
    staffMode: false,
    staffModeChecked: false,
    cartOpen: false,
    isDesktop: window.matchMedia('(min-width: 1024px)').matches,
    mediaQuery: null,
    mediaHandler: null,

    async init() {
        this.mediaQuery = window.matchMedia('(min-width: 1024px)');
        this.mediaHandler = (event) => { this.isDesktop = event.matches; };
        this.mediaQuery.addEventListener('change', this.mediaHandler);
        await this.detectStaffMode();
        this.loadMenu();
    },

    async detectStaffMode() {
        const token = sessionStorage.getItem('pedidos_saas_access_token');
        const expiry = Number(sessionStorage.getItem('pedidos_saas_token_expires_at') || 0);
        if (!token || (expiry && Date.now() >= expiry)) {
            this.staffModeChecked = true;
            return;
        }

        try {
            const response = await fetch('/api/auth/me', {
                headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
            });
            const identity = await response.json();
            this.staffMode = response.ok && identity.restaurant?.slug === this.slug;
        } catch {
            this.staffMode = false;
        } finally {
            this.staffModeChecked = true;
        }
    },

    destroy() {
        this.mediaQuery?.removeEventListener('change', this.mediaHandler);
    },

    async loadMenu({ append = false } = {}) {
        const requestSequence = ++this.menuRequestSequence;
        const page = append ? this.menuPage + 1 : 1;
        this.error = '';
        if (append) this.loadingMore = true;
        else this.loading = true;

        try {
            const params = new URLSearchParams({ page: String(page), per_page: '12' });
            if (this.categoryFilter) params.set('category', this.categoryFilter);
            if (this.searchTerm.trim()) params.set('search', this.searchTerm.trim());
            const response = await fetch(`/api/public/restaurants/${encodeURIComponent(this.slug)}/menu?${params}`, {
                headers: { Accept: 'application/json' },
            });
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.message || 'No pudimos cargar el menu.');
            if (requestSequence !== this.menuRequestSequence) return;

            this.restaurant = payload.restaurant;
            this.categories = payload.categories;
            payload.products.forEach((product) => { this.productCatalog[product.id] = product; });
            this.products = append ? [...this.products, ...payload.products] : payload.products;
            this.menuPage = page;
            this.hasMore = payload.pagination.has_more;
        } catch (error) {
            if (requestSequence === this.menuRequestSequence) {
                this.error = error.message || 'No pudimos cargar el menu. Revisa tu conexion e intentalo de nuevo.';
            }
        } finally {
            if (requestSequence === this.menuRequestSequence) {
                this.loading = false;
                this.loadingMore = false;
            }
        }
    },

    refreshMenu() {
        this.products = [];
        this.menuPage = 1;
        this.loadMenu();
    },

    quantity(productId) {
        return this.quantities[productId] || 0;
    },

    async changeQuantity(productId, amount) {
        const product = this.productCatalog[productId];
        if (amount > 0 && product?.stock_status === 'agotado') return;
        const quantity = Math.max(0, this.quantity(productId) + amount);
        if (amount < 0 || quantity === 0) {
            this.quantities[productId] = quantity;
            return;
        }
        if (this.checkingStock[productId]) return;

        this.checkingStock[productId] = true;
        this.stockErrors[productId] = '';
        try {
            const params = new URLSearchParams({ product_id: String(productId), quantity: String(quantity) });
            const response = await fetch(`/api/public/restaurants/${encodeURIComponent(this.slug)}/availability?${params}`, {
                headers: { Accept: 'application/json' },
            });
            const payload = await response.json();
            if (payload.stock_status && this.productCatalog[productId]) {
                this.productCatalog[productId].stock_status = payload.stock_status;
            }
            if (!response.ok || !payload.can_order) throw new Error(payload.message || 'No hay unidades suficientes para esa cantidad.');
            this.quantities[productId] = quantity;
        } catch (error) {
            this.stockErrors[productId] = error.message || 'No pudimos comprobar el inventario.';
        } finally {
            this.checkingStock[productId] = false;
        }
    },

    get cartItems() {
        return Object.entries(this.quantities)
            .filter(([, quantity]) => quantity > 0)
            .map(([id, quantity]) => ({ ...this.productCatalog[id], quantity: Number(quantity) }))
            .filter((product) => product.id);
    },

    get cartCount() {
        return this.cartItems.reduce((sum, item) => sum + item.quantity, 0);
    },

    get checkingAnyStock() {
        return Object.values(this.checkingStock).some(Boolean);
    },

    get estimatedTotal() {
        return this.cartItems.reduce((sum, item) => sum + Number(item.price) * item.quantity, 0);
    },

    money(amount) {
        return new Intl.NumberFormat('es-EC', { style: 'currency', currency: 'USD' }).format(amount);
    },

    async submitOrder() {
        if (this.cartItems.length === 0 || this.sending || this.checkingAnyStock) return;
        this.sending = true;
        this.error = '';
        this.pendingIdempotencyKey ??= crypto.randomUUID();
        try {
            const response = await fetch(`/api/public/restaurants/${encodeURIComponent(this.slug)}/orders`, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'Idempotency-Key': this.pendingIdempotencyKey,
                },
                body: JSON.stringify({
                    customer_name: this.customerName,
                    customer_phone: this.customerPhone,
                    customer_email: this.customerEmail || null,
                    payment_method: this.paymentMethod,
                    items: this.cartItems.map(({ id, quantity }) => ({ product_id: id, quantity })),
                }),
            });
            const payload = await response.json();
            if (!response.ok) {
                if (response.status === 422 && payload.errors) throw new Error(Object.values(payload.errors).flat().join(' '));
                if (response.status === 429) throw new Error('Recibimos muchas solicitudes. Espera un momento e intentalo de nuevo.');
                if (response.status === 409 && Number.isInteger(payload.product_id) && Number.isInteger(payload.available)) {
                    this.quantities[payload.product_id] = Math.min(this.quantity(payload.product_id), payload.available);
                    const product = this.productCatalog[payload.product_id];
                    if (product) product.stock_status = payload.available === 0 ? 'agotado' : payload.available <= 5 ? 'ultimas_unidades' : 'disponible';
                }
                throw new Error(payload.message || 'No pudimos enviar tu pedido. Intentalo de nuevo.');
            }
            this.receipt = payload.order_number;
            this.pendingIdempotencyKey = null;
            this.receiptPaymentMethod = payload.payment_method;
            this.receiptPaymentStatus = payload.payment_status;
            this.trackingError = '';
            this.refreshPaymentStatus();
            this.quantities = {};
            this.cartOpen = false;
        } catch (error) {
            this.error = error.message || 'No pudimos enviar tu pedido. Revisa tu conexion e intentalo de nuevo.';
        } finally {
            this.sending = false;
        }
    },

    async refreshPaymentStatus() {
        if (!this.receipt || this.trackingLoading) return;
        this.trackingLoading = true;
        this.trackingError = '';
        try {
            const response = await fetch(`/api/public/restaurants/${encodeURIComponent(this.slug)}/orders/${encodeURIComponent(this.receipt)}`, {
                headers: { Accept: 'application/json' },
            });
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.message || 'No pudimos consultar el pago.');
            this.receiptPaymentMethod = payload.payment_method;
            this.receiptPaymentStatus = payload.payment_status;
        } catch (error) {
            this.trackingError = error.message || 'No pudimos consultar el pago.';
        } finally {
            this.trackingLoading = false;
        }
    },

    startAnotherOrder() {
        this.receipt = null;
        this.customerName = '';
        this.customerPhone = '';
        this.customerEmail = '';
        this.paymentMethod = 'efectivo';
        this.receiptPaymentMethod = null;
        this.receiptPaymentStatus = null;
        this.trackingError = '';
        this.error = '';
    },
}));

window.Alpine = Alpine;
Alpine.start();
