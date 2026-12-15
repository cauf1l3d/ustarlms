#!/usr/bin/env python3
"""Export only versioned plugin/theme blobs into the isolated test input."""
import hashlib
import json
from pathlib import Path
import subprocess

ROOT = Path(__file__).resolve().parents[2]
runtime = json.loads((ROOT / 'tests/stage/runtime.json').read_text())
commit = runtime['upgrade_from_commit']
out = ROOT / '.stage-input/baseline'
if out.exists():
    raise SystemExit('Refusing to overwrite stage input; remove only .stage-input before preparing a fresh run')
manifest = {}
entries = subprocess.check_output(['git', 'ls-tree', '-r', '-z', commit, '--', 'moodle/local/ustar', 'moodle/theme/ustar'], cwd=ROOT)
for entry in entries.split(b'\0'):
    if not entry:
        continue
    meta, raw = entry.split(b'\t')
    mode, kind, oid = meta.decode().split()
    path = Path(raw.decode())
    if mode not in ('100644', '100755') or kind != 'blob' or '..' in path.parts:
        raise SystemExit(f'Unsupported baseline entry: {path}')
    data = subprocess.check_output(['git', 'cat-file', 'blob', oid], cwd=ROOT)
    dest = out / path
    dest.parent.mkdir(parents=True, exist_ok=True)
    dest.write_bytes(data)
    manifest[path.as_posix()] = hashlib.sha256(data).hexdigest()
(out.parent / 'baseline.json').write_text(json.dumps({'commit': commit, 'files': manifest}, indent=2) + '\n')
print(f'STAGE_INPUT_READY commit={commit} files={len(manifest)}')

# Exact pre-workspace production source exercises capability registration with corporate roles.
import io
import tarfile
pr63 = '9b1810d73951756b5b2d747a3aecaae371298bc4'
archive = subprocess.check_output(['git','archive',pr63,'moodle/local/ustar','moodle/theme/ustar'],cwd=ROOT)
with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
    tar.extractall(ROOT / '.stage-input/pr63', filter='data')

# Last owner-confirmed Academy tree, kept separate from historical stage coverage.
access = 'bdce590db88a9a24d80ac3a2d986a54904caaea6'
archive = subprocess.check_output(['git', 'archive', access, 'moodle/local/ustar', 'moodle/theme/ustar'], cwd=ROOT)
with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
    tar.extractall(ROOT / '.stage-input/academy-access', filter='data')

uscoin = 'f67f7e03e070b888670d50b320bbb8b636b42264'
archive = subprocess.check_output(['git', 'archive', uscoin, 'moodle/local/ustar', 'moodle/theme/ustar'], cwd=ROOT)
with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
    tar.extractall(ROOT / '.stage-input/academy-uscoin', filter='data')
