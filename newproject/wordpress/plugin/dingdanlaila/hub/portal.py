"""服务号网页授权及只读订单查看页。"""
import base64
import hashlib
import hmac
import json
import re
import secrets
import sqlite3
import time
from contextlib import closing
from datetime import datetime, timedelta, timezone
from html import escape
from pathlib import Path
from urllib.parse import quote
from http import HTTPStatus
from http.client import HTTPException
from http.cookies import CookieError, SimpleCookie
from urllib.parse import parse_qs, urlencode, urlsplit
from urllib.request import urlopen


ORDERS = '/view/orders'
CALLBACK = '/view/oauth'
TEMPLATE = '/view/shipping-template.xlsx'
TEMPLATE_NAME = '叮单来啦-批量发货模板.xlsx'
BROWSER_PREFIX = '__Host-dd-browser-'
SESSION = '__Host-dd-session'
BEIJING = timezone(timedelta(hours=8))
DENIED = '<p>该订单或店铺不可查看。</p>'
STYLE = Path(__file__).with_name('portal.css').read_text(encoding='utf-8')
LOGO = base64.b64encode(Path(__file__).with_name('brand.jpg').read_bytes()).decode('ascii')


SHIP_SCRIPT = """const launch = document.getElementById('ship-open');
if (launch) {
    const dialog = document.getElementById('shipment');
    const form = dialog.querySelector('form[method="post"]');
    const tracking = form.elements.number;
    const submit = form.querySelector('button[type="submit"]');
    function validateTracking() {
        const missing = !tracking.value.trim();
        tracking.setCustomValidity(missing ? '请填写快递单号' : '');
        submit.disabled = missing;
    }
    tracking.addEventListener('input', validateTracking);
    form.addEventListener('submit', event => {
        validateTracking();
        if (!form.reportValidity()) event.preventDefault();
    });
    launch.addEventListener('click', () => {
        validateTracking();
        dialog.showModal();
    });
}
const paymentLaunch = document.getElementById('payment-open');
if (paymentLaunch) {
    const paymentDialog = document.getElementById('payment-dialog');
    paymentLaunch.addEventListener('click', () => paymentDialog.showModal());
} """
SHIP_SCRIPT_HASH = base64.b64encode(hashlib.sha256(SHIP_SCRIPT.encode()).digest()).decode()


def _esc(value):
    return escape(str(value), quote=True)


def _link(site, **query):
    return ORDERS + '?' + urlencode({'site': site, **query})


def _shop_heading(site, name, suffix=''):
    return f'<h1><a class="shop-home" href="{_esc(_link(site))}">{_esc(name)}</a>{_esc(suffix)}</h1>'


def _time(stamp, missing):
    if stamp is None:
        return missing
    return datetime.fromtimestamp(int(stamp), BEIJING).strftime('%Y-%m-%d %H:%M:%S')


def _fields(rows):
    return '<dl>' + ''.join(f'<div class="line"><dt>{k}</dt><dd>{_esc(v)}</dd></div>'
                            for k, v in rows) + '</dl>'


def _status_badge(status):
    tones = {'待付款': 'pending', '保留中': 'hold', '已付款': 'paid', '处理中': 'paid',
             '已发货': 'shipped', '已完成': 'done', '已退款': 'refund', '失败': 'failed'}
    return f'<span class="status {tones.get(status, "neutral")}" aria-label="订单状态：{_esc(status)}">{_esc(status)}</span>'


