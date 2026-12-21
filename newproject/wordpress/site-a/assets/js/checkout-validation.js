/* Keep classic WooCommerce checkout errors beside their controls. */
jQuery(function ($) {
  const t = window.ozTranslate || (s => s);
  const form = document.querySelector('form.checkout');
  if (!form) return;
  let sequence = 0;
  const visible = el => el && el.getClientRects().length && !el.disabled;
  function clear(control) {
    const id = control.dataset.ozError;
    if (!id) return;
    document.getElementById(id)?.remove();
    const described = (control.getAttribute('aria-describedby') || '').split(/\s+/).filter(x => x && x !== id);
    if (described.length) control.setAttribute('aria-describedby', described.join(' '));
    else control.removeAttribute('aria-describedby');
    control.removeAttribute('aria-invalid');
    delete control.dataset.ozError;
    control.closest('.form-row')?.classList.remove('oz-field-error');
  }
  function error(control, message) {
    clear(control);
    const row = control.closest('.form-row') || control.parentElement;
    const note = document.createElement('p');
    note.id = 'oz-checkout-error-' + (++sequence);
    note.className = 'oz-inline-error';
    note.setAttribute('role', 'alert');
    note.textContent = message;
    row.append(note);
    row.classList.add('oz-field-error');
    control.dataset.ozError = note.id;
    control.setAttribute('aria-invalid', 'true');
    control.setAttribute('aria-describedby', [control.getAttribute('aria-describedby'), note.id].filter(Boolean).join(' '));
    return control;
  }
  function reveal(control) {
    if (!control) return;
    $('html, body').stop(true);
    const row = control.closest('.form-row') || control;
    let inset = 16;
    for (const el of [document.getElementById('wpadminbar'), document.querySelector('.sticky-chrome')]) {
      if (el && ['fixed', 'sticky'].includes(getComputedStyle(el).position)) inset = Math.max(inset, el.getBoundingClientRect().bottom + 16);
    }
    const focus = $(control).hasClass('select2-hidden-accessible') ? $(control).next('.select2').find('.select2-selection')[0] : control;
    focus?.focus({ preventScroll: true });
    window.scrollTo({ top: Math.max(0, scrollY + row.getBoundingClientRect().top - inset), behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
  }
  function preflight() {
    form.querySelectorAll('[data-oz-error]').forEach(clear);
    $(form).find('.input-text, select, input:checkbox').trigger('validate');
    let first = null;
    form.querySelectorAll('.form-row').forEach(row => {
      const control = row.querySelector('input:not([type="hidden"]), select, textarea');
      if (!control || !row.getClientRects().length || control.disabled) return;
      const terms = control.id === 'terms';
      const empty = control.type === 'checkbox' ? !control.checked : !control.value.trim();
      const invalid = (row.classList.contains('validate-required') && empty) || row.classList.contains('woocommerce-invalid') || (terms && empty);
      if (!invalid) return;
      const label = (row.querySelector('label')?.textContent || t('This field')).replace(/\*/g, '').trim();
      const message = terms ? t('Please read and accept the terms and conditions before placing your order.') : empty ? t('%s: please complete this required field.').replace('%s', label) : t('%s: please check the information entered.').replace('%s', label);
      const flagged = error(control, message);
      if (!first) first = flagged;
    });
    return first;
  }
  // Capture before WooCommerce starts its AJAX submission; valid forms pass through untouched.
  form.addEventListener('submit', event => {
    const first = preflight();
    if (!first) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    reveal(first);
  }, true);
  $(form).on('input.ozValidation change.ozValidation', 'input, select, textarea', function () { clear(this); });
  function locateServerErrors() {
    const group = form.querySelector('.woocommerce-NoticeGroup-checkout');
    if (!group) return null;
    let first = null;
    group.querySelectorAll('li').forEach(item => {
      const id = item.dataset.id || item.querySelector('a[href^="#"]')?.getAttribute('href')?.slice(1);
      let control = id && document.getElementById(id);
      if (control && !control.matches('input, select, textarea')) control = control.querySelector('input, select, textarea');
      if (!control && /terms|条款/i.test(item.textContent)) control = form.querySelector('#terms');
      if (control && form.contains(control)) {
        error(control, item.textContent.trim());
        item.hidden = true;
        if (!first) first = control;
      }
    });
    const remaining = [...group.querySelectorAll('li')].some(item => !item.hidden);
    group.hidden = !remaining && !!first;
    if (!group.hidden) {
      const payment = form.querySelector('#payment') || form.querySelector('#order_review');
      if (payment) payment.prepend(group);
      if (!first) first = group;
    }
    return first;
  }
  const originalScroll = $.scroll_to_notices;
  $.scroll_to_notices = function (element) {
    const target = locateServerErrors();
    if (target) return; // checkout_error runs after core's notice focus step.
    if (originalScroll) return originalScroll.apply(this, arguments);
  };
  $(document.body).on('checkout_error.ozValidation', () => {
    const target = locateServerErrors();
    if (target) reveal(target);
  });
});
