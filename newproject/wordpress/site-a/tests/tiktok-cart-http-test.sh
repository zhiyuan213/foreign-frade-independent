#!/bin/bash
set -eu
jar=$(mktemp)
page=$(mktemp)
trap 'rm -f "$jar" "$page"' EXIT
curl -fsS -c "$jar" -b "$jar" 'http://localhost:8092/?wc-ajax=add_to_cart' --data 'product_id=11&quantity=1' >/dev/null
curl -fsS -c "$jar" -b "$jar" 'http://localhost:8092/?wc-ajax=add_to_cart' --data 'product_id=12&quantity=1' >/dev/null
curl -fsS -c "$jar" -b "$jar" 'http://localhost:8092/checkout/' > "$page"
python3 - "$page" <<'PY'
import re, sys
html = open(sys.argv[1]).read()
events = re.findall(r'ttq\.track\("AddToCart",(.*?)\);', html)
assert len(events) == 2, f'expected two add-to-cart events, got {len(events)}'
assert '"content_id":"11"' in events[0] and '"content_id":"12"' in events[1]
assert 'content_name' not in ''.join(events)
assert 'ttq.track("InitiateCheckout"' in html
print('HTTP cart and checkout test passed')
PY

curl -fsS -c "$jar" -b "$jar" 'http://localhost:8092/checkout/' > "$page"
if rg -q 'ttq.track\("AddToCart"' "$page"; then
  echo 'FAIL: repeated add-to-cart event after refresh' >&2
  exit 1
fi
echo 'HTTP refresh does not repeat cart events'
