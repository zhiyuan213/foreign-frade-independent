"""Read the WooCommerce order projection from a registered site."""
import hashlib
import hmac
import json
import time
from urllib.error import HTTPError
from urllib.request import build_opener, HTTPRedirectHandler, Request


class NoRedirects(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


transport = build_opener(NoRedirects)
MAX_RESPONSE = 2 * 1024 * 1024


def fetch_orders(site_id, site, query, *, ship=False, payment=False):
    body = json.dumps(query, ensure_ascii=not (ship or payment), separators=(",", ":")).encode()
    ts = str(int(time.time()))
    route = "/v1/ship/order" if ship else "/v1/payment/manual" if payment else "/v1/read/orders"
    material = (site_id + "\n" + ts + "\n" + route + "\n").encode() + body
    signature = hmac.new(site["secret"].encode(), material, hashlib.sha256).hexdigest()
    url = site.get("api_url") or site["admin_url"] + "admin-post.php?action=ddll_read_orders"
    req = Request(url, data=body,
                  headers={"Content-Type": "application/json", "User-Agent": "Dingdanlaila-Hub/1.1",
                           "X-DD-Site":site_id, "X-DD-Time":ts, "X-DD-Signature":signature})
    if ship or payment:
        req.add_header("X-DD-Operation", "ship" if ship else "payment")
    try:
        with transport.open(req, timeout=30 if (ship or payment) else 8) as response:
            raw = response.read(MAX_RESPONSE + 1)
    except HTTPError as exc:
        if (ship or payment or "report" in query) and exc.code == 403:
            raise PermissionError("无权操作") from None
        if exc.code == 404 and "order_id" in query:
            raise LookupError("订单不可查看") from None
        raise OSError("无法读取来源站订单") from None
    if len(raw) > MAX_RESPONSE:
        raise ValueError("来源站返回数据超长")
    data = json.loads(raw)
    if not isinstance(data, dict) or ("shipment" if ship else "payment" if payment else "report" if "report" in query else "order" if "order_id" in query else "items") not in data:
        raise ValueError("来源站返回格式无效")
    return data
