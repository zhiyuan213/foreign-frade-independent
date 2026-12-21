(() => {
    const end = window.OZ_STORE?.offerEnd;
    if (!end) return;
    const root = document.getElementById('root');
    if (!root) return;
    const serverStart = window.OZ_STORE.offerNow;
    const started = performance.now();
    let timer;
    function showOffer() {
        if (end <= serverStart || typeof HTMLDialogElement === 'undefined') return;
        const sessionKey = 'oz-bogo-popup';
        try {
            if (sessionStorage.getItem(sessionKey) === String(end)) return;
        } catch { /* The offer still works when browser storage is disabled. */ }

        const dialog = document.createElement('dialog');
        dialog.className = 'oz-bogo-dialog';
        dialog.setAttribute('aria-labelledby', 'oz-bogo-title');
        dialog.innerHTML = `
            <div class="oz-bogo-card">
                <button type="button" class="oz-bogo-close" aria-label="Close offer">×</button>
                <img class="oz-bogo-image" alt="" width="480" height="480">
                <h2 id="oz-bogo-title">Unlock Your<br>Buy 1 Get 1 Offer</h2>
                <p>Get one free box for every box you buy.</p>
                <a class="oz-bogo-shop" href="#product">Claim my offer</a>
                <button type="button" class="oz-bogo-dismiss">Continue browsing</button>
            </div>`;
        dialog.querySelector('img').src = window.OZ_STORE.assetUrl + 'images/kamagra-pack-perf-480.webp';
        dialog.querySelectorAll('button, a').forEach(control =>
            control.addEventListener('click', () => dialog.close()));
        dialog.addEventListener('click', event => {
            if (event.target === dialog) dialog.close();
        });
        dialog.addEventListener('close', () => dialog.remove(), { once: true });
        document.body.append(dialog);
        dialog.showModal();
        try { sessionStorage.setItem(sessionKey, String(end)); } catch { /* Optional persistence. */ }
    }

    function mount() {
        const bar = root.querySelector('.topbar');
        if (!bar || bar.querySelector('.oz-bogo-banner')) return;
        const banner = document.createElement('a');
        banner.className = 'oz-bogo-banner';
        banner.href = '#product';
        const heading = document.createElement('strong');
        heading.textContent = 'Buy 1 Get 1 Free Sale Ends In';
        banner.append(heading);
        const clock = document.createElement('span');
        clock.className = 'oz-bogo-clock';
        clock.setAttribute('role','timer');
        const values = ['HRS','MIN','SEC'].map(unit => {
            const box = document.createElement('span');
            const value = document.createElement('b');
            const label = document.createElement('small');
            label.textContent = unit;
            box.append(value,label);
            clock.append(box);
            return value;
        });
        banner.append(clock);
        bar.append(banner);
        function tick() {
            const remaining = Math.max(0, end - serverStart - Math.floor((performance.now()-started)/1000));
            if (!remaining) { clearInterval(timer); location.reload(); return; }
            [Math.floor(remaining/3600),Math.floor(remaining/60)%60,remaining%60].forEach((n,i) => {
                const text = String(n).padStart(2,'0');
                if(values[i].textContent !== text) values[i].textContent = text;
            });
        }
        clearInterval(timer);
        timer = setInterval(tick,1000);
        tick();
        showOffer();
    }
    const observer = new MutationObserver(() => {
        if (root.querySelector('.topbar')) { observer.disconnect(); mount(); }
    });
    observer.observe(root,{childList:true,subtree:true});
    if (root.querySelector('.topbar')) { observer.disconnect(); mount(); }
})();
