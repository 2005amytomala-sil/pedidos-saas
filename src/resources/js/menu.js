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
    customerName: '',
    customerPhone: '',
    loading: true,
    loadingMore: false,
    sending: false,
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

    changeQuantity(productId, amount) {
        this.quantities[productId] = Math.max(0, this.quantity(productId) + amount);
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

    get estimatedTotal() {
        return this.cartItems.reduce((sum, item) => sum + Number(item.price) * item.quantity, 0);
    },

    money(amount) {
        return new Intl.NumberFormat('es-EC', { style: 'currency', currency: 'USD' }).format(amount);
    },

    async submitOrder() {
        if (this.cartItems.length === 0 || this.sending) return;
        this.sending = true;
        this.error = '';
        try {
            const response = await fetch(`/api/public/restaurants/${encodeURIComponent(this.slug)}/orders`, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    customer_name: this.customerName,
                    customer_phone: this.customerPhone,
                    items: this.cartItems.map(({ id, quantity }) => ({ product_id: id, quantity })),
                }),
            });
            const payload = await response.json();
            if (!response.ok) {
                if (response.status === 422 && payload.errors) throw new Error(Object.values(payload.errors).flat().join(' '));
                if (response.status === 429) throw new Error('Recibimos muchas solicitudes. Espera un momento e intentalo de nuevo.');
                throw new Error(payload.message || 'No pudimos enviar tu pedido. Intentalo de nuevo.');
            }
            this.receipt = payload.order_number;
            this.quantities = {};
            this.cartOpen = false;
        } catch (error) {
            this.error = error.message || 'No pudimos enviar tu pedido. Revisa tu conexion e intentalo de nuevo.';
        } finally {
            this.sending = false;
        }
    },

    startAnotherOrder() {
        this.receipt = null;
        this.customerName = '';
        this.customerPhone = '';
        this.error = '';
    },
}));

window.Alpine = Alpine;
Alpine.start();
