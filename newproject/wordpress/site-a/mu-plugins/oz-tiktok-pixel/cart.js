(function (window, document) {
  'use strict';
  function isAdd(url) {
    try {
      var u = new URL(url, window.location.origin);
      return u.origin === window.location.origin && (u.pathname.indexOf('/wc/store/v1/cart/add-item') !== -1 || u.searchParams.get('wc-ajax') === 'add_to_cart');
    } catch (_) { return false; }
  }
  function clearPending() { document.cookie = 'oz_tiktok_cart=; Max-Age=0; Path=/; SameSite=Lax' + (window.location.protocol === 'https:' ? '; Secure' : ''); }
  function flush() {
    var entry = document.cookie.split('; ').find(function (c) { return c.indexOf('oz_tiktok_cart=') === 0; });
    if (!entry || !window.ttq || typeof window.ttq.track !== 'function') return;
    var pending;
    try { pending = JSON.parse(decodeURIComponent(entry.slice('oz_tiktok_cart='.length))); } catch (_) { return; }
    if (!Array.isArray(pending)) return;
    clearPending();
    pending.forEach(function (item) {
      if (!item || !Array.isArray(item.contents)) return;
      var contents = item.contents.filter(function (c) { return c && /^\d+$/.test(String(c.content_id)); }).map(function (c) { return {content_id:String(c.content_id),quantity:Math.max(1, Number(c.quantity) || 1),price:Number(c.price) || 0}; });
      if (contents.length) window.ttq.track('AddToCart', {contents:contents,content_type:'product',value:Number(item.value)||0,currency:String(item.currency||'').slice(0,3)});
    });
  }
  var original = window.fetch;
  window.ozSetTikTokConsent = function (granted) {
    if (!original || !window.ozTikTokConsent) return Promise.reject(new Error('Consent configuration unavailable'));
    var body = new URLSearchParams({action:'oz_tiktok_consent', nonce:window.ozTikTokConsent.nonce, consent:granted ? 'yes' : 'no'});
    return original.call(window, window.ozTikTokConsent.url, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:body.toString()})
      .then(function (r) { if (!r.ok) throw new Error('Consent update failed'); return r.json(); })
      .then(function (r) {
        if (!r.success) throw new Error('Consent update failed');
        if (!granted && window.ttq && typeof window.ttq.revokeConsent === 'function') window.ttq.revokeConsent();
        window.location.reload();
      });
  };
  if (window.ozTikTokConsent && window.ozTikTokConsent.consentManaged && typeof window.ozSetConsent === 'function') {
    var priorConsent = window.ozSetConsent;
    window.ozSetConsent = function (granted) {
      priorConsent.apply(this, arguments);
      return window.ozSetTikTokConsent(!!granted);
    };
  }
  if (original) window.fetch = function (input, init) {
    var url = typeof input === 'string' ? input : input.url;
    return original.apply(this, arguments).then(function (response) {
      if (!response.ok || !isAdd(url)) return response;
      var req;
      try { req = JSON.parse(init && init.body || '{}'); } catch (_) { req = {}; }
      if (!req.id || !response.clone || !window.ttq || typeof window.ttq.track !== 'function') { flush(); return response; }
      return response.clone().json().then(function (cart) {
        var product = (cart.items || []).find(function (i) { return String(i.id) === String(req.id); });
        if (!product || !product.prices) { flush(); return response; }
        var qty = Math.max(1, Number(req.quantity) || 1), prices = product.prices;
        var price = Number(prices.price) / Math.pow(10, Number(prices.currency_minor_unit));
        if (!Number.isFinite(price) || !prices.currency_code) { flush(); return response; }
        clearPending();
        window.ttq.track('AddToCart', {contents:[{content_id:String(product.id),quantity:qty,price:price}],content_type:'product',value:Math.round(price*qty*100)/100,currency:prices.currency_code});
        return response;
      }).catch(function () { flush(); return response; });
    });
  };
  function trackPack(button) {
    var group = button && button.closest('.packs[role="radiogroup"]');
    if (!group || !window.OZ_STORE || !Array.isArray(window.OZ_STORE.packs) || !window.ttq || typeof window.ttq.track !== 'function') return;
    var buttons = Array.prototype.slice.call(group.querySelectorAll('.pack[role="radio"]'));
    var pack = window.OZ_STORE.packs[buttons.indexOf(button)];
    if (!pack || !pack.productId || !Number.isFinite(Number(pack.price))) return;
    var price = Number(pack.price);
    window.ttq.track('ViewContent', {contents:[{content_id:String(pack.productId),quantity:1,price:price}],content_type:'product',value:price,currency:window.ozTikTokConsent.currency});
  }
  document.addEventListener('click', function (event) {
    var button = event.target.closest && event.target.closest('.packs .pack[role="radio"]');
    if (button) trackPack(button);
  });
  document.addEventListener('DOMContentLoaded', function () {
    var panel = document.getElementById('oz-tiktok-consent'), settings = document.getElementById('oz-tiktok-consent-settings');
    if (window.IntersectionObserver && window.MutationObserver) {
      var attached = false, observer;
      function observePacks() {
        var group = document.querySelector('.packs[role="radiogroup"]');
        if (!group || attached) return;
        attached = true;
        var visibility = new window.IntersectionObserver(function (entries) {
          if (!entries.some(function (e) { return e.isIntersecting; })) return;
          trackPack(group.querySelector('.pack[role="radio"][aria-checked="true"]'));
          visibility.disconnect();
        }, {threshold:0.25});
        visibility.observe(group);
        if (observer) observer.disconnect();
      }
      observer = new window.MutationObserver(observePacks);
      observer.observe(document.documentElement, {childList:true,subtree:true});
      observePacks();
    }
    if (settings && panel) settings.addEventListener('click', function () { panel.style.display = 'block'; });
    if (panel) panel.addEventListener('click', function (event) {
      var value = event.target.getAttribute('data-tiktok-consent');
      if (!value) return;
      window.ozSetTikTokConsent(value === 'yes').catch(function () { var e=document.getElementById('oz-tiktok-consent-error'); if(e) e.style.display='block'; });
    });
  });
  if (window.jQuery) window.jQuery(document).ajaxComplete(function (_event, xhr, settings) {
    if (xhr.status >= 200 && xhr.status < 300 && isAdd(settings.url)) flush();
  });
})(window, document);
