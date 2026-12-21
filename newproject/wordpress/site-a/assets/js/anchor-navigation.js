/* Smooth, interruptible scrolling for deliberate same-page navigation. */
(() => {
  let frame = 0;
  const stop = () => cancelAnimationFrame(frame);
  ['wheel', 'touchstart', 'pointerdown', 'keydown'].forEach(type =>
    window.addEventListener(type, stop, { passive: true }));
  document.addEventListener('click', event => {
    const link = event.target.closest('a[href]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
    const url = new URL(link.href, location.href);
    if (url.origin !== location.origin || url.pathname !== location.pathname || url.search !== location.search || !url.hash) return;
    let target;
    try { target = document.getElementById(decodeURIComponent(url.hash.slice(1))); } catch { return; }
    if (!target) return;
    event.preventDefault();
    stop();
    // Wait for the mobile navigation to close before measuring its destination.
    frame = requestAnimationFrame(() => {
      const start = window.scrollY;
      const mobileShop = target.id === 'product' && matchMedia('(max-width: 600px)').matches;
      const landing = (mobileShop && (
        target.querySelector('.feature-gallery-view') ||
        target.querySelector('.gallery-main') ||
        target.querySelector('#buy')
      )) || target.querySelector(':scope > .container') || target;
      const destination = () => {
        const header = document.querySelector('.sticky-chrome') || document.querySelector('.site-header');
        const style = header && getComputedStyle(header);
        const inset = style && ['sticky', 'fixed'].includes(style.position)
          ? header.getBoundingClientRect().height + (parseFloat(style.top) || 0) : 0;
        return Math.max(0, Math.min(window.scrollY + landing.getBoundingClientRect().top - inset - 16,
          document.documentElement.scrollHeight - innerHeight));
      };
      const end = destination();
      const duration = matchMedia('(prefers-reduced-motion: reduce)').matches ? 180 : Math.min(800, 450 + Math.abs(end - start) * .06);
      const began = performance.now();
      if (location.hash !== url.hash) history.pushState(null, '', url.hash);
      const tick = now => {
        const progress = Math.min(1, (now - began) / duration);
        const eased = progress < .5 ? 4 * progress ** 3 : 1 - (-2 * progress + 2) ** 3 / 2;
        window.scrollTo({ top: start + (destination() - start) * eased, behavior: 'instant' });
        if (progress < 1) frame = requestAnimationFrame(tick);
        else {
          const hadTabindex = target.hasAttribute('tabindex');
          if (!hadTabindex) target.setAttribute('tabindex', '-1');
          target.focus({ preventScroll: true });
          if (!hadTabindex) target.addEventListener('blur', () => target.removeAttribute('tabindex'), { once: true });
        }
      };
      frame = requestAnimationFrame(tick);
    });
  });
})();
