(function () {
  var gate = document.getElementById('age-gate');
  var yes = document.getElementById('age-yes');
  if (gate && sessionStorage.getItem('oz-sk-age-ok') === '1') {
    gate.hidden = true;
  }
  if (yes && gate) {
    yes.addEventListener('click', function () {
      sessionStorage.setItem('oz-sk-age-ok', '1');
      gate.hidden = true;
    });
  }

  var tabs = Array.prototype.slice.call(document.querySelectorAll('[data-sk-tab]'));
  var panels = Array.prototype.slice.call(document.querySelectorAll('[data-sk-panel]'));

  function activate(tabKey) {
    tabs.forEach(function (btn) {
      var on = btn.getAttribute('data-sk-tab') === tabKey;
      btn.classList.toggle('is-active', on);
      btn.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    panels.forEach(function (panel) {
      var on = panel.getAttribute('data-sk-panel') === tabKey;
      panel.classList.toggle('is-active', on);
      if (on) {
        panel.removeAttribute('hidden');
      } else {
        panel.setAttribute('hidden', '');
      }
    });
    filterSearch();
  }

  tabs.forEach(function (btn) {
    btn.addEventListener('click', function () {
      activate(btn.getAttribute('data-sk-tab'));
    });
  });

  var search = document.getElementById('sk-product-search');
  var searchBtn = document.getElementById('sk-search-btn');

  function filterSearch() {
    if (!search) return;
    var q = search.value.trim().toLowerCase();
    var active = document.querySelector('.sk-panel.is-active') || document.querySelector('.sk-panel:not([hidden])');
    if (!active) return;
    Array.prototype.forEach.call(active.querySelectorAll('.sk-card'), function (card) {
      var name = (card.getAttribute('data-name') || '').toLowerCase();
      var match = q.length === 0 || name.indexOf(q) !== -1;
      if (!match) {
        card.hidden = true;
        return;
      }
      if (card.classList.contains('is-extra') && !active.classList.contains('is-expanded')) {
        card.hidden = true;
        return;
      }
      card.hidden = false;
    });
  }

  if (search) {
    search.addEventListener('input', filterSearch);
  }
  if (searchBtn && search) {
    searchBtn.addEventListener('click', function () {
      filterSearch();
      var goods = document.getElementById('goods');
      if (goods) goods.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
  }

  document.querySelectorAll('[data-sk-view-all]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var panel = btn.closest('.sk-panel');
      if (!panel) return;
      panel.classList.add('is-expanded');
      Array.prototype.forEach.call(panel.querySelectorAll('.sk-card.is-extra'), function (card) {
        card.hidden = false;
      });
      btn.hidden = true;
      filterSearch();
    });
  });

  // Dispatch carousel
  document.querySelectorAll('[data-dispatch-track]').forEach(function (track) {
    var section = track.closest('.sk-dispatches');
    if (!section) return;
    var prev = section.querySelector('[data-dispatch-prev]');
    var next = section.querySelector('[data-dispatch-next]');
    var step = function () {
      return Math.max(240, Math.floor(track.clientWidth * 0.8));
    };
    if (prev) prev.addEventListener('click', function () { track.scrollBy({ left: -step(), behavior: 'smooth' }); });
    if (next) next.addEventListener('click', function () { track.scrollBy({ left: step(), behavior: 'smooth' }); });
  });

  // Native modal keeps keyboard focus inside and restores it when closed.
  document.querySelectorAll('[data-dispatch-lightbox]').forEach(function (dialog) {
    if (typeof dialog.showModal !== 'function') return;
    var section = dialog.closest('.sk-dispatches');
    var full = dialog.querySelector('[data-dispatch-full]');
    var caption = dialog.querySelector('[data-dispatch-caption]');
    section.querySelectorAll('[data-dispatch-zoom]').forEach(function (link) {
      link.addEventListener('click', function (event) {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        var image = link.querySelector('img');
        full.src = link.href;
        full.alt = image.alt;
        caption.textContent = image.alt;
        dialog.showModal();
        document.documentElement.classList.add('sk-dispatch-modal-open');
      });
    });
    dialog.querySelector('[data-dispatch-close]').addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('click', function (event) {
      var rect = dialog.getBoundingClientRect();
      if (event.target === dialog && (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom)) dialog.close();
    });
    dialog.addEventListener('close', function () {
      document.documentElement.classList.remove('sk-dispatch-modal-open');
    });
  });

  // PDP gallery
  var gallery = document.querySelector('[data-gallery]');
  if (gallery) {
    var main = gallery.querySelector('[data-gallery-main]');
    var thumbs = Array.prototype.slice.call(gallery.querySelectorAll('[data-gallery-thumb]'));
    var index = 0;

    function show(i) {
      if (!thumbs.length || !main) return;
      index = (i + thumbs.length) % thumbs.length;
      var thumb = thumbs[index];
      var full = thumb.getAttribute('data-full');
      if (full) {
        // WordPress adds srcset/sizes; they outrank src, so clear them
        // before swapping or the stage image never changes.
        main.removeAttribute('srcset');
        main.removeAttribute('sizes');
        main.setAttribute('src', full);
      }
      thumbs.forEach(function (t, n) {
        var on = n === index;
        t.classList.toggle('is-active', on);
        t.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
    }

    thumbs.forEach(function (thumb, i) {
      thumb.addEventListener('click', function () {
        show(i);
      });
    });
    var prev = gallery.querySelector('[data-gallery-prev]');
    var next = gallery.querySelector('[data-gallery-next]');
    if (prev) prev.addEventListener('click', function () { show(index - 1); });
    if (next) next.addEventListener('click', function () { show(index + 1); });
  }

  // PDP qty + bundles
  var pdp = document.querySelector('[data-sk-pdp]');
  var syncBundleFromQty = function () {};

  document.querySelectorAll('[data-qty]').forEach(function (wrap) {
    var input = wrap.querySelector('[data-qty-input]');
    var minus = wrap.querySelector('[data-qty-minus]');
    var plus = wrap.querySelector('[data-qty-plus]');
    if (!input) return;
    function clamp(n) {
      var min = parseInt(input.min || '1', 10) || 1;
      var max = parseInt(input.max || '99', 10) || 99;
      return Math.min(max, Math.max(min, n));
    }
    function write(n) {
      var v = clamp(n);
      input.value = String(v);
      if (minus) minus.disabled = v <= (parseInt(input.min || '1', 10) || 1);
      if (plus) plus.disabled = v >= (parseInt(input.max || '99', 10) || 99);
      syncBundleFromQty();
    }
    write(parseInt(input.value || '1', 10) || 1);
    if (minus) minus.addEventListener('click', function () { write((parseInt(input.value, 10) || 1) - 1); });
    if (plus) plus.addEventListener('click', function () { write((parseInt(input.value, 10) || 1) + 1); });
    input.addEventListener('change', function () { write(parseInt(input.value, 10) || 1); });
  });

  if (pdp) {
    var unit = parseFloat(pdp.getAttribute('data-unit-price') || '0') || 0;
    var currency = pdp.getAttribute('data-currency') || '$';
    var priceEl = pdp.querySelector('[data-pdp-price]');
    var qtyInput = pdp.querySelector('[data-qty-input]');
    var bundles = Array.prototype.slice.call(pdp.querySelectorAll('[data-bundle]'));

    function formatMoney(n) {
      return currency + n.toFixed(2);
    }

    syncBundleFromQty = function () {
      if (!qtyInput) return;
      var q = parseInt(qtyInput.value, 10) || 1;
      var match = null;
      bundles.forEach(function (b) {
        var bq = parseInt(b.getAttribute('data-qty'), 10) || 1;
        if (bq === q) match = b;
      });
      bundles.forEach(function (b) {
        var on = b === match;
        b.classList.toggle('is-selected', on);
        b.setAttribute('aria-checked', on ? 'true' : 'false');
        var sel = b.querySelector('.sk-bundle-selected');
        if (on && !sel) {
          var span = document.createElement('span');
          span.className = 'sk-bundle-selected';
          span.textContent = window.ozTranslate ? window.ozTranslate('Selected') : 'Selected';
          b.appendChild(span);
        } else if (!on && sel) {
          sel.remove();
        }
      });
      if (priceEl && unit > 0) {
        var save = match ? (parseFloat(match.getAttribute('data-save') || '0') || 0) : 0;
        var rate = 1 - save / 100;
        var total = unit * rate * q;
        priceEl.textContent = formatMoney(total);
      }
    };

    bundles.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var q = parseInt(btn.getAttribute('data-qty'), 10) || 1;
        if (qtyInput) {
          qtyInput.value = String(q);
        }
        syncBundleFromQty();
      });
    });

    syncBundleFromQty();
  }
})();
