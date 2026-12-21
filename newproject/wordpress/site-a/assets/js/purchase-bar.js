/* Delegate to the existing React purchase action; never duplicate cart requests. */
(() => {
  const t = window.ozTranslate || (s => s);
  let bar, button, price;
  let pending = false;
  // feature-gallery keeps trust under .gallery; purchase-first expects it after actions (order:8).
  const placeTrustStrip = () => {
    const info = document.querySelector('#root .product-info');
    const trust = document.querySelector('#root .gallery > .trust-strip');
    if (!info || !trust || trust.parentElement === info) return;
    const actions = info.querySelector('.actions');
    if (actions && actions.nextSibling) info.insertBefore(trust, actions.nextSibling);
    else info.appendChild(trust);
  };
  let heroSound;
  const updateHeroVideo = () => {
    const sources = window.ozHeroVideoSources;
    if (!sources) return;
    const hero = document.querySelector('#root main > .hero');
    if (heroSound && !hero?.contains(heroSound.video)) {
      heroSound.startup.abort();
      heroSound.button.remove();
      heroSound.video.pause();
      heroSound = null;
    }
    if (!hero) return;
    if (hero.querySelector('.hero-background-video')) return;
    const video = document.createElement('video');
    video.className = 'hero-background-video';
    video.setAttribute('aria-hidden', 'true');
    video.autoplay = true;
    video.preload = "auto";
    video.playsInline = true;
    video.defaultMuted = true;
    video.muted = true;
    const startup = new AbortController();
    video.addEventListener('playing', () => {
      startup.abort();
      video.classList.add('is-playing');
    }, {once: true});
    video.addEventListener('error', () => video.classList.remove('is-playing'));
    if (sources.mobile) {
      const mobile = document.createElement('source');
      mobile.media = '(max-width: 600px)';
      mobile.src = sources.mobile;
      video.append(mobile);
    }
    const desktop = document.createElement('source');
    desktop.src = sources.desktop;
    video.append(desktop);
    const sound = document.createElement('button');
    sound.type = 'button';
    sound.className = 'contact-icon hero-sound';
    sound.setAttribute('aria-label', t('Video sound'));
    sound.innerHTML = '<svg viewBox="0 0 24 24" width="16.8" height="16.8" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9h4l5-4v14l-5-4H3z"/><path class="sound-off" d="m16 10 5 5m0-5-5 5"/><path class="sound-on" d="M15 8a6 6 0 0 1 0 8m3-11a10 10 0 0 1 0 14"/></svg>';
    const syncSound = () => {
      sound.setAttribute('aria-pressed', String(!video.muted));
      sound.title = t(video.muted ? 'Turn sound on' : 'Mute video');
    };
    syncSound();
    video.addEventListener('volumechange', syncSound);
    sound.addEventListener('click', () => {
      video.muted = !video.muted;
      syncSound();
      if (!video.muted && video.paused) {
        video.play().catch(() => { video.muted = true; });
      }
    });
    hero.prepend(video);
    heroSound = {button: sound, video, startup};
    video.addEventListener('ended', () => {
      video.muted = true;
      syncSound();
      video.loop = true;
      video.currentTime = 0;
      video.play().catch(() => video.classList.remove('is-playing'));
    }, {once: true});
    // Retry only until the first frame plays, including after a background tab opens.
    const start = () => {
      if (video.paused && video.isConnected && !document.hidden) {
        video.play().catch(() => { /* Leave the poster visible until the next gesture. */ });
      }
    };
    for (const event of ['visibilitychange', 'click', 'keydown']) {
      document.addEventListener(event, start, {signal: startup.signal, capture: true});
    }
    start();
  };
  // Hero shortcuts delegate selection to the existing catalogue.
  const desktop = matchMedia('(min-width: 961px)');
  function syncDesktopNav(products) {
    const nav = document.querySelector('#root .header-inner nav.nav');
    if (!nav) return;
    let links = nav.querySelectorAll('a[data-oz-choice]');
    if (!desktop.matches) {
      links.forEach(link => link.remove());
      if (links.length) nav.classList.remove('oz-catalog-nav');
      return;
    }
    if (!links.length) {
      const items = document.createDocumentFragment();
      products.forEach((product, index) => {
        const name = product.querySelector('.oz-product-name').firstChild.textContent.trim();
        const link = document.createElement('a');
        link.dataset.ozChoice = ['ka', 'super', 'love'][index];
        link.textContent = name.replace(/ Oral Jelly$/i, '');
        link.href = '?jelly=' + link.dataset.ozChoice;
        link.onclick = event => {
          if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
          event.preventDefault();
          const target = document.querySelectorAll('#product .oz-product-buttons button')[index];
          if (!target || target.disabled) return;
          target.click();
          const url = new URL(location.href);
          url.searchParams.set('jelly', link.dataset.ozChoice);
          history.replaceState(history.state, '', url);
        };
        items.append(link);
      });
      nav.prepend(items);
      nav.classList.add('oz-catalog-nav');
      links = nav.querySelectorAll('a[data-oz-choice]');
    }
    links.forEach((link, index) => {
      link.setAttribute('aria-current', products[index].getAttribute('aria-pressed'));
    });
  }
  let pendingHeroChoice;
  const syncHeroRange = () => {
    const title = document.querySelector('#root main > .hero .hero-grid h1');
    const products = document.querySelectorAll('#product .oz-product-buttons button');
    if (!title || products.length !== 3) return;
    syncDesktopNav(products);
    let range = title.parentElement.querySelector('.oz-hero-range');
    if (!range) {
      range = document.createElement('div');
      range.className = 'oz-hero-range';
      range.setAttribute('role', 'group');
      range.setAttribute('aria-label', t('Choose a product'));
      products.forEach((product, index) => {
        const card = document.createElement('button');
        card.type = 'button';
        const name = product.querySelector('.oz-product-name').firstChild.textContent.trim();
        const ladies = /lovegra/i.test(name);
        if (ladies) card.classList.add('oz-hero-ladies');
        card.setAttribute('aria-label', ladies ? 'For Ladies — ' + name : name);
        const pack = product.querySelector('.oz-product-thumb img')?.cloneNode();
        if (pack) {
          pack.alt = '';
          pack.loading = 'eager';
          card.append(pack);
        }
        card.append(ladies ? 'For Ladies' : name.replace(/ Oral Jelly$/i, ''));
        card.onclick = () => {
          // Paint the selection before the catalogue rebuilds the gallery.
          pendingHeroChoice = card;
          for (const option of range.children) {
            option.setAttribute('aria-pressed', String(option === card));
          }
          requestAnimationFrame(() => requestAnimationFrame(() => {
            if (pendingHeroChoice !== card) return;
            pendingHeroChoice = null;
            if (card.isConnected) {
              document.querySelectorAll('#product .oz-product-buttons button')[index]?.click();
            }
            schedule();
          }));
        };
        range.append(card);
      });
      title.parentElement.prepend(range);
    }
    if (pendingHeroChoice) return;
    products.forEach((product, index) => {
      const pressed = product.getAttribute('aria-pressed');
      if (range.children[index].getAttribute('aria-pressed') !== pressed) {
        range.children[index].setAttribute('aria-pressed', pressed);
      }
    });
  };
  const update = () => {
    syncHeroRange();
    pending = false;
    updateHeroVideo();
    const icons = document.querySelector('#root .contact-dock .contact-icons');
    if (heroSound && icons && icons.firstElementChild !== heroSound.button) {
      icons.prepend(heroSound.button);
    }
    placeTrustStrip();
    const action = document.querySelector('#root .product-info .actions .btn-ghost');
    if (!action) return;
    if (!bar) {
      bar = document.createElement('aside');
      bar.className = 'purchase-bar';
      bar.setAttribute('aria-label', t('Selected order'));
      bar.innerHTML = '<div><small></small><strong></strong></div><button type="button"></button>';
      bar.querySelector('small').textContent = t('Order total');
      bar.querySelector('button').textContent = t('Buy now');
      bar.hidden = true;
      document.body.append(bar);
      button = bar.querySelector('button'); price = bar.querySelector('strong');
      button.addEventListener('click', () => {
        const current = document.querySelector('#root .product-info .actions .btn-ghost');
        if (current && !current.disabled) current.click();
      });
    }
    const bounds = action.getBoundingClientRect();
    // Only after the primary Buy Now has scrolled above the viewport — not while it is still below the fold (upper half / hero).
    const scrolledPastBuy = bounds.bottom < 0;
    const visible = matchMedia('(max-width:600px)').matches && scrolledPastBuy && !document.querySelector('.drawer.open, .overlay.show, .overlay.open');
    bar.hidden = !visible;
    document.body.classList.toggle('purchase-bar-active', visible);
    price.textContent = document.querySelector('.product-info .price-row .price')?.textContent || '';
    button.disabled = action.disabled;
    button.textContent = action.disabled ? t('Please wait…') : t('Buy now');
  };
  const schedule = () => { if (!pending) { pending = true; requestAnimationFrame(update); } };
  new MutationObserver(schedule).observe(document.getElementById('root'), {subtree:true,childList:true,characterData:true,attributes:true,attributeFilter:['class','disabled']});
  addEventListener('scroll',schedule,{passive:true});addEventListener('resize',schedule);schedule();
})();
