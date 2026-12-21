#!/usr/bin/env python3
"""Render a new, isolated site configuration from the blank template.

Run from anywhere:
    python3 scripts/init-site.py [--env-file config/site.env]

The script never talks to production. It writes local environment files, a
generated WordPress site profile, gateway config and optional SaaS env files.
Existing generated secrets are reused so a second run does not rotate keys.
"""
from __future__ import annotations

import argparse
import base64
import json
import os
import re
import secrets
import sys
from pathlib import Path
from urllib.parse import urlsplit, urlunsplit

ROOT = Path(__file__).resolve().parents[1]
SECRETS_PATH = ROOT / "config" / "generated" / "secrets.env"

DEFAULTS = {
    "SITE_A_ADMIN_USER": "site_admin",
    "SITE_B_ADMIN_USER": "site_admin",
    "SITE_A_LOCAL_PORT": "8092",
    "SITE_B_LOCAL_PORT": "8094",
    "RRS_GATEWAY_HOST": "127.0.0.1",
    "RRS_GATEWAY_PORT": "8081",
    "RRS_TRUSTED_PROXIES": "127.0.0.0/8,::1/128",
    "RRS_CLIENT_IP_HEADER": "CF-Connecting-IP",
    "RRS_TIKTOK_ENFORCE": "0",
    "RRS_HTML_REWRITE": "1",
    "SAAS_DISABLE_REGISTRATION": "1",
}

SECRET_KEYS = [
    "RRS_VISITOR_SECRET",
    "RRS_GATEWAY_ADMIN_TOKEN",
    "PAYMENT_SHARED_SECRET",
    "OZPB_RETURN_SECRET",
    "OZPB_ACCOUNTS_KEY",
    "ADMIN_BRIDGE_SECRET",
    "SITE_A_ADMIN_PASSWORD",
    "SITE_B_ADMIN_PASSWORD",
    "SITE_A_DB_PASSWORD",
    "SITE_A_DB_ROOT_PASSWORD",
    "SITE_B_DB_PASSWORD",
    "SITE_B_DB_ROOT_PASSWORD",
    "SAAS_ADMIN_PASSWORD",
    "SAAS_DB_PASSWORD",
    "SAAS_REGISTRATION_CODE",
    "SAAS_L0_REPORT_TOKEN",
]


def fail(message: str) -> "None":
    print("ERROR: " + message, file=sys.stderr)
    raise SystemExit(2)


def parse_env(path: Path) -> dict:
    values = {}
    if not path.exists():
        return values
    for number, raw in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
        line = raw.strip()
        if not line or line.startswith("#"):
            continue
        if "=" not in line:
            fail(f"{path}:{number}: expected KEY=VALUE")
        key, value = line.split("=", 1)
        key = key.strip()
        value = value.strip()
        if not re.fullmatch(r"[A-Z][A-Z0-9_]*", key):
            fail(f"{path}:{number}: invalid key {key!r}")
        if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
            value = value[1:-1]
        elif " #" in value:
            value = value.split(" #", 1)[0].rstrip()
        values[key] = value
    return values


def write_text(path: Path, content: str, mode: int = 0o644) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(path.name + ".tmp")
    tmp.write_text(content, encoding="utf-8")
    os.chmod(tmp, mode)
    os.replace(tmp, path)


def env_text(header: str, values: dict) -> str:
    lines = [header.rstrip(), ""]
    for key, value in values.items():
        if value is not None and value != "":
            lines.append(f"{key}={value}")
    return "\n".join(lines).rstrip() + "\n"


def is_local_host(host: str) -> bool:
    return host in {"localhost", "127.0.0.1", "::1"} or host.endswith(".local")


