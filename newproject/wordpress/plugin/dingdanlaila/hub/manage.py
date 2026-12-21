"""在推送中心宿主机签发站点接入码的小型管理页。"""
import argparse
import hmac
import html
import json
import os
import secrets
from pathlib import Path
from urllib.parse import parse_qs
from wsgiref.simple_server import make_server

from .enroll import Registry

STYLE = """
body{font:16px/1.6 system-ui,sans-serif;background:#f4f4f2;color:#222;margin:0;padding:24px}
main{margin:6vh auto;max-width:560px;padding:32px;background:white;border-radius:12px}
h1{font-size:24px;margin:0}label{display:block;margin-top:16px}input,textarea,button{font:inherit}
input,textarea{display:block;box-sizing:border-box;width:100%;padding:8px}button{margin-top:20px;padding:8px 18px}
"""


def manager(registry, origin, port):
    csrf = secrets.token_urlsafe(32)
    host = "127.0.0.1:" + str(port)
    def app(env, respond):
        status = "200 OK"
        content = ""
        if env.get("HTTP_HOST") != host or env.get("REMOTE_ADDR") != "127.0.0.1" or env["PATH_INFO"] != "/":
            status = "404 Not Found"
        elif env["REQUEST_METHOD"] == "POST":
            try:
                length = int(env.get("CONTENT_LENGTH") or 0)
                if not 0 < length <= 8192 or env.get("HTTP_ORIGIN") != "http://" + host:
                    raise PermissionError
                form = parse_qs(env["wsgi.input"].read(length).decode(), max_num_fields=6)
                if not hmac.compare_digest(form.get("csrf", [""])[0], csrf):
                    raise PermissionError
                code = registry.issue(form["site"][0], form["name"][0], form["admin"][0], origin)
                content = ('<h1>接入码已生成</h1><p>请在目标站的「WooCommerce → 叮单来啦」填写此码。'
                           '有效期 15 分钟。</p><textarea rows="4" readonly>'+html.escape(code)+
                           '</textarea><p><a href="/">为其他站生成接入码</a></p>')
            except PermissionError:
                status = "403 Forbidden"
            except (ValueError, KeyError) as exc:
                status = "400 Bad Request"
                content = '<p>生成失败。'+html.escape(str(exc))+'</p><a href="/">返回</a>'
        elif env["REQUEST_METHOD"] == "GET":
            content = ('<h1>叮单来啦 · 接入新店</h1><form method="post">'
                       '<input type="hidden" name="csrf" value="'+csrf+'">'
                       '<label>店铺名称<input required name="name" maxlength="80"></label>'
                       '<label>唯一站点 ID<input required name="site" pattern="[A-Za-z0-9_-]{1,64}" placeholder="shop-a"></label>'
                       '<label>本站后台地址<input type="url" required name="admin" placeholder="https://shop.example/wp-admin/"></label>'
                       '<button>生成一次性接入码</button></form>')
        else:
            status = "405 Method Not Allowed"
        data = ('<!doctype html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                '<title>叮单来啦 · 新店接入</title><style>'+STYLE+'</style><main>'+content+'</main></html>').encode()
        respond(status, [("Content-Type","text/html; charset=utf-8"),("Content-Length",str(len(data))),
                         ("Cache-Control","no-store"),("Referrer-Policy","no-referrer"),
                         ("Content-Security-Policy","default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; form-action 'self'")])
        return [data]
    return app


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config", required=True)
    parser.add_argument("--port", type=int, default=8788)
    args = parser.parse_args()
    os.umask(0o077)
    config = json.loads(Path(args.config).read_text())
    app = manager(Registry(config["database"], config["sites"]), config["public_origin"], args.port)
    with make_server("127.0.0.1", args.port, app) as http:
        http.serve_forever()


if __name__ == "__main__":
    main()