def _detail(site, order, shipment_token=None, payment_token=None):
    currency = order['currency']
    contact = order.get('contact') or {}
    contact_rows = [('收件人', contact.get('name') or order.get('recipient') or '未填写'),
                    ('联系电话', contact.get('phone') or '未填写')]
    address = '\n'.join(contact.get('address') or []) or '未填写'
    label = '账单地址' if contact.get('address_type') == 'billing' and contact.get('address') else '收货地址'
    contact_rows.append((label, address))
    tracking = ''
    shipment = order.get('shipment') or {}
    if order['status'] == '已发货' or (order['status'] == '已完成' and shipment):
        fields = _fields([('快递公司', shipment.get('carrier') or '未记录'),
                          ('快递单号', shipment.get('number') or '未记录')])
        number = (shipment.get('number') or '').strip()
        link = ''
        if number and number not in ('.', '..'):
            url = 'https://auspost.com.au/mypost/track/details/' + quote(number, safe='')
            link = f'<a class="button track-link" href="{_esc(url)}">查看快递</a>'
        tracking = f'<section class="order-contact"><h2>快递信息</h2>{fields}{link}</section>'
    shipment_form = ''
    if shipment_token and order.get('can_ship') is True:
        shipping_info = _fields(contact_rows + [('邮编', contact.get('postcode') or '未填写')])
        shipment_form = (
            '<button class="button ship-open" id="ship-open" type="button" aria-haspopup="dialog">去发货</button>'
            '<dialog id="shipment" class="ship-form" aria-labelledby="ship-heading">'
            '<header><h2 id="ship-heading" tabindex="-1" autofocus>订单发货</h2>'
            '<form method="dialog"><button class="ship-close" aria-label="关闭发货弹窗">关闭</button></form></header>'
            f'<div class="order-contact">{shipping_info}</div>'
            f'<form method="post" action="{_esc(_link(site, order_id=order["id"]))}">'
            f'<input type="hidden" name="csrf" value="{_esc(shipment_token)}">'
            '<label>快递公司<input name="carrier" value="AU Post Express Post" maxlength="60" required></label>'
            '<label>快递单号<input name="number" placeholder="请输入快递单号" maxlength="64" required></label>'
            '<button class="button" type="submit">通知买家并标记已发货</button></form></dialog>')
    payment_form = ''
    if payment_token and order.get('can_mark_paid') is True:
        payment_form = (
            '<button class="button payment-open" id="payment-open" type="button" aria-haspopup="dialog" aria-controls="payment-dialog">确认已付款</button>'
            '<dialog id="payment-dialog" class="ship-form payment-dialog" aria-labelledby="payment-heading" aria-describedby="payment-help">'
            '<header><div><span class="payment-eyebrow">PAYPAL BY LINK</span><h2 id="payment-heading">确认收到付款</h2></div>'
            '<form method="dialog"><button class="ship-close" aria-label="关闭确认付款弹窗">关闭</button></form></header>'
            f'<p class="payment-order">订单 #{_esc(order["number"])}</p>'
            f'<form method="post" action="{_esc(_link(site, order_id=order["id"]))}">'
            f'<input type="hidden" name="payment_csrf" value="{_esc(payment_token)}">'
            '<label for="payment-amount">用户付款金额</label>'
            f'<div class="payment-amount"><span>{_esc(currency)}</span><input id="payment-amount" name="amount" inputmode="decimal" autocomplete="off" placeholder="0.00" pattern="(?:0|[1-9][0-9]{{0,11}})(?:[.][0-9]{{1,6}})?" required></div>'
            '<p id="payment-help" class="payment-help">请先核实到账。填写的金额仅作记录，不会修改订单总额。</p>'
            '<button class="button" type="submit">确认已付款</button></form></dialog>')
    recorded = order.get('manual_paid_amount')
    if recorded is not None:
        contact_rows.append(('记录的付款金额', f'{currency} {recorded}'))
    contact_rows.insert(2, ('客户邮箱', contact.get('email') or '未填写'))
    timing = _fields([('支付方式', order.get('payment_method') or '未记录'),
                      ('下单时间', _time(order['created_at'], '暂无下单时间')),
                      ('付款时间', _time(order['paid_at'], '暂无付款时间'))])
    items = []
    for item in order['items']:
        variant = item.get('variation') or ''
        spec = f'<small class="spec">{_esc(variant)}</small>' if variant else ''
        items.append(f'<div class="product"><strong>{_esc(item["name"])}</strong>'
                     f'<div class="product-meta">{spec}<span>× {_esc(item["quantity"])}</span>'
                     f'<span class="item-total">{_esc(currency)} {_esc(item["total"])}</span></div></div>')
    amounts = [('商品小计', 'subtotal'), ('折扣', 'discount'), ('运费', 'shipping'), ('税额', 'tax')]
    fees = order.get('fees')
    if fees is not None and not re.fullmatch(r'[+-]?0+(?:\.0+)?', str(fees)):
        amounts.append(('额外费用', 'fees'))
    amounts.extend([('订单总额', 'amount'), ('已退款', 'refunded')])
    products = ''.join(items) or '<p>无商品行</p>'
    totals = _fields([(label, f'{currency} {order[key]}') for label, key in amounts])
    return (f'<section class="receipt"><header class="receipt-head"><h2>订单 #{_esc(order["number"])}</h2>'
            f'{_status_badge(order["status"])}</header>{shipment_form}{payment_form}'
            f'<div class="total-label">订单总额</div><div class="total"><span class="currency">{_esc(currency)}</span> '
            f'{_esc(order["amount"])}</div>{timing}<small class="timezone">以上时间均为北京时间</small></section>{tracking}'
            f'<section class="order-contact"><h2>收件信息</h2>{_fields(contact_rows)}</section>'
            f'<section><h2>商品</h2>{products}</section><section><h2>金额明细</h2>{totals}</section>'
            f'<a class="back order-list-back" href="{_esc(_link(site))}"><span aria-hidden="true">←</span>查看本店订单</a>')


