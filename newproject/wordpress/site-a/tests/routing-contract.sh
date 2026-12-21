#!/usr/bin/env bash
# Contract checks for dual entry (run against a live host after deploy).
# Usage: BASE_URL=https://origin-a.example.com ./tests/routing-contract.sh
set -euo pipefail
BASE_URL="${BASE_URL:-https://origin-a.example.com}"
code_root=$(curl -sI -o /dev/null -w '%{http_code}' "$BASE_URL/")
loc=$(curl -sI "$BASE_URL/" | tr -d '\r' | awk 'tolower($1)=="location:"{print $2; exit}')
code_ka=$(curl -sI -o /dev/null -w '%{http_code}' "$BASE_URL/ka/")
html_ka=$(curl -sL "$BASE_URL/ka/")
echo "GET / → $code_root Location: ${loc:-none}"
echo "GET /ka/ → $code_ka"
echo "$code_root" | grep -qE '301|302'
echo "$loc" | grep -q '/ka'
echo "$code_ka" | grep -q '200'
echo "$html_ka" | grep -q 'id="root"'
echo "$html_ka" | grep -q 'oz-store-config\|OZ_STORE'
echo "routing-contract OK"