def normalize_base_url(raw: str, label: str, require_https_public: bool = True) -> str:
    raw = (raw or "").strip()
    if not raw:
        fail(f"{label} is required (see config/site.env.example)")
    parts = urlsplit(raw)
    if parts.scheme not in ("http", "https") or not parts.hostname:
        fail(f"{label} must be a full http(s) URL")
    if parts.username or parts.password or parts.query or parts.fragment:
        fail(f"{label} must not contain credentials, query or fragment")
    if require_https_public and parts.scheme != "https" and not is_local_host(parts.hostname.lower()):
        fail(f"{label} must use HTTPS for a public site")
    path = parts.path.rstrip("/")
    if path and not path.startswith("/"):
        fail(f"{label} has an invalid path")
    return urlunsplit((parts.scheme, parts.netloc.lower(), path, "", ""))


def url_host(url: str) -> str:
    return (urlsplit(url).hostname or "").lower().rstrip(".")


def host_variants(host: str) -> list:
    host = host.lower().rstrip(".")
    if not host or is_local_host(host):
        return [host] if host else []
    return [host, host[4:] if host.startswith("www.") else "www." + host]


def ordered_unique(items) -> list:
    out = []
    for item in items:
        if item and item not in out:
            out.append(item)
    return out


def parse_bool(value: str, label: str) -> bool:
    v = (value or "").strip().lower()
    if v in {"1", "true", "yes", "on"}:
        return True
    if v in {"0", "false", "no", "off", ""}:
        return False
    fail(f"{label} must be 0/1 or true/false")


def parse_port(value: str, label: str) -> int:
    try:
        port = int(value)
    except ValueError:
        fail(f"{label} must be an integer port")
    if not 1 <= port <= 65535:
        fail(f"{label} must be between 1 and 65535")
    return port


def random_secret(existing: dict, key: str, explicit: str, factory) -> str:
    if explicit:
        return explicit
    if existing.get(key):
        return existing[key]
    return factory()


def php_string(value: str) -> str:
    return value.replace("\\", "\\\\").replace("'", "\\'")


def render_php_profile(function_name: str, profile: dict) -> str:
    encoded = json.dumps(profile, ensure_ascii=False, separators=(",", ":"))
    return (
        "<?php\n"
        "/** Generated by scripts/init-site.py. Do not edit by hand; edit config/site.env and re-run. */\n"
        "defined('ABSPATH') || exit;\n"
        f"if (!function_exists('{function_name}')) {{\n"
        f"    function {function_name}(): array {{\n"
        f"        $decoded = json_decode('{php_string(encoded)}', true);\n"
        "        return is_array($decoded) ? $decoded : array();\n"
        "    }\n"
        "}\n"
    )


