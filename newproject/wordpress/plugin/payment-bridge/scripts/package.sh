#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
mkdir -p ../dist
python3 - <<'PY'
import re
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED
root = Path('payment-bridge')
version = re.search(r'Version:\s*([0-9.]+)', (root/'payment-bridge.php').read_text()).group(1)
output = f'../dist/payment-bridge-{version}.zip'
with ZipFile(output, 'w', ZIP_DEFLATED) as archive:
    for file in sorted(root.rglob('*')):
        if file.is_file() and ('tests' not in file.parts and 'scripts' not in file.parts) and file.name not in ('.DS_Store', '.gitignore'):
            archive.write(file, file.as_posix())
print(output)
PY
