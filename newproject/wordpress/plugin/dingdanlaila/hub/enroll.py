"""签发一次性接入码并核验预授权 WordPress 站点。"""
import argparse
import base64
import hashlib
import hmac
import json
import os
import re
import secrets
import sqlite3
import time
from contextlib import closing, contextmanager
from pathlib import Path
from urllib.error import URLError
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener


class _NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def _challenge(url, fields):
    request = Request(url, data=urlencode(fields).encode(), method="POST")
    try:
        with build_opener(_NoRedirect()).open(request, timeout=6) as response:
            result = json.loads(response.read(1025))
        return result if isinstance(result, dict) else {}
    except (URLError, OSError, ValueError):
        return {}


def _url(value, admin=False):
    if not isinstance(value, str) or not value or len(value) > 2048 or re.search(r"[\s\\?#\x00-\x1f\x7f]", value):
        raise ValueError("请输入有效的 HTTPS 地址")
    u = urlsplit(value)
    if (u.scheme != "https" or not u.hostname or u.username is not None or
            any(segment in (".", "..") for segment in u.path.split("/")) or
            (admin and not u.path.endswith(("/wp-admin/", "/oz-admin/")))):
        raise ValueError("站点后台须为以 /wp-admin/ 或 /oz-admin/ 结尾的 HTTPS 地址" if admin else "通知中心地址须使用 HTTPS")
    # Reading .port checks its range. Normalize the default HTTPS port and hostname.
    host = "[" + u.hostname + "]" if ":" in u.hostname else u.hostname
    port = ":" + str(u.port) if u.port not in (None, 443) else ""
    address = "https://" + host + port + u.path
    return address if admin else address.rstrip("/")


def callback_url(admin_url, version, action):
    if version == 2:
        return admin_url.rstrip("/").rsplit("/", 1)[0] + "/ddll/v1/" + action
    legacy = {"enroll-proof": "ddll_enroll_proof", "read-orders": "ddll_read_orders"}
    return admin_url + "admin-post.php?action=" + legacy[action]


_HISTORY = ("pairs", "bindings", "orders", "deliveries")


