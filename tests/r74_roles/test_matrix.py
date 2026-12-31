import csv
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import matrix as m


class TestMatrix(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.out = Path(tmp.name)
        self.rows = m.generate()
        self.links = m.load(m.HERE / 'links.json')

    def test_order(self):
        self.assertEqual(len(self.rows), 2700)
        self.assertEqual(self.rows['AC-0001'], ('Гость', 'Свой профиль', 'Профиль', 'Чтение'))
        self.assertEqual(self.rows['AC-2700'][-1], 'Массовое изменение')
        self.assertEqual(self.rows['AC-0273'][0], 'HR')

    def test_preview(self):
        c = m.report(self.rows, self.links, {}, {}, {}, self.out, False)
        self.assertEqual(c['NOT_RUN'], 40)
        summary = m.load(self.out / 'summary.json')
        self.assertEqual(summary['unique_AC_with_gate_or_link'], 56)
        self.assertEqual(summary['linked_AC'], 20)
        with (self.out / 'matrix.csv').open(encoding='utf-8-sig') as f:
            records = list(csv.DictReader(f))
        self.assertEqual(len(records), 2700)
        self.assertTrue(all(x['Приёмка'] == 'POLICY' for x in records))

    def test_policy(self):
        key = 'hr_access::can_manage_structure'
        policy = {'AC-0273': dict(expected='DENY', gate=key, source='fixture')}
        for val, status in [(True, 'FAIL'), (False, 'PASS'), (None, 'BLOCKED')]:
            c = m.report(self.rows, self.links, {}, {'hr': {key: val}}, policy, self.out, True)
            self.assertGreater(c[status], 0)
            self.assertEqual(m.load(self.out / 'summary.json')['automatic_acceptances'], 0)
        policy['AC-0273']['gate'] = 'wrong'
        with self.assertRaises(ValueError):
            m.report(self.rows, self.links, {}, {}, policy, self.out, True)

    def test_junit(self):
        file = self.out / 'a.xml'
        file.write_text(r'''<testsuite>
          <testcase class="local_ustar\a_test" name="test_one" assertions="2"/>
          <testcase class="a_test" name="test_two" assertions="0"><skipped/></testcase>
          <testcase class="a_test" name="test_three with data set 1" assertions="1"/>
          <testcase class="a_test" name="test_three with data set 2" assertions="1"><failure/></testcase>
          <testcase class="a_test" name="test_four"><error/></testcase>
        </testsuite>''')
        self.assertEqual(m.parse_xml(file), {'a_test::test_one': 'PASS', 'a_test::test_two': 'BLOCKED',
                                              'a_test::test_three': 'FAIL', 'a_test::test_four': 'BLOCKED'})

    def test_missing_suites(self):
        for name in ['phpunit.xml', 'vendor/bin/phpunit', 'public/local/ustar/version.php']:
            path = self.out / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.touch()
        with patch.object(m.subprocess, 'run', side_effect=OSError):
            tests, obs, ok = m.run(self.out, self.out, self.links)
        self.assertFalse(ok)
        self.assertEqual((tests, obs), ({}, {}))
        self.assertEqual(list(m.load(self.out / 'manifest.json')['suites'].values()).count('MISSING'), 9)


if __name__ == '__main__':
    unittest.main()
