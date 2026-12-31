"""R74 role matrix. Python 3.10+, standard library only."""
import argparse
import csv
import hashlib
import json
import os
from collections import Counter, defaultdict
from datetime import datetime, timezone
from pathlib import Path
import subprocess
import xml.etree.ElementTree as ET

HERE = Path(__file__).resolve().parent
ACTORS = ['guest', 'employee', 'manager', 'hr', 'admin']
# First AC for each action (guest). A gate alone never proves a full action.
GATES = {
    'hr_access::can_manage_structure': 228,
    'hr_access::can_grade': 456,
    'library_access::can_grant': 305,
    'chat_groups::can_create': 1277,
    'feed_access::can_create': 1502,
    'feed_access::can_edit': 1503,
    'reward_shop::can_shop': 2552,
    'reward_shop::can_manage': 2556,
}
PROBE = 'r74_matrix_test::test_collect_decisions'


def load(path):
    return json.loads(path.read_text(encoding='utf-8'))


def generate():
    axes = load(HERE / 'axes.json')
    rows = {}
    for obj, scope in axes['objects']:
        for role in axes['roles']:
            for op in axes['actions']:
                rows[f'AC-{len(rows)+1:04d}'] = (role, scope, obj, op)
    if len(rows) != 2700 or len(set(rows.values())) != 2700:
        raise ValueError('Invalid matrix axes')
    return rows


def parse_xml(path):
    results = defaultdict(list)
    for case in ET.parse(path).iter('testcase'):
        cls = case.get('class', '').split('\\')[-1].split('.')[-1]
        name = case.get('name', '').split(' ')[0]
        if case.find('failure') is not None:
            status = 'FAIL'
        elif len(case) or int(case.get('assertions', '0')) <= 0:
            status = 'BLOCKED'
        else:
            status = 'PASS'
        results[cls + '::' + name].append(status)
    return {k: worst(v) for k, v in results.items()}


def worst(statuses):
    return next(x for x in ('FAIL', 'BLOCKED', 'PASS') if x in statuses)


def run(root, out, links):
    exe = root / 'vendor/bin/phpunit'
    config = root / 'phpunit.xml'
    plugin = root / 'public/local/ustar'
    if not (exe.is_file() and config.is_file() and (plugin / 'version.php').is_file()):
        raise SystemExit('Need an initialised isolated Moodle 5.1 PHPUnit root with public/local/ustar')
    fingerprint = hashlib.sha256()
    for path in sorted(plugin.rglob('*.php')):
        fingerprint.update(path.relative_to(plugin).as_posix().encode() + b'\0')
        fingerprint.update(hashlib.sha256(path.read_bytes()).digest())
    manifest = {'utc': datetime.now(timezone.utc).isoformat(), 'plugin_php_sha256': fingerprint.hexdigest(),
                'tool_sha256': {p.name: hashlib.sha256(p.read_bytes()).hexdigest()
                                for p in (Path(__file__), HERE/'r74_matrix_test.php', HERE/'axes.json', HERE/'links.json')},
                'suites': {}}
    results = {}
    files = {k.split('::')[0]: plugin / 'tests' / (k.split('::')[0] + '.php') for k in links}
    files['r74_matrix_test'] = HERE / 'r74_matrix_test.php'
    for name, file in files.items():
        xml = out / (name + '.xml')
        manifest['suites'][name] = 'MISSING'
        if not file.is_file():
            continue
        print('PHPUnit', name, flush=True)
        with (out / (name + '.log')).open('wb') as log:
            try:
                code = subprocess.run([str(exe), '-c', str(config), '--log-junit', str(xml), str(file)],
                                      cwd=root, env={**os.environ, 'R74_OUTPUT': str(out)}, stdout=log,
                                      stderr=subprocess.STDOUT, timeout=600).returncode
                cases = parse_xml(xml)
                if not cases or any(not k.startswith(name + '::') for k in cases):
                    raise ValueError('Missing or unexpected class')
                if code:
                    cases = {k: 'BLOCKED' if v == 'PASS' else v for k, v in cases.items()}
                manifest['suites'][name] = code
                results.update(cases)
            except (OSError, ET.ParseError, ValueError, subprocess.TimeoutExpired) as exc:
                manifest['suites'][name] = type(exc).__name__
    (out / 'manifest.json').write_text(json.dumps(manifest, indent=2))
    (out / 'tests.json').write_text(json.dumps(results, indent=2))
    obs = {}
    if results.get(PROBE) == 'PASS' and (out / 'observations.json').is_file():
        obs = load(out / 'observations.json')
    complete = all(v == 0 for v in manifest['suites'].values()) and all(
        results.get(k) == 'PASS' for k in [*links, PROBE]) and set(results.values()) == {'PASS'}
    return results, obs, complete


