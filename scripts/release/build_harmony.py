"""Academy Harmony release from owner-confirmed USCOIN."""
import argparse
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'scripts/infra'))
import build_academy_access as previous
import route_scorm_patch as engine
from build_connect_broadcast_release import assemble, git_file

BASE = 'f67f7e03e070b888670d50b320bbb8b636b42264'
BASE_HASH = 'cfc908e5c7a825937b46073cc730dfc389c12ea5efc6e3f30242d0d027b682ae'


import build_uscoin


def operator():
    source = build_uscoin.operator().decode()
    for old, new in [
        ('Academy USCOIN update', 'Academy Harmony update'),
        ('2026121300, 2026121500', '2026121500, 2026121501'),
        ('ustar-academy-uscoin-20261215', 'ustar-academy-harmony-20261216'),
        ('optional = (*engine.LOCKS,', "optional = (*engine.LOCKS, 'var/lib/ustar-academy-uscoin-20261215/lock',"),
        ("'operators' => [count($roles), $valid],", """'operators' => [count($roles), $valid],
    'forms' => [ispresent('local_ustar_forms'), ispresent('local_ustar_form_users')],"""),
        ("status['contributions'] is active and status['revision'] is active",
         "status['contributions'] and status['revision'] and status['forms'] == [active, active]"),
    ]:
        engine.require(source.count(old) == 1, 'unexpected_operator:' + old)
        source = source.replace(old, new)
    compile(source, 'update.py', 'exec')
    return source.encode()


def build(path, ref):
    sha = subprocess.check_output(['git', 'rev-parse', '--verify', ref+'^{commit}'], cwd=ROOT, text=True).strip()
    read = lambda name: git_file(ROOT, sha, name)
    for name in ['scripts/release/build_harmony.py', 'scripts/release/build_uscoin.py', 'scripts/infra/build_academy_access.py',
                 'scripts/infra/build_connect_broadcast_release.py', 'scripts/infra/route_scorm_patch.py']:
        engine.require(read(name) == (ROOT/name).read_bytes(), 'dirty_builder')
    before, after = previous.images(BASE), previous.images(sha)
    signature = engine.digest(''.join(f'{engine.digest(before[p])}  {p}\n' for p in sorted(before)).encode())
    engine.require(signature == BASE_HASH and before.keys() <= after.keys(), 'unexpected_baseline')
    engine.require(b'2026121501' in after['local/ustar/version.php'], 'wrong_version')
    files = {'update.py': operator(), 'README.md': read('docs/HARMONY_RC_RU.md')}
    for name in ['route_scorm_patch.py','connect_team_release.py']:
        files[name] = git_file(ROOT, BASE, 'scripts/infra/'+name)
    content = {}
    for name, data in sorted(after.items()):
        if before.get(name) == data:
            continue
        engine.require(name.startswith(('local/ustar/', 'theme/ustar/pix/brand/harmony-')) or name in ('theme/ustar/layout/ustar.php','theme/ustar/templates/shell.mustache'), 'unexpected_scope')
        key = 'source-%03d%s' % (len(content), Path(name).suffix)
        content[name] = key
        files[key] = data
    engine.require(len(content) == 37 and len(after) == 710, 'unexpected_delta')

    def describe(tree):
        return {p: engine.Patch.image(raw) for p, raw in tree.items()} | {
            previous.PHAR: {'bytes': 3327440, 'sha256': '29a89f64b42f9292fb971a184d34a1ceda75dc423efa287c80ea3146da83f8c9'}}

    bundle = dict(application_commit=sha, before={BASE:describe(before)},after=describe(after),content=content)
    files['INSTALL.json'] = json.dumps(bundle, sort_keys=True).encode()
    files['SHA256SUMS'] = ''.join(f'{engine.digest(v)}  {k}\n' for k,v in sorted(files.items())).encode()
    assemble(path, files, engine)
    with tempfile.TemporaryDirectory() as folder, tarfile.open(path) as tar:
        tar.extractall(folder, filter='data')
        subprocess.run([sys.executable,'-I','-B','update.py','--verify'], cwd=folder, check=True)
    print(hashlib.sha256(path.read_bytes()).hexdigest(), path.name)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('archive', type=Path)
    parser.add_argument('--ref', default='HEAD')
    args = parser.parse_args()
    build(args.archive, args.ref)
