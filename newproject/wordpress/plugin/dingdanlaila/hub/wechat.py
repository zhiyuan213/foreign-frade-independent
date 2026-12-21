"""微信服务号 XML 安全模式及模板消息客户端。"""
import base64
import hashlib
import hmac
import json
import re
import struct
import threading
import time
from datetime import datetime, timedelta, timezone
from http.client import HTTPException
from urllib.parse import quote, urlencode, urlsplit
from urllib.request import Request, urlopen
from xml.etree.ElementTree import ParseError

from cryptography.hazmat.primitives import padding
from cryptography.hazmat.primitives.ciphers import Cipher, algorithms, modes
from defusedxml.ElementTree import fromstring


STATUS_LABELS = {"pending": "待付款", "processing": "已付款", "shipped": "已发货", "completed": "已完成", "refunded": "退款成功"}


def status_templates(config):
    templates = config.get("status_templates", {})
    if not isinstance(templates, dict):
        raise ValueError("状态模板配置无效")
    for status, template in templates.items():
        if status not in STATUS_LABELS or not isinstance(template, dict):
            raise ValueError("未知状态模板")
        identifier = template.get("template_id")
        fields = template.get("fields")
        allowed = {"site_name", "order_number", "money", "currency", "amount", "occurred_at", "order_status"}
        if status == "pending":
            allowed.update(("buyer_name", "created_at", "order_amount"))
        if type(template.get("start_at", 0)) is not int or template.get("start_at", 0) < 0:
            raise ValueError("状态启用时间无效")
        if status in ("shipped", "refunded"):
            allowed.add("order_amount")
        if status == "processing":
            allowed.update(("recipient", "created_at", "order_amount", "product_name"))
        if status == "shipped":
            allowed.update(("carrier", "tracking_number", "quantity", "product_name"))
        if (not isinstance(identifier, str) or not identifier.strip() or not isinstance(fields, dict)
                or "order_number" not in fields.values() or any(
                    not re.fullmatch(r"[A-Za-z][A-Za-z0-9_]{0,63}", key) or value not in allowed
                    for key, value in fields.items())):
            raise ValueError("状态模板需要正式模板 ID、订单号和有效的字段映射")
    return templates


class WeChatError(Exception):
    def __init__(self, status, message):
        super().__init__(message)
        self.status = status


def _xml(body):
    if not body or len(body) > 256 * 1024:
        raise ValueError("微信消息长度无效")
    try:
        root = fromstring(body, forbid_dtd=True)
    except ParseError as exc:
        raise ValueError("微信消息 XML 无效") from exc
    if root.tag != "xml":
        raise ValueError("微信消息根节点无效")
    return root


