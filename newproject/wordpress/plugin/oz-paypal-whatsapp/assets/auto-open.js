(function () {
  const link = document.querySelector('.oz-paypal-whatsapp__action');
  if (!link) return;

  const sessionKey = 'oz-paypal-whatsapp-opened:' + window.location.pathname;
  try {
    if (sessionStorage.getItem(sessionKey)) return;
  } catch {
    // WhatsApp can still open when browser storage is unavailable.
  }

  function rememberOpen() {
    try {
      sessionStorage.setItem(sessionKey, '1');
    } catch {}
  }

  const timer = window.setTimeout(function () {
    rememberOpen();
    // Keep the order confirmation in its own tab for the return trip.
    window.open(link.href, '_blank', 'noopener,noreferrer');
  }, 2000);

  link.addEventListener('click', function () {
    window.clearTimeout(timer);
    rememberOpen();
  }, { once: true });
}());
