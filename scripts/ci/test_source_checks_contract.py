#!/usr/bin/env python3
"""Exercise the actual CLI inside disposable, isolated Git checkouts."""
from pathlib import Path
import tempfile, subprocess, sys
source=Path(sys.argv[1]).resolve() if len(sys.argv)>1 else Path(__file__).with_name('source_checks.py')
fixture='<?php namespace local_ustar; final class feed_access { public static function require_manager(int $uid): void {} }'
cases={
    'intact':True, 'git_rm':False, 'worktree_missing':False,
    'untracked_replacement':False, 'wrong_class':False,
    'missing_method':False, 'unrelated_tracked_file_missing':False
}
for case,expected in cases.items():
 with tempfile.TemporaryDirectory() as d:
  root=Path(d)
  def write(path,content):
   p=root/path;p.parent.mkdir(parents=True,exist_ok=True);p.write_text(content)
  def git(*args):
   subprocess.run(['git',*args],cwd=root,check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
  git('init','-q')
  write('scripts/ci/source_checks.py',source.read_text())
  write('moodle/local/ustar/db/install.xml','<XMLDB VERSION="1"><TABLES><TABLE NAME="x"><FIELDS><FIELD NAME="id" TYPE="int"/></FIELDS></TABLE></TABLES></XMLDB>')
  write('moodle/local/ustar/version.php','<?php $plugin->version=2;')
  write('moodle/local/ustar/db/upgrade.php','<?php upgrade_plugin_savepoint(true, 2);')
  write('moodle/local/ustar/feed.php',"<?php $PAGE->set_pagelayout('ustar');")
  write('moodle/local/ustar/feed_admin.php',"<?php \\local_ustar\\feed_access::require_manager(2); $PAGE->set_pagelayout('ustar');")
  write('moodle/local/ustar/db/access.php',"<?php // local/ustar:feedcreate local/ustar:feededit local/ustar:feedmanage")
  write('moodle/local/ustar/db/install.php',"<?php // 'ustar_feed_editor' 'local/ustar:feedmanage'")
  write('moodle/theme/ustar/layout/ustar.php',"<?php // '/local/ustar/feed_admin.php'")
  path='moodle/local/ustar/classes/feed_access.php'
  write(path,fixture)
  write('moodle/local/ustar/templates/other.mustache','{{#ok}}ok{{/ok}}')
  write('moodle/local/ustar/other.php','<?php // stub')
  git('add','.')
  if case=='git_rm':git('rm','-f',path)
  if case=='worktree_missing':(root/path).unlink()
  if case=='untracked_replacement':git('rm','-f',path);write(path,fixture)
  if case=='wrong_class':write(path,fixture.replace('class feed_access','class unrelated'))
  if case=='missing_method':write(path,fixture.replace('function require_manager','function other_manager'))
  if case=='unrelated_tracked_file_missing':(root/'moodle/local/ustar/other.php').unlink()
  p=subprocess.run([sys.executable,str(root/'scripts/ci/source_checks.py'),'--skip-php'],cwd=root,capture_output=True,text=True)
  ok=p.returncode==0 and 'CURRENT_SOURCE_OK' in p.stdout
  assert ok==expected,(case,p.returncode,p.stdout,p.stderr)
  if not expected:assert 'SOURCE CONTRACT' in p.stderr,(case,p.stderr)
  print('PASS',case)
