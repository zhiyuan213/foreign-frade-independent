(function () {
  'use strict';
  var widget = document.querySelector('.oz-whatsapp-help');
  if (!widget) return;
  var bubble = widget.querySelector('.oz-whatsapp-bubble');
  var close = widget.querySelector('.oz-whatsapp-close');
  var dismissed = false;
  var ready = false;
  var timer;
  function hide() { bubble.hidden = true; clearTimeout(timer); }
  function show() {
    if (!ready || dismissed || !document.body.classList.contains('home')) return;
    bubble.hidden = false;
    clearTimeout(timer);
    timer = setTimeout(hide, 8000);
  }
  if (document.body.classList.contains('home')) {
    var remaining = 10000;
    var started;
    var promptTimer;
    function updateCountdown() {
      if (document.hidden) {
        clearTimeout(promptTimer);
        if (started !== undefined) remaining -= performance.now() - started;
        started = undefined;
        return;
      }
      started = performance.now();
      promptTimer = setTimeout(function () {
        document.removeEventListener('visibilitychange', updateCountdown);
        ready = true;
        show();
      }, Math.max(0, remaining));
    }
    document.addEventListener('visibilitychange', updateCountdown);
    updateCountdown();
    close.addEventListener('click', function () { dismissed = true; hide(); });
    if (window.matchMedia('(hover: hover)').matches) {
      widget.addEventListener('mouseenter', show);
      widget.addEventListener('mouseleave', hide);
    }
  }
  document.addEventListener('click', function (event) {
    var link = event.target.closest('a[href*="wa.me/"]');
    if (!link || !event.isTrusted) return;
    window._paq = window._paq || [];
    window._paq.push(['trackEvent', 'Contact', 'WhatsApp', link.closest('.oz-whatsapp-help') ? 'Floating' : 'Page']);
  });
}());
