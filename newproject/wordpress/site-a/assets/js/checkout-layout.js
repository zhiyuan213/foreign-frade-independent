jQuery(function ($) {
    const form = document.querySelector('form.checkout');
    if (!form) return;
    const summary = form.querySelector('#order_review');
    const trust = document.querySelector('.oz-trust-entry');
    if (trust) summary.append(trust);
    const note = form.querySelector('.woocommerce-additional-fields__field-wrapper');
    if (note && note.querySelector('#order_comments')) {
        const details = document.createElement('details');
        const label = document.createElement('summary');
        label.textContent = note.querySelector('label')?.textContent || 'Order notes';
        details.append(label);
        note.before(details);
        details.append(note);
    }
    const brands = document.createElement('div');
    brands.className = 'oz-checkout-brands';
    summary.append(brands);
    function renderBrands() {
        const images = new Map();
        form.querySelectorAll('#payment .oz-payment-brand').forEach(image => images.set(image.src, image));
        brands.replaceChildren();
        if (!images.size) return;
        const heading = document.createElement('strong');
        heading.textContent = 'Payment options';
        brands.append(heading, ...Array.from(images.values(), image => image.cloneNode()));
    }
    renderBrands();
    $(document.body).on('updated_checkout', renderBrands);

    const status = document.createElement('p');
    status.setAttribute('role', 'status');
    status.className = 'oz-cart-status';
    summary.prepend(status);
    let busy = false;
    $(form).on('keydown', '.oz-discount input', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            this.nextElementSibling.click();
        }
    });
    $(form).on('click', '.oz-quantity button, .oz-discount button, .oz-remove-item', async function (event) {
        event.preventDefault();
        if (busy) return;
        const counter = this.closest('.oz-quantity');
        const input = this.closest('.oz-discount')?.querySelector('input');
        if (input && !input.value.trim()) { input.focus(); return; }
        let action, data;
        if (counter) {
            action = 'update-item';
            data = { key: counter.dataset.key, quantity: Number(this.dataset.quantity) };
        } else if (input) {
            action = 'apply-coupon';
            data = { code: input.value.trim() };
        } else {
            action = 'remove-item';
            data = { key: this.dataset.key };
        }
        busy = true;
        $(summary).block({ message: null, overlayCSS: { background: '#fff', opacity: 0.55 } });
        status.textContent = '';
        try {
            const url = new URL(ozCheckoutLayout.cart);
            if (url.searchParams.has('rest_route')) url.searchParams.set('rest_route', url.searchParams.get('rest_route') + action);
            else url.pathname += action;
            const response = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Nonce: ozCheckoutLayout.nonce }, body: JSON.stringify(data) });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'Unable to update your cart.');
            ozCheckoutLayout.nonce = response.headers.get('Nonce') || ozCheckoutLayout.nonce;
            if (action === 'remove-item' && result.items.length === 0) {
                window.location.assign(ozCheckoutLayout.cartPage);
                return;
            }
            $(document.body).trigger('update_checkout');
        } catch (error) {
            const message = new DOMParser().parseFromString(error.message, 'text/html');
            status.textContent = message.body.textContent;
        } finally {
            busy = false;
            $(summary).unblock();
        }
    });
});