REPORT_PERIODS = {'today': '今天', 'yesterday': '昨天', '7d': '近 7 天', '30d': '近 30 天'}


def _report(site, data, period):
    sales = data['sales']
    currency = data['currency']
    def money(key):
        return f'{currency} {sales[key]:,.2f}'
    tabs = []
    for key, label in REPORT_PERIODS.items():
        active = ' aria-current="page"' if key == period else ''
        tabs.append(f'<a{active} href="{_esc(_link(site, tab="report", period=key))}">{label}</a>')
    visitors = data.get('visitors')
    rows = _fields([('独立访客数', visitors if visitors is not None else '暂不可用'),
                    ('已付款订单', sales['orders']), ('待付款订单', sales['pending_orders']),
                    ('退款金额', money('refunds')), ('净销售额', money('net')), ('平均订单金额', money('aov'))])
    return ('<section class="sales-report"><h2>订单报表</h2><nav aria-label="统计时段">' + ''.join(tabs)
            + f'</nav><small>{_esc(data["start"])} 至 {_esc(data["last"])}</small>'
            + f'<p>已付款销售额</p><strong class="total">{_esc(money("amount"))}</strong>{rows}'
            + f'<small>按店铺时区统计 · 更新于 {_esc(data["as_of"])}</small></section>'
            + f'<a class="back order-list-back" href="{_esc(_link(site))}">← 查看本店订单</a>')


def _listing(site, data):
    rows = []
    for order in data['items']:
        href = _esc(_link(site, order_id=order['id']))
        stamp = _time(order['created_at'], '暂无下单时间')
        rows.append(f'<a class="order-link" href="{href}"><span><strong>#{_esc(order["number"])}</strong>'
                    f'<span class="recipient">收件人：{_esc(order.get("recipient") or "未填写")}</span>'
                    f'<small>{stamp}</small></span><span class="end">{_status_badge(order["status"])}<span class="money">'
                    f'<span class="currency">{_esc(order["currency"])}</span> {_esc(order["amount"])}</span>'
                    '</span></a>')
    page, pages = data['page'], data['pages']
    nav = []
    if page > 1:
        nav.append(f'<a href="{_esc(_link(site, page=page-1))}">上一页</a>')
    if page < pages:
        nav.append(f'<a href="{_esc(_link(site, page=page+1))}">下一页</a>')
    report_link = (f'<a class="tool" href="{_esc(_link(site, tab="report"))}">订单报表</a>'
                   if data.get('can_report') else '')
    return ('<section class="ledger"><div class="section-head"><h2>店铺订单</h2>'
            f'<div class="list-tools">{report_link}<a class="tool" href="{_esc(_link(site, tab="shipping"))}">批量发货</a></div></div>'
            + (''.join(rows) or '<p class="empty">暂无订单</p>') + '</section><nav>' + ''.join(nav) + '</nav>')



def _cookie(name, value, ttl):
    return ('Set-Cookie', f'{name}={value}; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age={ttl}')


def _digest(token):
    return hashlib.sha256(token.encode()).hexdigest()


