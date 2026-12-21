(function () {
  var KEY = 'oz-product';
  var JELLY = {kamagra: 'ka', lovegra: 'love', super: 'super'};

  function kindFrom(button) {
    var text = (button && button.textContent || '').toLowerCase();
    if (text.indexOf('lovegra') !== -1) return 'lovegra';
    if (text.indexOf('super') !== -1) return 'super';
    return 'kamagra';
  }

  function apply(kind) {
    var root = document.documentElement;
    if (kind === 'lovegra' || kind === 'super') root.dataset.ozProduct = kind;
    else delete root.dataset.ozProduct;
    try { sessionStorage.setItem(KEY, kind); } catch (e) {}
  }

  function stored() {
    try { return sessionStorage.getItem(KEY) || ''; } catch (e) { return ''; }
  }

  document.addEventListener('click', function (event) {
    var button = event.target.closest && event.target.closest('.oz-product-buttons button');
    if (!button || button.disabled) return;
    var kind = kindFrom(button);
    apply(kind);
    if (!event.isTrusted) return;
    var labels = {kamagra: 'Kamagra Oral Jelly', super: 'Super Kamagra Oral Jelly', lovegra: 'Lovegra Oral Jelly'};
    window._paq = window._paq || [];
    window._paq.push(['trackEvent', 'Product', 'Select', labels[kind]]);
    try {
      var url = new URL(window.location.href);
      url.searchParams.set('jelly', JELLY[kind] || kind);
      history.replaceState(history.state, '', url.href);
    } catch (e) {}

  }, true);

  var restored = false;
  function sync() {
    var group = document.querySelector('.oz-product-buttons');
    if (!group) return;
    var active = group.querySelector('button.is-active');
    if (!active) return;
    var want = stored();
    if (!restored && want && kindFrom(active) !== want) {
      var match = Array.prototype.find.call(group.querySelectorAll('button'), function (button) {
        return kindFrom(button) === want;
      });
      if (match) {
        if (match.disabled) return;
        restored = true;
        match.click();
        return;
      }
    }
    apply(kindFrom(active));
  }

  function bind(group) {
    if (group.dataset.ozThemeBound) return;
    group.dataset.ozThemeBound = '1';
    new MutationObserver(sync).observe(group, {
      subtree: true,
      attributes: true,
      attributeFilter: ['class', 'disabled']
    });
    sync();
  }

  function boot() {
    var group = document.querySelector('.oz-product-buttons');
    if (group) {
      bind(group);
      return;
    }
    var obs = new MutationObserver(function () {
      var found = document.querySelector('.oz-product-buttons');
      if (!found) return;
      obs.disconnect();
      bind(found);
    });
    obs.observe(document.documentElement, { childList: true, subtree: true });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();

  requestAnimationFrame(function () {
    requestAnimationFrame(function () {
      document.documentElement.classList.add('oz-theme-ready');
    });
  });
})();
