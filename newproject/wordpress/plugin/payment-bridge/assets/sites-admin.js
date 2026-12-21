(() => {
    'use strict';
    const root = document.querySelector('.ozpb-sites');
    if (!root) return;
    const mode = root.querySelector('[data-routing-mode]');
    const syncMode = () => {
        if (!mode) return;
        root.querySelector('[data-manual-field]').hidden = mode.value !== 'manual';
        root.querySelector('[data-auto-hint]').hidden = mode.value !== 'auto';
    };
    if (mode) mode.addEventListener('change', syncMode);
    syncMode();
    root.querySelectorAll('[data-open-add]').forEach(link => link.addEventListener('click', () => {
        const panel = root.querySelector('#ozpb-site-add');
        panel.open = true;
        panel.querySelector('input[name="name"]').focus({preventScroll: true});
    }));
    root.querySelectorAll('form').forEach(form => form.addEventListener('submit', event => {
        if (form.getAttribute('aria-busy') === 'true') { event.preventDefault(); return; }
        form.setAttribute('aria-busy', 'true');
        const operation = form.querySelector('[name="operation"]').value;
        const labels = {check: '正在检测…', add: '正在配对…', 'pair-code': '正在生成…'};
        form.querySelectorAll('[type="submit"]').forEach(button => {
            button.dataset.originalLabel = button.value;
            button.value = labels[operation] || '正在保存…';
            button.disabled = true;
        });
    }));
    window.addEventListener('pageshow', () => {
        root.querySelectorAll('form[aria-busy]').forEach(form => {
            form.removeAttribute('aria-busy');
            form.querySelectorAll('[data-original-label]').forEach(button => {
                button.value = button.dataset.originalLabel;
                button.disabled = false;
            });
        });
        syncMode();
    });
    const notice = root.querySelector('.ozpb-sites-notice');
    if (notice) notice.focus({preventScroll: true});
})();
