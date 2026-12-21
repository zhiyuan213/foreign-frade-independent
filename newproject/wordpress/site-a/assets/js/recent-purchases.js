(() => {
  const cfg = window.OZ_RECENT_PURCHASES;
  const records = cfg && Array.isArray(cfg.records) ? cfg.records : [];
  if (!records.length) return;

  const intervalMs = typeof cfg.intervalMs === 'number' && cfg.intervalMs > 0 ? cfg.intervalMs : 5000;
  const scrollMs = 1200;
  let index = 0;
  let aside = null;
  let viewport = null;
  let track = null;
  let timer = null;
  let observer = null;
  let watchdog = null;
  let swapping = false;
  let raf = 0;

  const boxesLabel = (n) => {
    const boxes = Math.max(1, Number(n) || 1);
    return boxes === 1 ? '1 box' : `${boxes} boxes`;
  };
  const line = (row) => `${row.region}'s ${row.maskedName} bought ${boxesLabel(row.boxes)} (${row.date})`;

  const easeOutCubic = (t) => 1 - Math.pow(1 - t, 3);

  const fillRow = (el, row) => {
    if (!el || !row) return;
    const flag = el.querySelector('.oz-recent-purchase__flag');
    const text = el.querySelector('.oz-recent-purchase__text');
    if (flag) flag.textContent = row.flag || '';
    if (text) text.textContent = line(row);
  };

  const makeRow = (row) => {
    const el = document.createElement('div');
    el.className = 'oz-recent-purchase__row';
    const flag = document.createElement('span');
    flag.className = 'oz-recent-purchase__flag';
    flag.setAttribute('aria-hidden', 'true');
    const text = document.createElement('p');
    text.className = 'oz-recent-purchase__text';
    el.append(flag, text);
    fillRow(el, row);
    return el;
  };

  const setY = (y) => {
    if (!track) return;
    track.style.transform = `translate3d(0, ${y}px, 0)`;
  };

  const show = (row) => {
    if (!track) return;
    if (raf) {
      cancelAnimationFrame(raf);
      raf = 0;
    }
    track.replaceChildren(makeRow(row));
    setY(0);
  };

  const animateScroll = (distance, duration, done) => {
    const start = performance.now();
    const tick = (now) => {
      const t = Math.min(1, (now - start) / duration);
      setY(-distance * easeOutCubic(t));
      if (t < 1) {
        raf = requestAnimationFrame(tick);
        return;
      }
      raf = 0;
      setY(-distance);
      done();
    };
    raf = requestAnimationFrame(tick);
  };

  const advance = () => {
    if (!track || !viewport || records.length < 2 || swapping) return;
    swapping = true;

    const current = records[index % records.length];
    const nextIndex = (index + 1) % records.length;
    const next = records[nextIndex];
    const rowHeight = viewport.clientHeight || 44;

    track.replaceChildren(makeRow(current), makeRow(next));
    setY(0);

    animateScroll(rowHeight, scrollMs, () => {
      // Seamlessly reset: make row0 match the visible row1, then snap Y→0 (same pixels).
      fillRow(track.children[0], next);
      setY(0);
      if (track.children[1]) track.removeChild(track.children[1]);
      index = nextIndex;
      swapping = false;
    });
  };

  const mount = () => {
    const info = document.querySelector('#root .product-info');
    const packLabel = document.querySelector('#root .product-info > .pack-label');
    if (!info || !packLabel) return false;
    if (info.querySelector('.oz-recent-purchase')) return true;

    aside = document.createElement('aside');
    aside.className = 'oz-recent-purchase';
    aside.setAttribute('aria-label', 'Recent purchase');
    aside.innerHTML = '<div class="oz-recent-purchase__viewport"><div class="oz-recent-purchase__track" aria-live="polite"></div></div>';
    viewport = aside.querySelector('.oz-recent-purchase__viewport');
    track = aside.querySelector('.oz-recent-purchase__track');
    show(records[0]);
    packLabel.insertAdjacentElement('beforebegin', aside);

    if (records.length > 1) {
      timer = window.setInterval(advance, intervalMs);
    }
    return true;
  };

  const stopWatching = () => {
    if (observer) {
      observer.disconnect();
      observer = null;
    }
    if (watchdog) {
      clearTimeout(watchdog);
      watchdog = null;
    }
  };

  if (mount()) {
    return;
  }

  const root = document.getElementById('root');
  if (!root) return;
  observer = new MutationObserver(() => {
    if (mount()) stopWatching();
  });
  observer.observe(root, { childList: true, subtree: true });
  watchdog = window.setTimeout(stopWatching, 8000);
})();
