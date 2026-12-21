(() => {
    'use strict';
    const el = id => document.getElementById('ddll-' + id);
    const state = el('state');
    const feedback = el('feedback');
    let token = '';
    let timer;
    let expires = 0;

    async function request(operation, fields = {}) {
        const body = new URLSearchParams({action: 'ddll_manage', nonce: ddllAdmin.nonce, operation, ...fields});
        let response;
        try {
            response = await fetch(ddllAdmin.url, {method: 'POST', credentials: 'same-origin', body});
        } catch {
            throw Object.assign(new Error('暂时无法连接店铺，请检查网络后重试。'), {temporary: true});
        }
        if ([429, 502, 503, 504].includes(response.status)) {
            throw Object.assign(new Error('店铺服务暂时繁忙，请稍后重试。'), {temporary: true});
        }
        if (response.redirected || response.status === 401) {
            throw new Error('请刷新店铺后台并重新登录。');
        }
        let result;
        if (response.headers.get('content-type')?.includes('application/json')) {
            try { result = await response.json(); } catch { /* Show the HTTP error below. */ }
        }
        if (!result || typeof result.success !== 'boolean') {
            if (response.status === 403 || response.status === 400) throw new Error('请刷新店铺后台，检查登录状态后重试。');
            throw new Error('店铺未返回有效的绑定结果（HTTP ' + response.status + '），请刷新后重试。');
        }
        if (!response.ok || !result.success) throw new Error(result.data?.message || '请求失败，请刷新页面重试。');
        return result.data;
    }

    function date(timestamp) {
        return new Date(Number(timestamp) * 1000).toLocaleString();
    }

    function render(id, rows, empty, columns) {
        const tbody = el(id);
        tbody.replaceChildren();
        if (!rows.length) {
            const cell = tbody.insertRow().insertCell();
            cell.colSpan = tbody.closest('table').tHead.rows[0].cells.length;
            cell.className = 'ddll-empty';
            cell.textContent = empty;
        }
        for (const row of rows) {
            const tr = tbody.insertRow();
            for (const value of columns(row)) {
                const td = tr.insertCell();
                if (value instanceof Node) td.append(value);
                else td.textContent = value;
            }
        }
    }

    function removeButton(row) {
        const button = document.createElement('button');
        button.className = 'button';
        button.textContent = '解除绑定';
        button.onclick = async () => {
            if (!window.confirm('确定解除这条本站订阅？')) return;
            button.disabled = true;
            try {
                await request('bindings/remove', {id: row.id});
                await refresh();
            } catch (error) { feedback.textContent = error.message; }
            finally { button.disabled = false; }
        };
        return button;
    }

    const deliveryLabels = {
        queued: '等待投递', sending: '正在投递', accepted: '微信接口已受理', delivered: '回执成功',
        failed: '投递失败', unknown: '结果待核对', cancelled: '已取消', retry: '等待重试',
        no_recipients: '当时无有效订阅'
    };
    async function refresh() {
        feedback.textContent = '';
        try {
            const [bindings, deliveries] = await Promise.all([request('bindings/list'), request('deliveries/list')]);
            render('bindings', bindings.items, '本站暂无订阅。', row => [row.actor, date(row.bound_at), removeButton(row)]);
            render('deliveries', deliveries.items, '本站暂无投递记录。', row => [
                row.order_number, ({pending:'待付款', processing:'已付款', shipped:'已发货', completed:'已完成', refunded:'退款成功'})[row.event_code] || '已付款', row.actor || '—', deliveryLabels[row.status] || row.status,
                [row.reason, row.msgid].filter(Boolean).join(' / ') || '—', date(row.updated_at)
            ]);
        } catch (error) { feedback.textContent = error.message; }
    }

    function displayStatus(status) {
        window.clearTimeout(timer);
        el('qr').hidden = status !== 'waiting';
        el('confirm').hidden = status !== 'scanned';
        el('status').hidden = !['waiting', 'scanned'].includes(status);
        const labels = {
            waiting: '请用微信扫码，有效期至 ' + date(expires) + '。',
            scanned: '已扫码。请核实刚才扫码的是你自己的微信，然后确认绑定。',
            confirmed: '绑定成功。', expired: '二维码已过期，请重新生成。'
        };
        state.textContent = labels[status] || '配对状态未知，请重新生成二维码。';
        if (status === 'waiting') timer = window.setTimeout(poll, 4000);
    }
    async function poll() {
        window.clearTimeout(timer);
        const current = token;
        try {
            const data = await request('pair/status', {token: current});
            if (current === token) displayStatus(data.status);
        } catch (error) {
            if (current !== token) return;
            if (error.temporary && Date.now() < expires * 1000) {
                state.textContent = '连接暂时中断，正在重新查询扫码状态…';
                window.clearTimeout(timer);
                timer = window.setTimeout(poll, 5000);
            } else {
                state.textContent = error.message;
            }
        }
    }
    el('start').onclick = async () => {
        el('start').disabled = true;
        token = '';
        window.clearTimeout(timer);
        for (const id of ['confirm', 'status', 'qr']) el(id).hidden = true;
        state.textContent = '正在生成二维码…';
        try {
            const data = await request('pair/start');
            const url = new URL(data.qr_url);
            if (url.protocol !== 'https:') throw new Error('通知中心返回了无效的二维码地址。');
            token = data.token;
            expires = data.expires_at;
            el('qr').src = url.href;
            displayStatus('waiting');
        } catch (error) { state.textContent = error.message; }
        finally { el('start').disabled = false; }
    };
    el('confirm').onclick = async () => {
        const current = token;
        el('confirm').disabled = true;
        try {
            const data = await request('pair/confirm', {token: current});
            if (current === token) displayStatus(data.status);
            await refresh();
        } catch (error) { if (current === token) state.textContent = error.message; }
        finally { el('confirm').disabled = false; }
    };
    el('status').onclick = poll;
    el('refresh').onclick = refresh;
    refresh();
})();