class Portal:
    def __init__(self, db_path, sites, public_origin, wechat_config, fetch_orders):
        origin = urlsplit(public_origin)
        if (origin.scheme != 'https' or not origin.hostname or origin.username is not None or
                origin.password is not None or origin.path not in ('', '/') or origin.query or origin.fragment):
            raise ValueError('订单查看页需要固定的 HTTPS 域名')
        self.origin = 'https://' + origin.netloc.lower()
        self.host = origin.netloc.lower()
        self.db_path = db_path
        self.sites = sites
        self.wx = wechat_config
        self.fetch = fetch_orders
        with closing(sqlite3.connect(db_path)) as db:
            db.executescript("""
                CREATE TABLE IF NOT EXISTS view_states (
                    state TEXT PRIMARY KEY, browser TEXT NOT NULL, app TEXT NOT NULL,
                    target TEXT NOT NULL, expires INTEGER NOT NULL);
                CREATE INDEX IF NOT EXISTS view_states_expiry ON view_states(expires);
                CREATE TABLE IF NOT EXISTS view_sessions (
                    token TEXT PRIMARY KEY, app TEXT NOT NULL, openid TEXT NOT NULL, expires INTEGER NOT NULL);
                CREATE INDEX IF NOT EXISTS view_sessions_expiry ON view_sessions(expires);
            """)

    def _authorize(self, target):
        state, browser = secrets.token_hex(24), secrets.token_urlsafe(32)
        now = int(time.time())
        with closing(sqlite3.connect(self.db_path, timeout=15)) as db, db:
            db.execute('DELETE FROM view_states WHERE expires<=?', (now,))
            db.execute('DELETE FROM view_sessions WHERE expires<=?', (now,))
            db.execute('INSERT INTO view_states VALUES (?,?,?,?,?)',
                       (_digest(state), _digest(browser), self.wx['app_id'], target, now + 300))
        query = urlencode(dict(appid=self.wx['app_id'], redirect_uri=self.origin + CALLBACK,
                               response_type='code', scope='snsapi_base', state=state))
        return 302, '', [('Location', 'https://open.weixin.qq.com/connect/oauth2/authorize?' +
                          query + '#wechat_redirect'), _cookie(BROWSER_PREFIX + state, browser, 300)]

    def _callback(self, params, cookies):
        state = params.get('state', '')
        code = params.get('code', '')
        error = (403, '<p>微信授权已失效，请重新打开订单链接。</p>', [])
        if not (re.fullmatch('[a-f0-9]{48}', state) and re.fullmatch('[A-Za-z0-9_-]{1,256}', code)):
            return error
        browser = cookies.get(BROWSER_PREFIX + state)
        if not browser:
            return error
        app = self.wx['app_id']
        with closing(sqlite3.connect(self.db_path, timeout=15)) as db, db:
            db.execute('BEGIN IMMEDIATE')
            row = db.execute('SELECT target FROM view_states WHERE state=? AND browser=? AND app=? AND expires>?',
                             (_digest(state), _digest(browser.value), app, int(time.time()))).fetchone()
            if not row:
                return error
            db.execute('DELETE FROM view_states WHERE state=?', (_digest(state),))
        query = urlencode(dict(appid=app, secret=self.wx['app_secret'], code=code, grant_type='authorization_code'))
        try:
            with urlopen('https://api.weixin.qq.com/sns/oauth2/access_token?' + query, timeout=8) as response:
                result = json.loads(response.read(65536))
            openid = result.get('openid') if isinstance(result, dict) and not result.get('errcode') else None
            if not isinstance(openid, str) or not re.fullmatch('[a-zA-Z0-9_-]{1,128}', openid):
                return error
        except (OSError, HTTPException, ValueError):
            return 503, f'<p>微信授权暂时不可用。</p><a href="{_esc(row[0])}">重试</a>', []
        session = secrets.token_urlsafe(32)
        with closing(sqlite3.connect(self.db_path, timeout=15)) as db, db:
            db.execute('INSERT INTO view_sessions VALUES (?,?,?,?)',
                       (_digest(session), app, openid, int(time.time()) + 1800))
        return 302, '', [('Location', row[0]), _cookie(BROWSER_PREFIX + state, '', 0), _cookie(SESSION, session, 1800)]

    def _orders(self, params, cookies, form=None):
        site = params.get('site', '')
        order_id = params.get('order_id')
        page = params.get('page', '1')
        if (not re.fullmatch(r'[A-Za-z0-9_-]{1,64}', site) or
                (order_id is not None and (not re.fullmatch(r'[1-9][0-9]{0,18}', order_id) or
                                           int(order_id) > 2**63 - 1)) or
                not re.fullmatch(r'[1-9][0-9]{0,6}', page) or int(page) > 1000000):
            return 404, DENIED, []
        target = _link(site, **({'order_id': order_id} if order_id else
                                {'page': page} if page != '1' else {}))
        shipping = params.get('tab') == 'shipping'
        report = params.get('tab') == 'report'
        period = params.get('period', 'today')
        if report:
            if period not in REPORT_PERIODS or order_id or form is not None:
                return 400, '<p>报表请求无效。</p>', []
            target = _link(site, tab='report', **({'period': period} if 'period' in params else {}))
        if shipping:
            target = _link(site, tab='shipping')
        token = cookies.get(SESSION)
        with closing(sqlite3.connect(self.db_path, timeout=15)) as db:
            session = db.execute('SELECT openid FROM view_sessions WHERE token=? AND app=? AND expires>?',
                                 (_digest(token.value), self.wx['app_id'], int(time.time()))).fetchone() if token else None
            if not session:
                if form is not None:
                    return 403, f'<p>登录已过期。</p><a href="{_esc(target)}">重新打开订单</a>', []
                return self._authorize(target)
            binding = db.execute('SELECT id,actor FROM bindings WHERE site=? AND openid=?',
                                 (site, session[0])).fetchone()
        config = self.sites.get(site) if binding else None
        if not config:
            return 404, DENIED, []
        shipment_token = hmac.new(token.value.encode(), f'ship:{binding[0]}:{site}:{order_id}'.encode(), hashlib.sha256).hexdigest()
        payment_token = hmac.new(token.value.encode(), f'payment:{binding[0]}:{site}:{order_id}'.encode(), hashlib.sha256).hexdigest()
        if form is not None and 'payment_csrf' in form:
            if shipping or not order_id or not hmac.compare_digest(payment_token.encode(), form.get('payment_csrf', '').encode()):
                return 403, DENIED, []
            amount = form.get('amount', '').strip()
            if not re.fullmatch(r'(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?', amount):
                return 400, '<p>请填写有效的付款金额。</p>', []
            try:
                result = self.fetch(site, config, dict(order_id=order_id, actor=str(binding[1]), amount=amount), payment=True)['payment']
            except PermissionError:
                return 403, '<p>绑定的后台账号没有确认付款的权限。</p>', []
            except (OSError, HTTPException, LookupError, RuntimeError, ValueError):
                return 409, '<p>付款状态待核对，请先查看订单后再操作。</p>', []
            if result == 'paid':
                return 303, '', [('Location', target)]
            return 409, '<p>订单状态已变化或无法确认付款，请刷新订单。</p>', []
        if form is not None:
            if shipping or not order_id or not hmac.compare_digest(shipment_token.encode(), form.get('csrf', '').encode()):
                return 403, DENIED, []
            carrier, number = form.get('carrier', '').strip(), form.get('number', '').strip()
            if not carrier or len(carrier) > 60 or not number or len(number) > 64:
                return 400, f'<p>请填写快递公司和快递单号。</p><a href="{_esc(target)}">返回订单</a>', []
            try:
                result = self.fetch(site, config, dict(order_id=order_id, actor=str(binding[1]), carrier=carrier,
                                                       number=number), ship=True)['shipment']
            except PermissionError:
                return 403, '<p>绑定的店铺后台账号没有这笔订单的发货权限。</p>', []
            except (OSError, HTTPException, LookupError, RuntimeError, ValueError):
                result = 'check'
            if result == 'sent':
                return 303, '', [('Location', target)]
            messages = {'busy': '此订单正在处理，请稍后查看。', 'unavailable': '订单状态已变化或无法发货。',
                        'failed': '买家通知发送失败，请核对物流信息后重试。',
                        'sending': '买家通知发送结果待核对，请先检查店铺的发货记录。'}
            message = messages.get(result, '发货结果待核对，请先查看订单和店铺发货记录。')
            return 409, f'<p>{message}</p><a href="{_esc(target)}">返回订单</a>', []
        if shipping:
            return 200, (f'{_shop_heading(site, config["name"], " · 批量发货")}<section><h2>发货清单</h2>'
                         '<p>每份清单填写一家店的订单号、快递公司和快递单号，每行一笔。</p>'
                         f'<a class="button" href="{TEMPLATE}" download="{TEMPLATE_NAME}">下载发货模板（Excel）</a>'
                         f'</section><a class="back" href="{_esc(_link(site))}">返回本店订单</a>'), []
        try:
            query = {'order_id': order_id} if order_id else {'page': int(page)}
            if report:
                query = {'report': {'period': period, 'actor': str(binding[1])}}
            data = self.fetch(site, config, query)
        except PermissionError:
            return 403, '<p>绑定的后台账号没有查看店铺报表的权限。</p>', []
        except LookupError:
            return 404, DENIED, []
        except (OSError, HTTPException, RuntimeError, ValueError):
            data = None
        if data is not None:
            try:
                if order_id and (not data.get('order') or str(data['order']['id']) != order_id):
                    return 404, DENIED, []
                if report:
                    content = _report(site, data['report'], period)
                else:
                    content = _detail(site, data['order'], shipment_token, payment_token) if order_id else _listing(site, data)
            except (KeyError, TypeError, ValueError, AttributeError, OverflowError, OSError):
                data = None
        if data is None:
            return 503, f'<p>店铺订单暂时无法加载。</p><a href="{_esc(target)}">重试</a>', []
        # A binding removed and recreated during the remote read has a new ID.
        with closing(sqlite3.connect(self.db_path, timeout=15)) as db:
            bindings = db.execute('SELECT id,site FROM bindings WHERE openid=? ORDER BY id', session).fetchall()
        if (binding[0], site) not in bindings:
            return 404, DENIED, []
        allowed = {}
        for _, key in bindings:
            config = self.sites.get(key)
            if config:
                allowed[key] = config
        if site not in allowed:
            return 404, DENIED, []
        switch = ''
        if len(allowed) > 1:
            links = ''.join(f'<a href="{_esc(_link(key))}">{_esc(config["name"])}</a>'
                            for key, config in allowed.items() if key != site)
            switch = f'<details><summary>切换店铺</summary>{links}</details>'
        return 200, f'{_shop_heading(site, allowed[site]["name"])}{switch}{content}', []

    def __call__(self, env, start_response):
        path = env.get('PATH_INFO', '')
        if path not in (ORDERS, CALLBACK, TEMPLATE) or env.get('HTTP_HOST', '').lower() != self.host:
            status, body, extra = 404, DENIED, []
        elif env.get('REQUEST_METHOD') != 'GET' and not (path == ORDERS and env.get('REQUEST_METHOD') == 'POST'):
            status, body, extra = 405, '<p>请求方式无效。</p>', [('Allow', 'GET')]
        elif path == TEMPLATE:
            asset = Path(__file__).resolve().parents[1] / 'site-plugin/shipping-template.xlsx'
            payload = asset.read_bytes()
            start_response('200 OK', [
                ('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
                ('Content-Disposition', "attachment; filename=shipping-template.xlsx; filename*=UTF-8''" + quote(TEMPLATE_NAME)),
                ('Content-Length', str(len(payload))), ('X-Content-Type-Options', 'nosniff')])
            return [payload]
        else:
            try:
                values = parse_qs(env.get('QUERY_STRING', ''), keep_blank_values=True, max_num_fields=12)
                if any(len(v) != 1 for v in values.values()):
                    raise ValueError()
                params = {key: val[0] for key, val in values.items()}
                form = None
                if env.get('REQUEST_METHOD') == 'POST':
                    length = int(env.get('CONTENT_LENGTH') or 0)
                    if not 0 < length <= 4096 or env.get('CONTENT_TYPE', '').split(';')[0] != 'application/x-www-form-urlencoded':
                        raise ValueError()
                    fields = parse_qs(env['wsgi.input'].read(length).decode(), max_num_fields=3)
                    if set(fields) not in ({'csrf', 'carrier', 'number'}, {'payment_csrf', 'amount'}) or any(len(v) != 1 for v in fields.values()):
                        raise ValueError()
                    form = {k: v[0] for k, v in fields.items()}
                cookies = SimpleCookie()
                cookies.load(env.get('HTTP_COOKIE', ''))
            except (CookieError, ValueError):
                status, body, extra = 400, '<p>订单链接无效。</p>', []
            else:
                status, body, extra = (self._callback(params, cookies) if path == CALLBACK
                                       else self._orders(params, cookies, form))
        text = (f'<!doctype html><html lang="zh-CN"><meta charset="utf-8">'
                f'<meta name="viewport" content="width=device-width,initial-scale=1">'
                f'<title>店铺订单</title><style>{STYLE}</style><main><header class="mast"><img alt="" src="data:image/jpeg;base64,{LOGO}">叮单来啦</header>{body}</main><script>{SHIP_SCRIPT}</script></html>').encode()
        start_response(f'{status} {HTTPStatus(status).phrase}', [
            ('Content-Type', 'text/html; charset=utf-8'), ('Content-Length', str(len(text))),
            ('Cache-Control', 'private, no-store'), ('Referrer-Policy', 'no-referrer'),
            ('X-Content-Type-Options', 'nosniff'), ('Content-Security-Policy',
             f"default-src 'none'; script-src 'sha256-{SHIP_SCRIPT_HASH}'; style-src 'unsafe-inline'; img-src data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'"),
            *extra])
        return [text]
