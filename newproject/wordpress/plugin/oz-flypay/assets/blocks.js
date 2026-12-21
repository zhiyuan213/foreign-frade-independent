(function () {
	var registerPaymentMethod = window.wc && window.wc.wcBlocksRegistry && window.wc.wcBlocksRegistry.registerPaymentMethod;
	var el = window.wp && window.wp.element && window.wp.element.createElement;
	if (!registerPaymentMethod || !el) {
		return;
	}
	var label = window.ozflyMode === 'live' ? 'FlyPay' : 'FlyPay (TEST)';
	var content = el('span', {}, label);
	registerPaymentMethod({
		name: 'oz_flypay',
		label: el('span', {}, label),
		ariaLabel: label,
		canMakePayment: function () { return true; },
		content: content,
		edit: content,
		supports: { features: ['products'] }
	});
})();
