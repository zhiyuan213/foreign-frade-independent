#!/usr/bin/env python3
"""Add an independent local account encryption key without exposing or rotating it."""
from pathlib import Path
import base64, secrets
p = Path(__file__).resolve().parents[1] / '.env'
s = p.read_text() if p.exists() else ''
if not any(line.startswith('OZPB_ACCOUNTS_KEY=') for line in s.splitlines()):
    with p.open('a') as f:
        f.write('\nOZPB_ACCOUNTS_KEY=' + base64.b64encode(secrets.token_bytes(32)).decode() + '\n')
p.chmod(0o600)
print('Local account key prepared (existing key preserved).')
