"""Contract checks for the current-code CI gate. No Docker or production access."""
from pathlib import Path
import unittest
import yaml

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / '.github/workflows/ustar-review-gate.yml'
RUNNER = ROOT / 'tests/stage/run_current_native.sh'
BASE = '3f4b97c91670c1db42ec9822c16aa51ca99c1fd9'

class CurrentNativeCIContract(unittest.TestCase):
    def setUp(self):
        self.workflow = yaml.safe_load(WORKFLOW.read_text())
        self.jobs = self.workflow['jobs']

    def test_exact_current_baseline_and_both_pinned_runtimes(self):
        job = self.jobs['current-native']
        entries = job['strategy']['matrix']['include']
        self.assertEqual({x['compose'] for x in entries},
                         {'tests/stage/compose.yaml', 'tests/stage/patch-compose.yaml'})
        commands = '\n'.join(x.get('run', '') for x in job['steps'])
        self.assertIn(BASE, commands)
        self.assertIn('git merge-base --is-ancestor', commands)
        self.assertIn('run_current_native.sh', commands)
        self.assertNotIn('--publish', commands)

    def test_current_native_scope_required_in_pr_gate(self):
        source = self.jobs['source']
        self.assertIn('current_native', source['outputs'])
        gate = self.jobs['pr-gate']
        self.assertIn('current-native', gate['needs'])
        self.assertIn('connect-db', gate['needs'])
        self.assertIn('source', gate['needs'])
        self.assertIn('studio-browser', gate['needs'])
        self.assertIn('route-editor-http', gate['needs'])
        self.assertIn('current-native', self.jobs['gate']['needs'])
        self.assertEqual(self.workflow['permissions']['contents'], 'read')

    def test_native_script_keeps_fresh_upgrade_repeat_and_task_regression(self):
        script = RUNNER.read_text()
        self.assertIn('test "$PWD" = /stage', script)
        self.assertIn('test ! -e /stage/moodle', script)
        self.assertIn('schema-current-fresh.json', script)
        self.assertIn('schema-current-upgrade.json', script)
        self.assertIn('schema-current-repeat.json', script)
        self.assertIn('cmp /artifacts/schema-current-upgrade.json /artifacts/schema-current-fresh.json', script)
        self.assertIn('cmp /artifacts/schema-current-upgrade.json /artifacts/schema-current-repeat.json', script)
        for suite in ['employee_roles', 'task_workspace', 'workplace', 'workplace_communications',
                      'communication', 'home_layout', 'material_catalog', 'reward_workspace']:
            self.assertIn(suite, script)
        self.assertIn('--fail-on-empty-test-suite', script)
        self.assertIn('test "$failed" -eq 0', script)

    def test_source_contract_regression_runs_in_ci(self):
        steps = self.jobs['source']['steps']
        self.assertTrue(any('scripts/ci/test_source_checks_contract.py' in s.get('run','') for s in steps))