def _history_tables(db):
    present = {r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE type='table'")}
    return [table for table in _HISTORY if table in present]


def _historical_id(db, key):
    return any(db.execute(f"SELECT 1 FROM {table} WHERE site=? LIMIT 1", (key,)).fetchone()
               for table in _history_tables(db))


class Registry:
    def __init__(self, db_path, static_sites):
        self.path = db_path
        self.static = static_sites
        with self.connection(write=True) as db:
            db.execute("""CREATE TABLE IF NOT EXISTS site_enrollment (
                id TEXT PRIMARY KEY, name TEXT NOT NULL, admin_url TEXT UNIQUE NOT NULL,
                token_hash TEXT UNIQUE NOT NULL, expires INTEGER NOT NULL, secret TEXT
            )""")

            columns = {r[1] for r in db.execute("PRAGMA table_info(site_enrollment)")}
            if "callback_version" not in columns:
                db.execute("ALTER TABLE site_enrollment ADD COLUMN callback_version INTEGER NOT NULL DEFAULT 1")

            first_upgrade = not db.execute(
                "SELECT 1 FROM sqlite_master WHERE type='table' AND name='static_site_identity'"
            ).fetchone()
            db.execute("CREATE TABLE IF NOT EXISTS static_site_identity (id TEXT PRIMARY KEY, admin_url TEXT UNIQUE)")
            for key, site in static_sites.items():
                url = _url(site["admin_url"], admin=True)
                args = (key, url)
                if db.execute("SELECT 1 FROM site_enrollment WHERE id=? OR admin_url=?", args).fetchone():
                    raise ValueError("静态配置与接入码站点的 ID 或后台地址冲突：" + key)
                owner = db.execute("SELECT id,admin_url FROM static_site_identity WHERE id=? OR admin_url=?", args).fetchone()
                if owner:
                    if tuple(owner) != args:
                        raise ValueError("该站点 ID 或后台地址已有历史归属：" + key)
                elif not first_upgrade and _historical_id(db, key):
                    raise ValueError("该站点 ID 已有历史记录，无法核实原站点：" + key)
                else:
                    db.execute("INSERT INTO static_site_identity VALUES (?,?)", args)

            if first_upgrade:
                # Preserve even orphan IDs whose transient pairing records may later expire.
                for table in _history_tables(db):
                    db.execute(f"""INSERT OR IGNORE INTO static_site_identity(id)
                        SELECT DISTINCT site FROM {table} WHERE site NOT IN (
                            SELECT id FROM site_enrollment WHERE secret IS NOT NULL)""")

    @contextmanager
    def connection(self, write=False):
        with closing(sqlite3.connect(self.path, timeout=10)) as db:
            db.row_factory = sqlite3.Row
            with db:
                if write:
                    db.execute("BEGIN IMMEDIATE")
                yield db

    def get(self, key, default=None):
        if key in self.static:
            return self.static[key]
        with self.connection() as db:
            row = db.execute("SELECT id,name,admin_url,secret,callback_version FROM site_enrollment WHERE id=? AND secret IS NOT NULL", (key,)).fetchone()
        if not row:
            return default
        return dict(row, api_url=callback_url(row["admin_url"], row["callback_version"], "read-orders"))

    def __contains__(self, key):
        return self.get(key) is not None

    def __getitem__(self, key):
        site = self.get(key)
        if site is None:
            raise KeyError(key)
        return site

    def issue(self, site_id, name, admin_url, hub_url, ttl=900):
        if not isinstance(site_id, str) or not re.fullmatch(r"[A-Za-z0-9_-]{1,64}", site_id):
            raise ValueError("站点 ID 仅支持 1–64 位字母、数字、下划线和短横线")
        if not isinstance(name, str) or not 1 <= len(name.strip()) <= 80:
            raise ValueError("请输入 1–80 字的站点名称")
        if type(ttl) is not int or not 1 <= ttl <= 86400:
            raise ValueError("接入码有效期须在 1 秒至 24 小时之间")
        url = _url(admin_url, admin=True)
        hub = _url(hub_url)
        token = secrets.token_urlsafe(32)
        token_hash = hashlib.sha256(token.encode()).hexdigest()
        with self.connection(write=True) as db:
            if db.execute("SELECT 1 FROM static_site_identity WHERE id=? OR admin_url=?", (site_id, url)).fetchone() or _historical_id(db, site_id):
                raise ValueError("站点 ID 或后台地址已由历史站点使用")
            owner = db.execute("SELECT id,admin_url,secret FROM site_enrollment WHERE id=? OR admin_url=?", (site_id, url)).fetchone()
            if owner and (owner["secret"] is not None or owner["id"] != site_id or owner["admin_url"] != url):
                raise ValueError("该站点 ID 或后台地址已被使用")
            db.execute("DELETE FROM site_enrollment WHERE (id=? OR admin_url=?) AND secret IS NULL", (site_id, url))
            db.execute("INSERT INTO site_enrollment (id,name,admin_url,token_hash,expires) VALUES (?,?,?,?,?)",
                       (site_id, name.strip(), url, token_hash, int(time.time()) + ttl))
        address = base64.urlsafe_b64encode(hub.encode()).decode().rstrip("=")
        return "DDLL1." + address + "." + token

    def _ticket(self, db, token_hash, url, secret):
        row = db.execute("SELECT * FROM site_enrollment WHERE token_hash=?", (token_hash,)).fetchone()
        if (not row or row["admin_url"] != url or db.execute(
                "SELECT 1 FROM static_site_identity WHERE id=? OR admin_url=?", (row["id"], url)
                ).fetchone() or (row["secret"] is None and _historical_id(db, row["id"])) or
                (row["secret"] is None and row["expires"] <= time.time()) or
                (row["secret"] is not None and not hmac.compare_digest(row["secret"], secret))):
            raise PermissionError("接入码无效、已过期或与本站不匹配")
        return row

    def redeem(self, obj):
        if not isinstance(obj, dict):
            raise ValueError("需要接入参数")
        token, secret = obj.get("token"), obj.get("secret")
        if (not isinstance(token, str) or not re.fullmatch(r"[A-Za-z0-9_-]{43}", token) or
                not isinstance(secret, str) or not re.fullmatch("[a-f0-9]{64}", secret)):
            raise ValueError("接入参数无效")
        url = _url(obj.get("admin_url"), admin=True)
        token_hash = hashlib.sha256(token.encode()).hexdigest()
        with self.connection() as db:
            row = self._ticket(db, token_hash, url, secret)
        result = {"status": "connected", "site": row["id"]}
        if row["secret"] is not None:
            return result

        version = obj.get("callback_version", 1)
        if type(version) is not int or version not in (1, 2):
            raise ValueError("不支持的接入接口版本")
        nonce = secrets.token_hex(24)

        def sign(side):
            return hmac.new(secret.encode(), f"{side}\n{token_hash}\n{nonce}".encode(), hashlib.sha256).hexdigest()

        proof = _challenge(callback_url(row["admin_url"], version, "enroll-proof"),
                           {"id": token_hash, "nonce": nonce, "auth": sign("request")}).get("proof")
        if not isinstance(proof, str) or not re.fullmatch("[a-f0-9]{64}", proof) or not hmac.compare_digest(proof, sign("response")):
            raise PermissionError("无法验证预授权站点的接入请求")
        # Recheck after the callback; concurrent redemption or reissue may have won.
        with self.connection(write=True) as db:
            self._ticket(db, token_hash, url, secret)
            db.execute("UPDATE site_enrollment SET secret=?,callback_version=? WHERE token_hash=? AND secret IS NULL", (secret, version, token_hash))
        return result


def main():
    parser = argparse.ArgumentParser(description="为指定 WordPress 后台签发一次性接入码（15 分钟有效）")
    parser.add_argument("--config", required=True, help="中心配置文件")
    args = parser.parse_args()
    os.umask(0o077)
    config = json.loads(Path(args.config).read_text(encoding="utf-8"))
    registry = Registry(config["database"], config.get("sites", {}))
    try:
        hub = config.get("public_origin") or input("通知中心公网 HTTPS 地址：").strip()
        code = registry.issue(input("站点 ID：").strip(), input("站点名称：").strip(),
                              input("站点完整 HTTPS 后台地址（以 /wp-admin/ 或 /oz-admin/ 结尾）：").strip(), hub)
    except ValueError as exc:
        parser.exit(2, str(exc) + "\n")
    print("请将接入码交给此站管理员：\n" + code)


if __name__ == "__main__":
    main()