def report(rows, links, tests, obs, policy, out, executed):
    refs = defaultdict(list)
    for key, ids in links.items():
        for ac in ids:
            if ac not in rows:
                raise ValueError(ac)
            refs[ac].append(key)
    gates = {f'AC-{base+15*i:04d}': (actor, gate)
             for i, actor in enumerate(ACTORS) for gate, base in GATES.items()}
    unknown = set(policy) - set(rows)
    if unknown:
        raise ValueError(unknown)
    counts = Counter()
    with (out / 'matrix.csv').open('w', encoding='utf-8-sig', newline='') as stream:
        writer = csv.writer(stream)
        writer.writerow(['ID', 'Роль', 'Область', 'Объект', 'Операция', 'Метод', 'Факт метода',
                         'Ожидание метода', 'Основание', 'Сравнение метода', 'Смежные тесты', 'Приёмка'])
        for ac, row in rows.items():
            actor, gate = gates.get(ac, ('', ''))
            value = obs.get(actor, {}).get(gate)
            actual = ('ALLOW' if value else 'DENY') if type(value) is bool else ''
            rule = policy.get(ac, {})
            expected, source = rule.get('expected', ''), rule.get('source', '').strip()
            if ac in policy and (not source or source.startswith(('=', '+', '-', '@')) or
                                 rule.get('gate') != gate or not gate or expected not in ('ALLOW', 'DENY')):
                raise ValueError('Invalid policy ' + ac)
            comparison = 'UNMAPPED'
            if gate:
                comparison = 'BLOCKED' if executed else 'NOT_RUN'
                if actual:
                    comparison = 'POLICY' if not expected else ('PASS' if actual == expected else 'FAIL')
            related = [key + '=' + tests.get(key, 'BLOCKED' if executed else 'NOT_RUN') for key in refs.get(ac, [])]
            counts[comparison] += 1
            writer.writerow([ac, *row, gate, actual, expected, source, comparison, ' | '.join(related),
                             'REVIEW' if expected else 'POLICY'])
    summary = {'rows': len(rows), 'gate_checks': dict(counts), 'linked_AC': len(refs),
               'unique_AC_with_gate_or_link': len(set(gates) | set(refs)), 'tests': dict(Counter(tests.values())),
               'automatic_acceptances': 0}
    (out / 'summary.json').write_text(json.dumps(summary, indent=2))
    print(json.dumps(summary))
    return counts


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--isolated-moodle', type=Path, help='Disposable, initialised PHPUnit instance ONLY')
    parser.add_argument('--out', type=Path, required=True, help='New private directory outside the web root')
    parser.add_argument('--policy', type=Path, help='Reviewed JSON for named gates')
    args = parser.parse_args()
    os.umask(0o077)
    out = args.out.resolve()
    rows, links = generate(), load(HERE / 'links.json')
    policy = load(args.policy) if args.policy else {}
    root = args.isolated_moodle.resolve() if args.isolated_moodle else None
    if root and out.is_relative_to(root / 'public'):
        parser.error('Output inside web root')
    out.mkdir(mode=0o700, parents=True, exist_ok=False)
    tests, obs, ok = run(root, out, links) if root else ({}, {}, True)
    counts = report(rows, links, tests, obs, policy, out, bool(root))
    if counts['FAIL'] or 'FAIL' in tests.values():
        return 1
    return 2 if not ok or counts['BLOCKED'] else 0


if __name__ == '__main__':
    raise SystemExit(main())
