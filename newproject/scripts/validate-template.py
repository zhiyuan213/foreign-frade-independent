#!/usr/bin/env python3
"""Validate that newproject is still a clean, publishable blank template.

    python3 scripts/validate-template.py --clean

--clean additionally fails if generated env files, runtime configs, secrets,
node_modules, backups, logs or site-profile PHP files exist in the template.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]

GENERATED_PATHS = [
    "config/site.env",
    "config/generated",
    "wordpress/site-a/.env",
    "wordpress/site-b/.env",
    "wordpress/site-a/mu-plugins/000-site-profile.php",
    "wordpress/site-b/mu-plugins/000-site-profile.php",
    "routing/rrs/gateway/config.json",
    "routing/rrs/gateway/.env",
    "routing/rrs/gateway/runtime.json",
    "routing/rrs/gateway/state",
    "routing/rrs/saas/.env",
    "routing/rrs/saas/deploy/.env",
]

REQUIRED_PATHS = [
    "README.md",
    ".gitignore",
    "config/site.env.example",
    "config/rrs.config.template.json",
    "scripts/init-site.py",
    "scripts/validate-template.py",
    "wordpress/site-a/style.css",
    "wordpress/site-a/functions.php",
    "wordpress/site-a/compose.yaml",
    "wordpress/site-a/mu-plugins/oz-000-site-helpers.php",
    "wordpress/site-b/theme/site-b/style.css",
    "wordpress/site-b/theme/site-b/functions.php",
    "wordpress/site-b/compose.yaml",
    "wordpress/site-b/mu-plugins/ah-000-site-helpers.php",
    "wordpress/plugin/payment-bridge/payment-bridge.php",
    "wordpress/plugin/admin-bridge/admin-bridge.php",
    "routing/rrs/gateway/Dockerfile",
    "routing/rrs/gateway/compose.yaml",
    "routing/rrs/gateway/go.mod",
    "routing/rrs/saas/Dockerfile",
    "routing/rrs/saas/compose.yaml",
    "routing/rrs/saas/deploy/compose.yaml",
]

TEXT_SUFFIXES = {
    ".php", ".inc", ".js", ".mjs", ".cjs", ".jsx", ".ts", ".tsx", ".json", ".yaml", ".yml",
    ".md", ".txt", ".sh", ".py", ".css", ".html", ".conf", ".service", ".timer", ".toml", ".go",
    ".mod", ".sum", ".example", ".template", ".xml", ".sql",
}
TEXT_NAMES = {".gitignore", ".dockerignore", "Dockerfile", "Procfile"}

FORBIDDEN_PATTERNS = {
    "old production domain": re.compile(r"(?i)\b(?:ozkama\.com|ozkamagra\.com|ozlookus\.com|roorush\.com|faceaii\.com)\b"),
    "old production IP": re.compile(r"\b(?:209\.38\.85\.192|129\.204\.38\.194|108\.165\.64\.200)\b"),
    "old operator/contact data": re.compile(r"(?i)(?:Ozbun|ozkamasupport|usngn2021|61469075017|15659927257|\+852\s*5266)"),
    "old hardcoded admin/registration value": re.compile(r"\b(?:alder_admin|ozka_admin|888888)\b"),
    "old pixel identifier": re.compile(r"1321170456705776"),
    "hardcoded Meta token-like literal": re.compile(r"\bEAA(?:B|W|Test)[A-Za-z0-9]{16,}"),
    "private key material": re.compile(r"-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----"),
    "Stripe live-like secret": re.compile(r"\bsk_live_[A-Za-z0-9]{12,}"),
    "GitHub token-like literal": re.compile(r"\bgh[pousr]_[A-Za-z0-9]{20,}"),
}

DISALLOWED_FILENAMES = {
    ".DS_Store", ".production-access.txt", ".local-install.log", "meta-pixel-local.php",
}
DISALLOWED_SUFFIXES = {".pem", ".key", ".zip", ".tar", ".tgz", ".sqlite", ".sqlite3"}
DISALLOWED_DIRS = {"backups", "artifacts", "logs", ".local", "node_modules"}
SKIP_DIRS = {"node_modules", "__pycache__", ".git"}


def read_env_template(path: Path) -> dict:
    values = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        stripped = line.strip()
        if not stripped or stripped.startswith("#") or "=" not in stripped:
            continue
        key, value = stripped.split("=", 1)
        values[key.strip()] = value.strip()
    return values


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--clean", action="store_true", help="also require no generated files/runtime state")
    args = parser.parse_args()
    errors = []

    for rel in REQUIRED_PATHS:
        if not (ROOT / rel).is_file():
            errors.append(f"missing required file: {rel}")

    if args.clean:
        for rel in GENERATED_PATHS:
            if (ROOT / rel).exists():
                errors.append(f"generated file/directory must not exist in clean template: {rel}")
        for base, dirs, files in os.walk(ROOT):
            for dirname in list(dirs):
                rel_dir = (Path(base) / dirname).relative_to(ROOT)
                if dirname in DISALLOWED_DIRS:
                    errors.append(f"private/local/cache directory present: {rel_dir}")
                    dirs.remove(dirname)
                elif dirname in SKIP_DIRS or dirname == ".vite":
                    dirs.remove(dirname)
            for filename in files:
                p = Path(base) / filename
                rel = p.relative_to(ROOT)
                if filename in DISALLOWED_FILENAMES:
                    errors.append(f"private/local artifact present: {rel}")
                if filename == ".env" or (filename.startswith(".env.") and filename != ".env.example"):
                    errors.append(f"real env file present: {rel}")
                if p.suffix.lower() in DISALLOWED_SUFFIXES:
                    errors.append(f"backup/archive/key-like file present: {rel}")
                if p.suffix.lower() == ".sql" and not (filename == "schema.sql" or p.parent.name in {"migrations", "drizzle"}):
                    errors.append(f"unexpected database dump/sql file present: {rel}")

    env_path = ROOT / "config" / "site.env.example"
    if env_path.is_file():
        env = read_env_template(env_path)
        for key in ["SITE_ID", "ADMIN_EMAIL", "SITE_A_PUBLIC_URL", "SITE_B_PUBLIC_URL", "RRS_ENTRY_URL"]:
            if env.get(key, "missing") != "":
                errors.append(f"config/site.env.example: {key} must be blank in the clean template")
        for key in ["SITE_A_NAME", "SITE_B_NAME", "SAAS_ADMIN_EMAIL", "SAAS_BASE_URL"]:
            if env.get(key, "") != "":
                errors.append(f"config/site.env.example: {key} must be blank")
        for key, value in env.items():
            if re.search(r"(?i)secret|password|token|key", key) and value and not key.startswith("RRS_EDGE_FINGERPRINT_SECRET"):
                errors.append(f"config/site.env.example: secret-like key {key} must not contain a value")

    cfg_path = ROOT / "config" / "rrs.config.template.json"
    if cfg_path.is_file():
        try:
            cfg = json.loads(cfg_path.read_text(encoding="utf-8"))
            server = cfg.get("server", {})
            vg = cfg.get("visitorGuard", {})
            checks = [
                ("server.trustedProxies", server.get("trustedProxies"), []),
                ("server.edgeFingerprintSecret", server.get("edgeFingerprintSecret"), ""),
                ("server.paymentReturnSecret", server.get("paymentReturnSecret"), ""),
                ("server.paymentReturnSecretPrevious", server.get("paymentReturnSecretPrevious"), ""),
                ("visitorGuard.secret", vg.get("secret"), ""),
                ("visitorGuard.routes.user.target", vg.get("routes", {}).get("user", {}).get("target"), ""),
                ("visitorGuard.routes.bot.target", vg.get("routes", {}).get("bot", {}).get("target"), ""),
                ("visitorGuard.behavior.referrer.siteDomains", vg.get("behavior", {}).get("referrer", {}).get("siteDomains"), []),
            ]
            for name, actual, wanted in checks:
                if actual != wanted:
                    errors.append(f"rrs.config.template.json: {name} must be empty (found {actual!r})")
        except Exception as exc:
            errors.append(f"rrs.config.template.json: invalid JSON: {exc}")

    file_count = 0
    for base, dirs, files in os.walk(ROOT):
        dirs[:] = [d for d in dirs if d not in SKIP_DIRS and d not in DISALLOWED_DIRS and d != ".vite"]
        for name in files:
            p = Path(base) / name
            if any(part in SKIP_DIRS for part in p.parts):
                continue
            rel = p.relative_to(ROOT)
            if rel.as_posix() == "scripts/validate-template.py":
                continue
            if name in DISALLOWED_FILENAMES:
                if not args.clean:
                    errors.append(f"private/local artifact present: {rel}")
                continue
            if p.suffix.lower() in DISALLOWED_SUFFIXES:
                if not args.clean:
                    errors.append(f"backup/archive/key-like file present: {rel}")
                continue
            if p.suffix.lower() not in TEXT_SUFFIXES and name not in TEXT_NAMES:
                continue
            if p.stat().st_size > 3_000_000:
                continue
            try:
                text = p.read_text(encoding="utf-8")
            except (UnicodeDecodeError, OSError):
                continue
            file_count += 1
            for line_no, line in enumerate(text.splitlines(), 1):
                for label, pattern in FORBIDDEN_PATTERNS.items():
                    if pattern.search(line):
                        errors.append(f"{rel}:{line_no}: {label}")

    if errors:
        print(f"Template validation FAILED ({len(errors)} issue(s)):")
        for item in errors[:200]:
            print(" - " + item)
        if len(errors) > 200:
            print(f" ... and {len(errors)-200} more")
        raise SystemExit(1)
    print(f"Template validation PASS ({file_count} text files scanned; clean={'yes' if args.clean else 'not required'})")


if __name__ == "__main__":
    main()
