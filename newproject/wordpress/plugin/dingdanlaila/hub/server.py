"""叮单来啦的站点入口、微信回调和单机投递工作线程。"""
import argparse
import hashlib
import hmac
import json
import logging
import os
import re
import sqlite3
import threading
import time
from http import HTTPStatus
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from .store import BindingOwnerConflict, Store
from .source import fetch_orders
from .portal import Portal, TEMPLATE
from .enroll import Registry
from .wechat import WeChat, WeChatError, status_templates

MAX_BODY = 65536
LOG = logging.getLogger("dingdanlaila")
PAIRS = {"/v1/pair/start", "/v1/pair/status", "/v1/pair/confirm"}


def string(obj, key, maximum=256):
    value = obj.get(key)
    if not isinstance(value, str) or not value.strip() or len(value) > maximum:
        raise ValueError("字段无效：" + key)
    return value


def validate_config(config):
    sites = config.get("sites")
    if not isinstance(sites, dict):
        raise ValueError("sites 必须为对象，首次部署可设为空对象")
    if "public_origin" in config:
        origin = urlsplit(string(config, "public_origin", 2048))
        if (origin.scheme != "https" or not origin.hostname or origin.username or origin.password or
                origin.query or origin.fragment or origin.path not in ("", "/")):
            raise ValueError("public_origin 须为中心 HTTPS 域名")
    secrets = set()
    for key, site in sites.items():
        if not re.fullmatch(r"[A-Za-z0-9_-]{1,64}", key) or not isinstance(site, dict):
            raise ValueError("站点配置无效")
        string(site, "name", 80)
        url = urlsplit(string(site, "admin_url", 2048))
        if (url.scheme != "https" or not url.hostname or url.username or url.password or
                url.query or url.fragment or not url.path.endswith(("/wp-admin/", "/oz-admin/"))):
            raise ValueError("admin_url 应为以 /wp-admin/ 或 /oz-admin/ 结尾的 HTTPS 后台目录")
        secret = string(site, "secret")
        if len(secret) < 32 or secret == "REPLACE_WITH_A_UNIQUE_RANDOM_SECRET" or secret in secrets:
            raise ValueError("每站需要独立的至少 32 字符密钥")
        secrets.add(secret)
    wx = config.get("wechat")
    if not isinstance(wx, dict):
        raise ValueError("缺少微信配置")
    start = config.get("notifications_start_at", 0)
    if start is not None and (type(start) is not int or start < 0):
        raise ValueError("notifications_start_at 应为 Unix 秒数或 null")
    for key in ("app_id", "app_secret", "aes_key", "token"):
        string(wx, key)
    string(config, "database", 4096)
    if start is None:
        return
    if status_templates(wx) and not wx.get("template_id"):
        return
    string(wx, "template_id")
    fields = wx.get("fields")
    sources = {"site_name", "order_number", "amount", "currency", "money", "paid_at", "order_status", "occurred_at"}
    if not isinstance(fields, dict) or not fields or any(
        not re.fullmatch(r"[A-Za-z][A-Za-z0-9_]{0,63}", k) or v not in sources for k, v in fields.items()
    ):
        raise ValueError("请按微信模板设置字段映射")


