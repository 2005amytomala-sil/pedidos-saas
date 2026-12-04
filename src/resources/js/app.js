import Alpine from 'alpinejs';

Alpine.data('publicRestaurantMenu', (slug) => ({
    slug,
    restaurant: null,
    products: [],
    quantities: {},
    customerName: '',
    customerPhone: '',
    loading: true,
    sending: false,
    error: '',
    receipt: null,

    async init() {
        try {
            const response = await fetch(`/api/public/restaurants/${encodeURIComponent(this.slug)}/menu`, {
                headers: { Accept: 'application/json' },
            });
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.message || 'No pudimos cargar el menú.');
            this.restaurant = payload.restaurant;
            this.products = payload.products;
        } catch (error) {
            this.error = error.message || 'No pudimos cargar el menú. Revisa tu conexión e inténtalo de nuevo.';
        } finally {
            this.loading = false;
        }
    },

    quantity(productId) {
        return this.quantities[productId] || 0;
    },

    changeQuantity(productId, amount) {
        this.quantities[productId] = Math.max(0, this.quantity(productId) + amount);
    },

    get cartItems() {
        return this.products
            .filter((product) => this.quantity(product.id) > 0)
            .map((product) => ({ ...product, quantity: this.quantity(product.id) }));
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
                if (response.status === 422 && payload.errors) {
                    throw new Error(Object.values(payload.errors).flat().join(' '));
                }
                if (response.status === 429) throw new Error('Recibimos muchas solicitudes. Espera un momento e inténtalo de nuevo.');
                throw new Error(payload.message || 'No pudimos enviar tu pedido. Inténtalo de nuevo.');
            }
            this.receipt = payload.order_number;
            this.quantities = {};
        } catch (error) {
            this.error = error.message || 'No pudimos enviar tu pedido. Revisa tu conexión e inténtalo de nuevo.';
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
