(() => {
    const name = 'camelpay_mastercard';
    const settings = wc.wcSettings.getSetting(name + '_data', {});
    const content = wp.element.createElement('span', null, settings.description);
    wc.wcBlocksRegistry.registerPaymentMethod({
        name,
        label: settings.title || 'FlyPay',
        ariaLabel: settings.title || 'FlyPay',
        content,
        edit: content,
        canMakePayment: () => true,
        supports: { features: ['products'] }
    });
})();