def main() -> None:
    parser = argparse.ArgumentParser(description="Render a new isolated site configuration from newproject/")
    parser.add_argument("--env-file", default=str(ROOT / "config" / "site.env"), help="site input file (default: config/site.env)")
    args = parser.parse_args()
    env_path = Path(args.env_file).expanduser()
    if not env_path.is_absolute():
        env_path = (Path.cwd() / env_path).resolve()
    if not env_path.exists():
        fail(f"{env_path} not found. Run: cp config/site.env.example config/site.env, then fill it in.")

    raw = parse_env(env_path)
    cfg = dict(DEFAULTS)
    cfg.update({k: v for k, v in raw.items() if v != ""})

    site_id = cfg.get("SITE_ID", "")
    if not re.fullmatch(r"[a-z0-9][a-z0-9_-]{0,39}", site_id):
        fail("SITE_ID must be 1-40 chars: lowercase letters, digits, underscore or hyphen")
    admin_email = cfg.get("ADMIN_EMAIL", "")
    if not re.fullmatch(r"[^@\s]+@[^@\s]+\.[^@\s]+", admin_email):
        fail("ADMIN_EMAIL must be a valid email address")
    for key in ("SITE_A_ADMIN_USER", "SITE_B_ADMIN_USER"):
        if not re.fullmatch(r"[A-Za-z0-9._@-]{1,60}", cfg.get(key, "")):
            fail(f"{key} is invalid")

    a_public = normalize_base_url(cfg.get("SITE_A_PUBLIC_URL", ""), "SITE_A_PUBLIC_URL")
    b_public = normalize_base_url(cfg.get("SITE_B_PUBLIC_URL", ""), "SITE_B_PUBLIC_URL")
    rrs_entry = normalize_base_url(cfg.get("RRS_ENTRY_URL", ""), "RRS_ENTRY_URL")
    a_origin = normalize_base_url(cfg.get("SITE_A_ORIGIN_URL") or a_public, "SITE_A_ORIGIN_URL")
    entry_host = url_host(rrs_entry)
    # RRS only proxies to public http(s) targets. Pointing a route back at the
    # gateway entry would create a proxy loop in production.
    if not is_local_host(entry_host):
        if url_host(a_origin) == entry_host:
            fail("SITE_A_ORIGIN_URL must use a separate technical origin host, not the RRS_ENTRY_URL host (that would loop through RRS)")
        if url_host(b_public) == entry_host:
            fail("SITE_B_PUBLIC_URL must not use the RRS_ENTRY_URL host (that would loop through RRS)")
        if url_host(a_origin) == url_host(b_public):
            fail("SITE_A_ORIGIN_URL and SITE_B_PUBLIC_URL must use different hosts")
    a_port = parse_port(cfg["SITE_A_LOCAL_PORT"], "SITE_A_LOCAL_PORT")
    b_port = parse_port(cfg["SITE_B_LOCAL_PORT"], "SITE_B_LOCAL_PORT")
    if a_port == b_port:
        fail("SITE_A_LOCAL_PORT and SITE_B_LOCAL_PORT must differ")
    gateway_port = parse_port(cfg["RRS_GATEWAY_PORT"], "RRS_GATEWAY_PORT")
    gateway_host = cfg["RRS_GATEWAY_HOST"].strip()
    if not re.fullmatch(r"[A-Za-z0-9.:\[\]-]+", gateway_host):
        fail("RRS_GATEWAY_HOST is invalid")
    if cfg["RRS_CLIENT_IP_HEADER"] not in ("CF-Connecting-IP", "X-Forwarded-For"):
        fail("RRS_CLIENT_IP_HEADER must be CF-Connecting-IP or X-Forwarded-For")
    trusted_proxies = [x.strip() for x in cfg["RRS_TRUSTED_PROXIES"].split(",") if x.strip()]
    if not trusted_proxies:
        fail("RRS_TRUSTED_PROXIES must contain at least one CIDR")

    a_public_hosts = ordered_unique(host for h in (url_host(rrs_entry), url_host(a_public)) for host in host_variants(h))
    a_origin_hosts = ordered_unique(host_variants(url_host(a_origin)))
    b_hosts = ordered_unique(host_variants(url_host(b_public)))

    existing = parse_env(SECRETS_PATH)
    token_hex = lambda: secrets.token_hex(32)
    token_url = lambda: secrets.token_urlsafe(24)
    secrets_map = {}
    secrets_map["RRS_VISITOR_SECRET"] = random_secret(existing, "RRS_VISITOR_SECRET", cfg.get("RRS_VISITOR_SECRET", ""), token_hex)
    secrets_map["RRS_GATEWAY_ADMIN_TOKEN"] = random_secret(existing, "RRS_GATEWAY_ADMIN_TOKEN", cfg.get("RRS_GATEWAY_ADMIN_TOKEN", ""), token_hex)
    secrets_map["PAYMENT_SHARED_SECRET"] = random_secret(existing, "PAYMENT_SHARED_SECRET", cfg.get("PAYMENT_SHARED_SECRET", ""), token_hex)
    # A/B/RRS must share the same payment return signing secret.
    explicit_return = cfg.get("OZPB_RETURN_SECRET", "")
    explicit_rrs_return = cfg.get("RRS_PAYMENT_RETURN_SECRET", "")
    if explicit_return and explicit_rrs_return and explicit_return != explicit_rrs_return:
        fail("OZPB_RETURN_SECRET and RRS_PAYMENT_RETURN_SECRET are both set but differ; A/B/RRS must share the same value")
    payment_return = random_secret(existing, "OZPB_RETURN_SECRET", cfg.get("OZPB_RETURN_SECRET", "") or cfg.get("RRS_PAYMENT_RETURN_SECRET", ""), token_hex)
    secrets_map["OZPB_RETURN_SECRET"] = payment_return
    secrets_map["RRS_PAYMENT_RETURN_SECRET"] = payment_return
    secrets_map["OZPB_ACCOUNTS_KEY"] = random_secret(existing, "OZPB_ACCOUNTS_KEY", cfg.get("OZPB_ACCOUNTS_KEY", ""), lambda: base64.b64encode(secrets.token_bytes(32)).decode())
    secrets_map["ADMIN_BRIDGE_SECRET"] = random_secret(existing, "ADMIN_BRIDGE_SECRET", cfg.get("ADMIN_BRIDGE_SECRET", ""), token_hex)
    for prefix in ("SITE_A", "SITE_B"):
        secrets_map[f"{prefix}_ADMIN_PASSWORD"] = random_secret(existing, f"{prefix}_ADMIN_PASSWORD", cfg.get(f"{prefix}_ADMIN_PASSWORD", ""), token_url)
        secrets_map[f"{prefix}_DB_PASSWORD"] = random_secret(existing, f"{prefix}_DB_PASSWORD", cfg.get(f"{prefix}_DB_PASSWORD", ""), token_hex)
        secrets_map[f"{prefix}_DB_ROOT_PASSWORD"] = random_secret(existing, f"{prefix}_DB_ROOT_PASSWORD", cfg.get(f"{prefix}_DB_ROOT_PASSWORD", ""), token_hex)

    payment_source_id = cfg.get("PAYMENT_SOURCE_ID") or site_id
    if not re.fullmatch(r"[a-z0-9_-]{1,40}", payment_source_id):
        fail("PAYMENT_SOURCE_ID must be 1-40 chars: lowercase letters, digits, underscore or hyphen")
    if len(secrets_map["PAYMENT_SHARED_SECRET"]) < 32:
        fail("PAYMENT_SHARED_SECRET must be at least 32 characters")
    if not 16 <= len(payment_return) <= 256:
        fail("Payment return secret must be 16-256 characters")
    if len(secrets_map["RRS_GATEWAY_ADMIN_TOKEN"]) < 16:
        fail("RRS_GATEWAY_ADMIN_TOKEN must be at least 16 characters")
    if not secrets_map["RRS_VISITOR_SECRET"]:
        fail("RRS_VISITOR_SECRET must not be empty")
    if cfg.get("RRS_EDGE_FINGERPRINT_SECRET") and len(cfg["RRS_EDGE_FINGERPRINT_SECRET"]) < 16:
        fail("RRS_EDGE_FINGERPRINT_SECRET must be at least 16 characters when set")
    try:
        if len(base64.b64decode(secrets_map["OZPB_ACCOUNTS_KEY"], validate=True)) != 32:
            fail("OZPB_ACCOUNTS_KEY must be Base64 of exactly 32 random bytes")
    except Exception:
        fail("OZPB_ACCOUNTS_KEY must be Base64 of exactly 32 random bytes")

    # Optional SaaS control plane.
    saas_email = cfg.get("SAAS_ADMIN_EMAIL", "")
    saas_enabled = bool(saas_email)
    if saas_enabled:
        if not re.fullmatch(r"[^@\s]+@[^@\s]+\.[^@\s]+", saas_email):
            fail("SAAS_ADMIN_EMAIL must be a valid email address")
        saas_base = normalize_base_url(cfg.get("SAAS_BASE_URL", ""), "SAAS_BASE_URL")
        saas_disable_registration = parse_bool(cfg.get("SAAS_DISABLE_REGISTRATION", "1"), "SAAS_DISABLE_REGISTRATION")
        secrets_map["SAAS_ADMIN_PASSWORD"] = random_secret(existing, "SAAS_ADMIN_PASSWORD", cfg.get("SAAS_ADMIN_PASSWORD", ""), token_url)
        secrets_map["SAAS_DB_PASSWORD"] = random_secret(existing, "SAAS_DB_PASSWORD", cfg.get("SAAS_DB_PASSWORD", ""), lambda: secrets.token_hex(24))
        secrets_map["SAAS_REGISTRATION_CODE"] = random_secret(existing, "SAAS_REGISTRATION_CODE", cfg.get("SAAS_REGISTRATION_CODE", ""), lambda: f"{secrets.randbelow(900000) + 100000:06d}")
        secrets_map["SAAS_L0_REPORT_TOKEN"] = random_secret(existing, "SAAS_L0_REPORT_TOKEN", cfg.get("SAAS_L0_REPORT_TOKEN", ""), token_hex)

    secrets_header = (
        "# Generated by scripts/init-site.py. Keep this file private (chmod 600) and out of git.\n"
        f"# SITE_ID={site_id}\n"
        "# Copy the PAYMENT_* / OZPB_* / ADMIN_BRIDGE_* values into the matching WordPress admin screens when ready."
    )
    secrets_values = {"SITE_ID": site_id, "PAYMENT_SOURCE_ID": payment_source_id}
    secrets_values.update(secrets_map)
    write_text(SECRETS_PATH, env_text(secrets_header, secrets_values), 0o600)

    # Site A local environment.
    a_title = cfg.get("SITE_A_NAME") or "Site A"
    a_tagline = cfg.get("SITE_A_TAGLINE", "")
    a_env = {
        "COMPOSE_PROJECT_NAME": f"{site_id}-a-local",
        "SITE_ID": site_id,
        "WP_PORT": str(a_port),
        "WP_URL": f"http://localhost:{a_port}",
        "WP_ADMIN_USER": cfg["SITE_A_ADMIN_USER"],
        "WP_ADMIN_PASSWORD": secrets_map["SITE_A_ADMIN_PASSWORD"],
        "WP_ADMIN_EMAIL": admin_email,
        "WP_TITLE": a_title,
        "WP_TAGLINE": a_tagline,
        "DB_PASSWORD": secrets_map["SITE_A_DB_PASSWORD"],
        "DB_ROOT_PASSWORD": secrets_map["SITE_A_DB_ROOT_PASSWORD"],
    }
    write_text(
        ROOT / "wordpress" / "site-a" / ".env",
        env_text("# Generated local environment for Site A. Do not commit.", a_env),
        0o600,
    )

    # Site B local environment.
    b_title = cfg.get("SITE_B_NAME") or "Site B"
    b_tagline = cfg.get("SITE_B_TAGLINE", "")
    b_env = {
        "COMPOSE_PROJECT_NAME": f"{site_id}-b-local",
        "SITE_ID": site_id,
        "WP_PORT": str(b_port),
        "WP_URL": f"http://localhost:{b_port}",
        "WP_ADMIN_USER": cfg["SITE_B_ADMIN_USER"],
        "WP_ADMIN_PASSWORD": secrets_map["SITE_B_ADMIN_PASSWORD"],
        "WP_ADMIN_EMAIL": admin_email,
        "WP_TITLE": b_title,
        "WP_TAGLINE": b_tagline,
        "DB_PASSWORD": secrets_map["SITE_B_DB_PASSWORD"],
        "DB_ROOT_PASSWORD": secrets_map["SITE_B_DB_ROOT_PASSWORD"],
        "OZPB_ACCOUNTS_KEY": secrets_map["OZPB_ACCOUNTS_KEY"],
    }
    write_text(
        ROOT / "wordpress" / "site-b" / ".env",
        env_text("# Generated local environment for Site B. Do not commit.", b_env),
        0o600,
    )

    # Generated WordPress profiles (non-secret identity/contact/host settings).
    a_profile = {
        "public_hosts": a_public_hosts,
        "origin_hosts": a_origin_hosts,
        "brand_name": a_title if cfg.get("SITE_A_NAME") else "",
        "tagline": a_tagline,
        "company_name": cfg.get("SITE_A_COMPANY_NAME", ""),
        "company_address": cfg.get("SITE_A_COMPANY_ADDRESS", ""),
        "company_phone": cfg.get("SITE_A_COMPANY_PHONE", ""),
        "company_email": cfg.get("SITE_A_COMPANY_EMAIL", ""),
        "company_location": cfg.get("SITE_A_COMPANY_LOCATION", ""),
        "footer_disclaimer": cfg.get("SITE_A_DISCLAIMER", ""),
    }
    write_text(
        ROOT / "wordpress" / "site-a" / "mu-plugins" / "000-site-profile.php",
        render_php_profile("oz_template_site_profile", a_profile),
    )
    b_profile = {
        "public_hosts": b_hosts,
        "origin_hosts": b_hosts,
        "brand_name": b_title if cfg.get("SITE_B_NAME") else "",
        "tagline": b_tagline,
        "company_name": cfg.get("SITE_B_COMPANY_NAME", ""),
        "company_address": cfg.get("SITE_B_COMPANY_ADDRESS", ""),
        "company_phone": cfg.get("SITE_B_COMPANY_PHONE", ""),
        "company_email": cfg.get("SITE_B_COMPANY_EMAIL", ""),
        "company_location": cfg.get("SITE_B_COMPANY_LOCATION", ""),
    }
    write_text(
        ROOT / "wordpress" / "site-b" / "mu-plugins" / "000-site-profile.php",
        render_php_profile("ah_template_site_profile", b_profile),
    )

    # RRS gateway config (contains new random secrets; mode 600).
    template_path = ROOT / "config" / "rrs.config.template.json"
    template = json.loads(template_path.read_text(encoding="utf-8"))
    secret = template.setdefault("server", {})
    secret.update(
        {
            "port": gateway_port,
            "host": gateway_host,
            "mode": "http",
            "trustedProxies": trusted_proxies,
            "clientIPHeader": cfg["RRS_CLIENT_IP_HEADER"],
            "edgeFingerprintSecret": cfg.get("RRS_EDGE_FINGERPRINT_SECRET", ""),
            "paymentReturnSecret": payment_return,
            "paymentReturnSecretPrevious": "",
        }
    )
    vg = template.setdefault("visitorGuard", {})
    vg["secret"] = secrets_map["RRS_VISITOR_SECRET"]
    vg.setdefault("routes", {}).setdefault("user", {})["target"] = a_origin.rstrip("/") + "/"
    vg["routes"].setdefault("bot", {})["target"] = b_public.rstrip("/") + "/"
    vg["routes"]["user"]["mode"] = "proxy"
    vg["routes"]["bot"]["mode"] = "proxy"
    referrer = vg.setdefault("behavior", {}).setdefault("referrer", {})
    referrer["siteDomains"] = a_public_hosts
    expected = cfg.get("RRS_EXPECTED_REFERRER_DOMAINS", "").strip()
    if expected:
        domains = [x.strip().lower() for x in expected.split(",") if x.strip()]
        if not domains or any(not re.fullmatch(r"[a-z0-9.-]+\.[a-z]{2,}", d) for d in domains):
            fail("RRS_EXPECTED_REFERRER_DOMAINS must be comma-separated domain names")
        referrer["expectedDomains"] = domains
    vg.setdefault("tiktok", {})["enforce"] = parse_bool(cfg.get("RRS_TIKTOK_ENFORCE", "0"), "RRS_TIKTOK_ENFORCE")
    vg["htmlRewrite"] = {"enabled": parse_bool(cfg.get("RRS_HTML_REWRITE", "1"), "RRS_HTML_REWRITE")}
    gateway_config = ROOT / "routing" / "rrs" / "gateway" / "config.json"
    write_text(gateway_config, json.dumps(template, ensure_ascii=False, indent=2) + "\n", 0o600)
    write_text(
        ROOT / "routing" / "rrs" / "gateway" / ".env",
        env_text("# Generated gateway admin credential. Do not commit.", {"GATEWAY_ADMIN_TOKEN": secrets_map["RRS_GATEWAY_ADMIN_TOKEN"]}),
        0o600,
    )

    # Optional RRS SaaS control plane environment.
    saas_disabled_note = "SAAS_ADMIN_EMAIL is blank: SaaS control-plane env files were not rendered."
    if saas_enabled:
        saas_disable_registration = parse_bool(cfg.get("SAAS_DISABLE_REGISTRATION", "1"), "SAAS_DISABLE_REGISTRATION")
        local_saas = {
            "DB_PASSWORD": secrets_map["SAAS_DB_PASSWORD"],
            "ADMIN_EMAIL": saas_email,
            "ADMIN_PASSWORD": secrets_map["SAAS_ADMIN_PASSWORD"],
            "REGISTRATION_CODE": secrets_map["SAAS_REGISTRATION_CODE"],
            "DISABLE_REGISTRATION": "true" if saas_disable_registration else "false",
            "L0_REPORT_TOKEN": secrets_map["SAAS_L0_REPORT_TOKEN"],
            "VITE_REGISTRATION_ENABLED": "false" if saas_disable_registration else "true",
            "VITE_REGISTRATION_MODE": "" if saas_disable_registration else "fixed",
            "VITE_DEPLOYMENT_ENV": "local",
        }
        write_text(
            ROOT / "routing" / "rrs" / "saas" / ".env",
            env_text("# Generated local SaaS environment. Do not commit.", local_saas),
            0o600,
        )
        deploy_saas = dict(local_saas)
        deploy_saas.update(
            {
                "SAAS_BASE_URL": saas_base,
                "REQUIRE_SECURE_COOKIE": "true",
                "VITE_REGISTRATION_ENABLED": "false" if saas_disable_registration else "true",
                "VITE_REGISTRATION_MODE": "" if saas_disable_registration else "fixed",
                "VITE_DEPLOYMENT_ENV": "hosted",
            }
        )
        write_text(
            ROOT / "routing" / "rrs" / "saas" / "deploy" / ".env",
            env_text("# Generated production SaaS environment. Do not commit.", deploy_saas),
            0o600,
        )
        saas_disabled_note = f"SaaS: rendered local and deploy env for {saas_base} (admin login and registration mode come from .env; no default code is bundled)."

    print("Initialized site template (no secrets are printed):")
    print(f"  SITE_ID: {site_id}")
    print(f"  Site A public: {a_public}")
    print(f"  Site A origin: {a_origin}")
    print(f"  Site B public: {b_public}")
    print(f"  RRS entry:     {rrs_entry}  ->  gateway {gateway_host}:{gateway_port}")
    print(f"  Local preview: A http://localhost:{a_port}  B http://localhost:{b_port}")
    print("Generated files:")
    for rel in [
        "config/generated/secrets.env",
        "wordpress/site-a/.env",
        "wordpress/site-b/.env",
        "wordpress/site-a/mu-plugins/000-site-profile.php",
        "wordpress/site-b/mu-plugins/000-site-profile.php",
        "routing/rrs/gateway/config.json",
        "routing/rrs/gateway/.env",
    ]:
        print(f"  {rel}")
    print("  " + saas_disabled_note)
    print("Next: read docs/02-新站初始化与本地启动.md, then run the local start scripts or deploy with your own HTTPS reverse proxy.")


if __name__ == "__main__":
    main()