class Application:
    def __init__(self, store, wechat, sites, portal=None):
        self.portal = portal
        self.store = store
        self.wechat = wechat
        self.sites = sites

    def authenticated_site(self, env, body):
        site = env.get("HTTP_X_DD_SITE", "")
        stamp = env.get("HTTP_X_DD_TIME", "")
        sig = env.get("HTTP_X_DD_SIGNATURE", "")
        if (site not in self.sites or not re.fullmatch(r"[0-9]{1,12}", stamp) or
                abs(int(stamp) - time.time()) > 300 or not re.fullmatch(r"[0-9a-f]{64}", sig)):
            raise PermissionError
        data = (site + "\n" + stamp + "\n" + env["PATH_INFO"] + "\n").encode() + body
        expected = hmac.new(self.sites[site]["secret"].encode(), data, hashlib.sha256).hexdigest()
        if not hmac.compare_digest(expected, sig):
            raise PermissionError
        return site

    def site_request(self, path, site, obj):
        if not isinstance(obj, dict):
            raise ValueError("需要 JSON 对象")
        if path in PAIRS:
            actor = string(obj, "actor", 64)
            session = string(obj, "session", 64)
            if not re.fullmatch(r"[0-9a-f]{64}", session):
                raise ValueError("登录会话无效")
            args = (site, actor, session)
            if path.endswith("/start"):
                pair = self.store.start(*args)
                pair["qr_url"] = self.wechat.qr(pair["token"], max(1, pair["expires_at"] - int(time.time())))
                return pair
            token = string(obj, "token", 128)
            if path.endswith("/status"):
                return self.store.pair_status(*args, token)
            return self.store.confirm(*args, token)
        if path == "/v1/bindings/list":
            return self.store.bindings(site)
        if path == "/v1/bindings/remove":
            ident = obj.get("id")
            if isinstance(ident, bool) or not isinstance(ident, (str, int)):
                raise ValueError("绑定 ID 无效")
            return self.store.remove(site, ident)
        if path == "/v1/events/status":
            return self.store.record_event(site, obj)
        if path == "/v1/events/paid":
            return self.store.paid(site, obj)
        if path == "/v1/deliveries/list":
            return self.store.deliveries(site)
        raise LookupError

    def callback(self, query, method, raw):
        try:
            if method == "GET":
                return self.wechat.verify(query)
            msg = self.wechat.event(query, raw)
        except (ValueError, WeChatError) as exc:
            raise PermissionError from exc
        kind = msg.get("Event", "").lower()
        scene = msg.get("EventKey", "")
        if kind in ("subscribe", "scan", "unsubscribe"):
            actor = string(msg, "FromUserName")
            stamp = int(msg["CreateTime"])
            if kind == "unsubscribe":
                self.store.unsubscribe(actor, stamp)
            elif kind == "scan":
                self.store.scan(scene, actor, stamp)
            elif scene.startswith("qrscene_"):
                self.store.scan(scene[len("qrscene_"):], actor, stamp)
        elif kind == "templatesendjobfinish":
            self.store.receipt(str(msg["MsgID"]), msg.get("Status") == "success")
        return "success"

    def __call__(self, env, start_response):
        path = env["PATH_INFO"]
        if self.portal and path in ("/view/orders", "/view/oauth", TEMPLATE):
            return self.portal(env, start_response)
        method = env["REQUEST_METHOD"]
        status = 200
        try:
            length = int(env.get("CONTENT_LENGTH") or 0)
            if not 0 <= length <= MAX_BODY:
                status, result = 413, {"error": "请求过大"}
            elif (path != "/wechat" and method != "POST") or method not in ("GET", "POST"):
                status, result = 405, {"error": "请求方法无效"}
            else:
                body = env["wsgi.input"].read(length)
                if path == "/wechat":
                    params = parse_qs(env.get("QUERY_STRING", ""), max_num_fields=16)
                    result = self.callback({k: v[0] for k, v in params.items()}, method, body)
                elif path == "/v1/enroll" and isinstance(self.sites, Registry):
                    obj = json.loads(body)
                    if not isinstance(obj, dict):
                        raise ValueError("需要 JSON 对象")
                    result = self.sites.redeem(obj)
                elif path.startswith("/v1/"):
                    site = self.authenticated_site(env, body)
                    result = self.site_request(path, site, json.loads(body))
                else:
                    raise LookupError
        except PermissionError:
            status, result = 403, {"error": "身份验证失败"}
        except BindingOwnerConflict:
            status, result = 409, {"error": "此微信已绑定本站其他后台账号，请在本站先解绑后再绑定。"}
        except (ValueError, KeyError):
            status, result = 400, {"error": "输入、绑定记录或会话无效，请刷新核对"}
        except LookupError:
            status, result = 404, {"error": "接口不存在"}
        except WeChatError:
            status, result = 502, {"error": "微信请求失败，请检查账号配置后重试"}
        except sqlite3.Error:
            LOG.exception("数据库操作失败")
            status, result = 503, {"error": "存储暂不可用"}
        except Exception:
            LOG.exception("中心服务请求异常")
            status, result = 500, {"error": "中心服务处理失败"}
        if isinstance(result, str):
            payload, mime = result.encode(), "text/plain"
        else:
            payload, mime = json.dumps(result, ensure_ascii=False).encode(), "application/json"
        start_response(str(status) + " " + HTTPStatus(status).phrase, [
            ("Content-Type", mime + "; charset=utf-8"), ("Content-Length", str(len(payload))),
            ("Cache-Control", "no-store")])
        return [payload]


def deliver_one(store, wechat, sites):
    job = store.claim()
    if job is None:
        return False
    site = sites.get(job["site"])
    if site is None:
        store.finish(job["id"], "failed", reason="站点已移除")
        return True
    try:
        msgid = wechat.send(dict(site, id=job["site"]), job["event"], job["openid"], lambda: store.can_send(job["id"]))
    except WeChatError as exc:
        store.finish(job["id"], exc.status, reason=str(exc))
    else:
        if msgid is not None:
            store.finish(job["id"], "accepted", msgid=msgid)
    return True


def worker(stop, store, wechat, sites):
    while not stop.is_set():
        try:
            if deliver_one(store, wechat, sites):
                continue
        except Exception:
            LOG.exception("投递任务异常")
        stop.wait(1)


def main():
    from waitress import serve
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config", required=True)
    parser.add_argument("--port", type=int, default=8787)
    args = parser.parse_args()
    config = json.loads(Path(args.config).read_text(encoding="utf-8"))
    validate_config(config)
    os.umask(0o077)
    logging.basicConfig(level=logging.INFO)
    start = config.get("notifications_start_at", 0)
    templates = status_templates(config["wechat"])
    store = Store(config["database"], notifications_start_at=start, enabled_statuses={k: v.get("start_at", 0) for k, v in templates.items()} if templates else None)
    sites = Registry(config["database"], config["sites"])
    origin = config.get("public_origin", "").rstrip("/")
    wechat = WeChat(dict(config["wechat"], public_origin=origin), notifications_enabled=start is not None)
    portal = Portal(config["database"], sites, origin, config["wechat"], fetch_orders) if origin else None
    stop = threading.Event()
    sender = threading.Thread(target=worker, args=(stop, store, wechat, sites), daemon=True)
    if start is not None:
        sender.start()
    try:
        serve(Application(store, wechat, sites, portal), host="127.0.0.1", port=args.port,
              max_request_body_size=MAX_BODY, threads=6)
    finally:
        stop.set()
        if start is not None:
            sender.join(timeout=20)


if __name__ == "__main__":
    main()
