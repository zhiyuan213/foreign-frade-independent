(function () {
  'use strict';
  function createMonitor({ document, window, fetch, config, setTimeout: schedule, clearTimeout: cancel }) {
    const card = document.querySelector('[data-live-visitors]');
    if (!card) return { start() {} };
    const count = card.querySelector('[data-live-count]');
    const status = card.querySelector('[data-live-status]');
    const updated = card.querySelector('[data-live-updated]');
    let timer = null, request = null, deadline = null, generation = 0, suspended = false, expired = false;
    const active = () => !suspended && document.visibilityState === 'visible' && document.hasFocus() && window.navigator.onLine !== false;
    function pause() {
      generation++;
      if (timer !== null) cancel(timer);
      timer = null;
      if (deadline !== null) globalThis.clearTimeout(deadline);
      deadline = null;
      if (request) request.abort();
      request = null;
      if (!expired) { card.dataset.state = 'paused'; status.textContent = '已暂停 · 返回此页面后恢复'; }
    }
    async function refresh() {
      if (expired || !active() || request) return;
      if (timer !== null) cancel(timer);
      timer = null;
      const ownGeneration = ++generation;
      const controller = new AbortController();
      request = controller;
      deadline = globalThis.setTimeout(() => controller.abort(), 10000);
      card.dataset.state = 'loading'; status.textContent = 'LIVE · 正在更新';
      try {
        const response = await fetch(config.url, {
          method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
          headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
          body: new URLSearchParams({ action: 'oz_sales_live_visitors', nonce: config.nonce }).toString(),
        });
        if (ownGeneration !== generation || !active()) return;
        if (response.status === 401 || response.status === 403) {
          expired = true; card.dataset.state = 'expired'; status.textContent = '会话已过期，请刷新页面'; return;
        }
        if (!response.ok) throw new Error('request failed');
        const result = await response.json();
        if (ownGeneration !== generation || !active()) return;
        if (!result.success || !Number.isSafeInteger(result.data?.visitors) || result.data.visitors < 0 || typeof result.data.updated_at !== 'string') throw new Error('invalid report');
        count.textContent = result.data.visitors.toLocaleString('zh-CN');
        updated.textContent = '更新于 ' + result.data.updated_at;
        card.dataset.state = 'live'; status.textContent = 'LIVE · 每 30 秒更新';
      } catch (error) {
        if (ownGeneration === generation && active()) { card.dataset.state = 'error'; status.textContent = '更新失败 · 稍后重试'; }
      } finally {
        if (ownGeneration === generation) {
          if (deadline !== null) globalThis.clearTimeout(deadline);
          deadline = null; request = null;
          if (!expired && active()) timer = schedule(refresh, 30000);
        }
      }
    }
    function reconcile() { if (expired) return; if (active()) { if (!request && timer === null) refresh(); } else pause(); }
    return { start() {
      document.addEventListener('visibilitychange', reconcile);
      window.addEventListener('focus', reconcile);
      window.addEventListener('blur', reconcile);
      window.addEventListener('online', reconcile);
      window.addEventListener('offline', reconcile);
      window.addEventListener('pagehide', () => { suspended = true; pause(); });
      window.addEventListener('pageshow', () => { suspended = false; reconcile(); });
      reconcile();
    } };
  }
  if (typeof module !== 'undefined' && module.exports) module.exports = { createMonitor };
  else if (window.OZSalesLive) createMonitor({ document, window, fetch: window.fetch.bind(window), config: window.OZSalesLive, setTimeout: window.setTimeout.bind(window), clearTimeout: window.clearTimeout.bind(window) }).start();
})();
