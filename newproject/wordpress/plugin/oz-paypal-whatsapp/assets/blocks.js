(function () {
  var registry = window.wc && window.wc.wcBlocksRegistry;
  var settings = window.wc && window.wc.wcSettings;
  var element = window.wp && window.wp.element;
  if (!registry || !settings || !element) return;
  var data = settings.getSetting('oz_paypal_whatsapp_data', {});
  var el = element.createElement;
  function Content() {
    return el('p', { style: { paddingInlineStart: '40px', fontWeight: 700 } }, 'Tap "Buy now" below to get a PayPal link.');
  }
  registry.registerPaymentMethod({
    name: 'oz_paypal_whatsapp',
    label: el('span', null, data.title || 'PayPal'),
    content: el(Content), edit: el(Content),
    canMakePayment: function () { return !!data.url; },
    ariaLabel: data.title || 'PayPal',
    supports: { features: data.supports || ['products'] }
  });
}());
