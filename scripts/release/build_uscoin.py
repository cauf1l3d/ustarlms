"""Reproducible Academy-only migration from the owner-confirmed Dec 13 release."""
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

BASE = 'bdce590db88a9a24d80ac3a2d986a54904caaea6'
BASE_HASH = '1c807c13cbc924ec0eba687668d8e171648fde7fe38d59dae1be46ff16f9aa3c'


def operator():
    source = previous.operator().decode()
    for old, new in [
        ('Academy access update', 'Academy USCOIN update'),
        ('2026121000, 2026121300', '2026121300, 2026121500'),
        ('ustar-academy-access-bdce590d', 'ustar-academy-uscoin-20261215'),
        ('optional = (*engine.LOCKS,', "optional = (*engine.LOCKS, 'var/lib/ustar-academy-access-bdce590d/lock',"),
        ("'schema_changed': False", "'schema_changed': True"),
        ('([11, 11] if active else [0, 0])', '[11, 11]'),
        ("'operators' => [count($roles), $valid],", """'operators' => [count($roles), $valid],
    'contributions' => ispresent('local_ustar_contributions'),
    'revision' => ispresent('local_ustar_contributions') &&
        $manager->field_exists('local_ustar_contributions', 'sourceversion'),"""),
        ("and status['schema'] == [True] * 4", """and status['schema'] == [True] * 4
                 and status['contributions'] is active and status['revision'] is active"""),
    ]:
        engine.require(source.count(old) == 1, 'unexpected_operator:' + old)
        source = source.replace(old, new)
    compile(source, 'update.py', 'exec')
    return source.encode()


def build(path, ref):
    sha = subprocess.check_output(['git', 'rev-parse', '--verify', ref+'^{commit}'], cwd=ROOT, text=True).strip()
    read = lambda name: git_file(ROOT, sha, name)
    for name in ['scripts/release/build_uscoin.py', 'scripts/infra/build_academy_access.py',
                 'scripts/infra/build_connect_broadcast_release.py', 'scripts/infra/route_scorm_patch.py']:
        engine.require(read(name) == (ROOT/name).read_bytes(), 'dirty_builder')
    before, after = previous.images(BASE), previous.images(sha)
    signature = engine.digest(''.join(f'{engine.digest(before[p])}  {p}\n' for p in sorted(before)).encode())
    engine.require(signature == BASE_HASH and before.keys() <= after.keys(), 'unexpected_baseline')
    engine.require(b'2026121500' in after['local/ustar/version.php'], 'wrong_version')
    files = {'update.py': operator(), 'README.md': read('docs/USCOIN_RC_RU.md')}
    for name in ['route_scorm_patch.py','connect_team_release.py']:
        files[name] = git_file(ROOT, BASE, 'scripts/infra/'+name)
    content = {}
    for name, data in sorted(after.items()):
        if before.get(name) == data:
            continue
        engine.require(name.startswith('local/ustar/'), 'unexpected_scope')
        key = 'source-%03d%s' % (len(content), Path(name).suffix)
        content[name] = key
        files[key] = data
    engine.require(len(content) == 26 and len(after) == 692, 'unexpected_delta')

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
