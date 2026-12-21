(function () {
    const settings = window.wc.wcSettings.getSetting('ozpb_data', {});
    const el = window.wp.element.createElement;
    const content = function () { return el('p', {}, settings.description || ''); };
    window.wc.wcBlocksRegistry.registerPaymentMethod({
        name: 'ozpb', label: el('span', {}, settings.title || 'PayPal'),
        content: el(content), edit: el(content), canMakePayment: function () { return true; },
        ariaLabel: 'PayPal', supports: { features: settings.supports || ['products'] }
    });
}());