class WeChat:
    def __init__(self, config, notifications_enabled=True):
        self.public_origin = config.get("public_origin", "").rstrip("/")
        self.app_id = config["app_id"]
        self.secret = config["app_secret"]
        self.token = config["token"]
        self.template = config.get("template_id", "")
        self.fields = dict(config.get("fields", {}))
        self.status_templates = status_templates(config)
        required = {"site_name", "order_number"}
        allowed = required | {"money", "amount", "currency", "paid_at", "order_status", "occurred_at"}
        sources = set(self.fields.values())
        has_money = "money" in sources or {"amount", "currency"} <= sources
        if notifications_enabled and (self.template or not self.status_templates) and (not required <= sources <= allowed or not has_money):
            raise ValueError("模板字段必须支持站点、订单号、金额和原币种")
        self.key = base64.b64decode(config["aes_key"] + "=", validate=True)
        if len(self.key) != 32:
            raise ValueError("无效的 EncodingAESKey")
        self._token_lock = threading.Lock()
        self._access_token = None
        self._expires = 0

    def _verify_signature(self, query, key, *extra):
        timestamp, nonce = query.get("timestamp", ""), query.get("nonce", "")
        actual = query.get(key, "")
        if not (re.fullmatch(r"[0-9]{1,12}", timestamp) and nonce and
                re.fullmatch(r"[0-9a-f]{40}", actual)):
            raise ValueError("微信签名参数无效")
        data = "".join(sorted((self.token, timestamp, nonce, *extra))).encode()
        if not hmac.compare_digest(hashlib.sha1(data).hexdigest(), actual):
            raise ValueError("微信签名无效")

    def verify(self, query):
        self._verify_signature(query, "signature")
        echo = query.get("echostr", "")
        if not echo or len(echo) > 1024:
            raise ValueError("微信接入验证字符串无效")
        return echo

    def event(self, query, body):
        encrypted = _xml(body).findtext("Encrypt", "")
        if not encrypted or query.get("encrypt_type") != "aes":
            raise ValueError("需要微信安全模式回调")
        self._verify_signature(query, "msg_signature", encrypted)
        ciphertext = base64.b64decode(encrypted, validate=True)
        decryptor = Cipher(algorithms.AES(self.key), modes.CBC(self.key[:16])).decryptor()
        padded = decryptor.update(ciphertext) + decryptor.finalize()
        unpad = padding.PKCS7(256).unpadder()
        data = unpad.update(padded) + unpad.finalize()
        if len(data) < 20:
            raise ValueError("微信消息帧过短")
        end = 20 + struct.unpack_from("!I", data, 16)[0]
        if not hmac.compare_digest(data[end:], self.app_id.encode()):
            raise ValueError("微信回调 AppID 无效")
        message = _xml(data[20:end])
        if message.findtext("MsgType") != "event":
            return {}
        allowed = {"Event", "EventKey", "FromUserName", "CreateTime", "MsgID", "Status"}
        return {field.tag: field.text or "" for field in message if field.tag in allowed}

    @staticmethod
    def _post(path, payload, ambiguous):
        request = Request("https://api.weixin.qq.com/cgi-bin/" + path,
                          data=json.dumps(payload, ensure_ascii=False).encode(),
                          headers={"Content-Type": "application/json"})
        try:
            with urlopen(request, timeout=8) as response:
                result = json.loads(response.read(256 * 1024))
            if not isinstance(result, dict):
                raise ValueError()
        except (OSError, HTTPException, ValueError):
            # 异常自身可能包含 URL 和 access_token，不向调用方泄露。
            raise WeChatError(ambiguous, "微信请求超时或响应无效") from None
        return result

    @staticmethod
    def _check(result):
        code = result.get("errcode", 0)
        if code != 0:
            transient = {-1, 40001, 40014, 42001, 45009, 45011}
            status = "retry" if code in transient else "failed"
            message = "微信错误码 " + str(code)
            if code == 47003:
                field = re.search(r"(?:data\.)?((?:thing|amount|time|character_string)\d+)(?:\.value)?", str(result.get("errmsg", "")))
                if field:
                    message += "：" + field.group(1)
            raise WeChatError(status, message)

    def _access(self):
        with self._token_lock:
            if self._access_token and time.monotonic() < self._expires:
                return self._access_token
            result = self._post("stable_token", {"grant_type": "client_credential",
                                "appid": self.app_id, "secret": self.secret}, "retry")
            self._check(result)
            token, ttl = result.get("access_token"), result.get("expires_in")
            if not isinstance(token, str) or not token or type(ttl) is not int or ttl <= 0:
                raise WeChatError("retry", "获取微信 access_token 响应无效")
            self._access_token = token
            self._expires = time.monotonic() + max(0, ttl - 120)
            return token

    def _api(self, path, payload, ambiguous, may_send=None):
        token = self._access()
        if may_send is not None and not may_send():
            return None
        result = self._post(path + "?" + urlencode({"access_token": token}), payload, ambiguous)
        if result.get("errcode") in (40001, 40014, 42001):
            with self._token_lock:
                if self._access_token == token:
                    self._access_token = None
        self._check(result)
        return result

    def qr(self, token, ttl):
        payload = {"expire_seconds": ttl, "action_name": "QR_STR_SCENE",
                   "action_info": {"scene": {"scene_str": token}}}
        result = self._api("qrcode/create", payload, "retry")
        ticket = result.get("ticket")
        if not isinstance(ticket, str) or not ticket:
            raise WeChatError("retry", "微信未返回二维码票据")
        return "https://mp.weixin.qq.com/cgi-bin/showqrcode?ticket=" + quote(ticket, safe="")

    def send(self, site_config, event, openid, may_send=None):
        base = site_config["admin_url"]
        parsed = urlsplit(base)
        order_id = str(event["order_id"])
        if (parsed.scheme != "https" or not parsed.hostname or parsed.username is not None or
                parsed.query or parsed.fragment or not parsed.path.endswith(("/wp-admin/", "/oz-admin/")) or
                not re.fullmatch(r"[1-9][0-9]*", order_id)):
            raise WeChatError("failed", "订单详情地址或订单 ID 无效")
        values = {key: str(event[key]) for key in ("amount", "currency", "order_number")}
        values["site_name"] = site_config["name"]
        values["money"] = values["currency"] + " " + values["amount"]
        status = event.get("order_status")
        template_id, fields = self.template, self.fields
        if self.status_templates:
            selected = self.status_templates.get(status or "processing")
            if selected is None:
                raise WeChatError("failed", "该状态尚未配置正式模板")
            template_id, fields = selected["template_id"], selected["fields"]
        sources = fields.values()
        if status and not self.status_templates and ("order_status" not in sources or "paid_at" in sources):
            raise WeChatError("failed", "状态提醒需要订单状态模板，时间字段请使用状态发生时间")
        values["order_status"] = STATUS_LABELS[status] if status else "已付款"
        for field in ("carrier", "tracking_number"):
            if field in sources:
                if not event.get(field):
                    raise WeChatError("failed", "发货事件缺少模板所需的物流字段")
                values[field] = event[field]
        for field, fallback in (("product_name", "未填写商品名称"), ("recipient", "未填写收件人")):
            if field in sources:
                values[field] = (" ".join(str(event.get(field) or fallback).split()))[:20]
        if "quantity" in sources:
            if not re.fullmatch(r"[0-9]+", str(event.get("quantity", ""))):
                raise WeChatError("failed", "发货事件缺少有效的商品总件数")
            values["quantity"] = str(event["quantity"])
        if "created_at" in sources and status == "processing" and not event.get("created_at"):
            raise WeChatError("failed", "付款事件缺少下单时间")
        if "buyer_name" in sources:
            values["buyer_name"] = (event.get("buyer_name") or "匿名买家")[:20]
        if "order_amount" in sources:
            symbols = {"AUD": "$", "USD": "$", "CAD": "$", "CNY": "¥", "EUR": "€", "GBP": "£"}
            values["order_amount"] = symbols.get(values["currency"], "") + values["amount"]
        for field in ("paid_at", "occurred_at", "created_at"):
            if field in sources:
                timestamp = event.get(field) or event.get("occurred_at") or event["paid_at"]
                values[field] = datetime.fromtimestamp(timestamp, timezone(timedelta(hours=8))).strftime("%Y-%m-%d %H:%M:%S")
        detail_url = base + "admin-post.php?action=ddll_order&order_id=" + order_id
        if self.public_origin:
            detail_url = self.public_origin + "/view/orders?" + urlencode({"site": site_config["id"], "order_id": order_id})
        payload = {"touser": openid, "template_id": template_id,
                   "url": detail_url,
                   "data": {key: {"value": values[source]} for key, source in fields.items()}}
        result = self._api("message/template/send", payload, "unknown", may_send)
        if result is None:
            return None
        msg_id = str(result.get("msgid", ""))
        if result.get("errcode") != 0 or not re.fullmatch(r"[0-9]+", msg_id):
            raise WeChatError("unknown", "微信未返回受理消息 ID")
        return msg_id
