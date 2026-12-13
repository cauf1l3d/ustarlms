"""Reproduce the 13 December package from the FullRC Git tree. No host operations."""
import argparse
import io
import json
from pathlib import Path
import subprocess
import tarfile

from build_connect_broadcast_release import assemble, git_file
from route_scorm_patch import Patch, digest, require

BASE = 'cda99872c413ab20d27b176d12515bfa5c9fd8e5'
RC = 'bdce590db88a9a24d80ac3a2d986a54904caaea6'
PHAR = 'local/ustar/webpush-runtime.phar'
ROOT = Path(__file__).resolve().parents[2]


def images(ref):
    stream = subprocess.check_output(['git', 'archive', ref, 'moodle/local/ustar', 'moodle/theme/ustar'], cwd=ROOT)
    with tarfile.open(fileobj=io.BytesIO(stream)) as tar:
        return {p.name[7:]: tar.extractfile(p).read() for p in tar if p.isfile() and '/tests/' not in p.name}


def operator():
    # Keep the issued migration engine byte-for-byte in Git. Pin each adaptation to its sole site.
    source = git_file(ROOT, RC, 'scripts/infra/workplace_communications_update.py').decode()
    checks = """$ops = ['authorcourses','editmaterials','manageroutes','gradeassessments','manageadaptation',
    'developmentanalytics','managecompetition','managerewardshop','adjustcoin','taskescalation','librarygrant'];
$keys = array_map(fn($op) => 'ustar_op_' . $op, $ops);
$roles = $DB->get_records_list('role', 'shortname', $keys, '', 'shortname,id');
$valid = 0;
foreach ($ops as $op) {
    $id = $roles['ustar_op_' . $op]->id ?? 0;
    if ($id && $DB->record_exists('role_capabilities', ['roleid'=>$id, 'contextid'=>context_system::instance()->id,
            'capability'=>'local/ustar:' . $op, 'permission'=>CAP_ALLOW])) {
        $valid++;
    }
}
echo json_encode([
    'operators' => [count($roles), $valid],"""
    changes = [
        ('Workplace communications update', 'Academy access update'),
        ('2026120300, 2026121000', '2026121000, 2026121300'),
        ('ustar-workplace-communications-20261210', 'ustar-academy-access-bdce590d'),
        ('echo json_encode([', checks),
        ("and status['schema'] == [active] * 4", "and status['schema'] == [True] * 4"),
        ('            return status\n', """            must(status['operators'] == ([11, 11] if active else [0, 0]), 'operator_role_conflict')
            return status
"""),
        ("'schema_changed': True", "'schema_changed': False, 'database_upgrade_required': True"),
        ('optional = (*engine.LOCKS,', """optional = (*engine.LOCKS, 'var/lib/ustar-workplace-navigation-cda99872c413/lock',
                        'var/lib/ustar-workplace-communications-20261210/lock',"""),
    ]
    for old, new in changes:
        require(source.count(old) == 1, 'operator_context_changed:' + old)
        source = source.replace(old, new)
    compile(source, 'update.py', 'exec')
    return source.encode()


def build(path):
    before, after = images(BASE), images(RC)
    fingerprint = digest(''.join(f'{digest(before[p])}  {p}\n' for p in sorted(before)).encode())
    require(len(before) == 686 and fingerprint == '9c723893482eb4013401d3a6cf173b67d784acd1dffa396ab6ff032eff6ef614',
            'unreviewed_owner_baseline')
    require(before.keys() <= after.keys(), 'file_removal')
    files = {'update.py': operator(), 'README.md': (ROOT/'docs/ACADEMY_ACCESS_INSTALL_RU.md').read_bytes()}
    for name in ('route_scorm_patch.py', 'connect_team_release.py'):
        files[name] = git_file(ROOT, RC, 'scripts/infra/' + name)
    content = {}
    for p, raw in sorted(after.items()):
        if before.get(p) == raw:
            continue
        suffix = Path(p).suffix
        if suffix in ('.php', '.js'):
            subprocess.run(['php','-n','-l'] if suffix == '.php' else ['node','--check', '--input-type=module' if '/amd/src/' in p else '--input-type=commonjs'],
                           input=raw, check=True, stdout=subprocess.DEVNULL)
        content[p] = f'source-{len(content):03d}{suffix}'
        files[content[p]] = raw
    require(len(content) == 78 and len(after) == 689, 'unreviewed_delta')
    def describe(tree):
        return {p: Patch.image(raw) for p, raw in tree.items()} | {
            PHAR: {'bytes': 3327440, 'sha256': '29a89f64b42f9292fb971a184d34a1ceda75dc423efa287c80ea3146da83f8c9'}}
    bundle = dict(application_commit=RC, before={BASE:describe(before)}, after=describe(after), content=content)
    files['INSTALL.json'] = json.dumps(bundle, sort_keys=True).encode()
    files['SHA256SUMS'] = ''.join(f'{digest(v)}  {k}\n' for k,v in sorted(files.items())).encode()
    import route_scorm_patch
    assemble(path, files, route_scorm_patch)
    print(path, digest(path.read_bytes()))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('archive', type=Path)
    build(parser.parse_args().archive)
