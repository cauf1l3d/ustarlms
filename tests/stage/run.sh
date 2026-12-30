#!/usr/bin/env bash
set -euo pipefail
trap 'code=$?; if [ "$code" -ne 0 ]; then tail -n 60 /artifacts/*.log 2>/dev/null || true; fi; exit "$code"' EXIT
test "$PWD" = /stage
test -d /source/.stage-input/baseline/moodle/local/ustar
test ! -e /stage/moodle
mkdir -p /artifacts /stage/data/stage_ /stage/data/fresh_ /stage/phpunitdata
cp -a /opt/moodle /stage/moodle
cp /source/tests/stage/config.php /stage/moodle/config.php
install_sources() {
    local source_path="$1"
    # These paths are inside the newly created disposable /stage tree only.
    rm -rf /stage/moodle/public/local/ustar /stage/moodle/public/theme/ustar
    cp -a "$source_path/local/ustar" /stage/moodle/public/local/ustar
    cp -a "$source_path/theme/ustar" /stage/moodle/public/theme/ustar
}
install_site() {
    php admin/cli/install_database.php --agree-license --adminpass='Fixture-Only-Password1!' \
        --adminemail=stage@example.invalid --fullname='USTAR synthetic stage' --shortname=ustar-stage
}
cd /stage/moodle
install_site > /artifacts/install-core.log 2>&1
install_sources /source/.stage-input/baseline/moodle
# The historical baseline cannot fresh-install before capabilities exist.
# Explicit fixture preparation models an already-installed production system.
# The candidate fresh-install below does NOT use this preparation.
php /source/tests/stage/register_baseline_capabilities.php > /artifacts/baseline-preparation.log 2>&1
php admin/cli/upgrade.php --non-interactive > /artifacts/install-baseline.log 2>&1
php /source/tests/stage/board_migration_fixture.php seed > /artifacts/board-seed.log 2>&1
USTAR_STAGE_PREFIX=stage_ php /source/tests/stage/adaptation_reset_fixture.php seed > /artifacts/adaptation-reset-seed.log 2>&1
USTAR_STAGE_PREFIX=stage_ bash /source/tests/stage/authenticated_shell_smoke.sh broken-baseline 2>&1 | tee /artifacts/authenticated-shell-baseline.log
install_sources /source/moodle
php admin/cli/upgrade.php --non-interactive > /artifacts/upgrade.log 2>&1
php /source/tests/stage/board_migration_fixture.php verify > /artifacts/board-upgrade.log 2>&1
USTAR_STAGE_PREFIX=stage_ php /source/tests/stage/adaptation_reset_fixture.php verify > /artifacts/adaptation-reset-upgrade.log 2>&1
php /source/tests/stage/schema_snapshot.php > /artifacts/schema-upgraded.json
php admin/cli/upgrade.php --non-interactive > /artifacts/upgrade-repeat.log 2>&1
php /source/tests/stage/board_migration_fixture.php verify > /artifacts/board-repeat.log 2>&1
USTAR_STAGE_PREFIX=stage_ php /source/tests/stage/adaptation_reset_fixture.php verify > /artifacts/adaptation-reset-repeat.log 2>&1
php /source/tests/stage/schema_snapshot.php > /artifacts/schema-repeat.json
cmp /artifacts/schema-upgraded.json /artifacts/schema-repeat.json
USTAR_STAGE_PREFIX=fresh_ install_site > /artifacts/install-fresh.log 2>&1
USTAR_STAGE_PREFIX=fresh_ php /source/tests/stage/schema_snapshot.php > /artifacts/schema-fresh.json
cmp /artifacts/schema-upgraded.json /artifacts/schema-fresh.json
# Prove the exact December migration independently of the older role-upgrade fixtures.
mkdir -p /stage/data/coinx_
install_sources /source/.stage-input/academy-access/moodle
USTAR_STAGE_PREFIX=coinx_ install_site > /artifacts/install-academy-access.log 2>&1
USTAR_STAGE_PREFIX=coinx_ php /source/tests/stage/schema_snapshot.php > /artifacts/schema-1300.json
install_sources /source/.stage-input/academy-uscoin/moodle
USTAR_STAGE_PREFIX=coinx_ php admin/cli/upgrade.php --non-interactive > /artifacts/upgrade-to-1500.log 2>&1
USTAR_STAGE_PREFIX=coinx_ php /source/tests/stage/schema_snapshot.php > /artifacts/schema-1500.json
install_sources /source/moodle
for round in first repeat; do
    USTAR_STAGE_PREFIX=coinx_ php admin/cli/upgrade.php --non-interactive > "/artifacts/upgrade-uscoin-$round.log" 2>&1
    USTAR_STAGE_PREFIX=coinx_ php /source/tests/stage/schema_snapshot.php > "/artifacts/schema-uscoin-$round.json"
    cmp /artifacts/schema-fresh.json "/artifacts/schema-uscoin-$round.json"
done
php -r '$old=json_decode(file_get_contents("/artifacts/schema-1300.json"),true);
    $new=json_decode(file_get_contents("/artifacts/schema-uscoin-first.json"),true);
    unset($new["local_ustar_forms"],$new["local_ustar_form_users"]);
    if ($new!==json_decode(file_get_contents("/artifacts/schema-1500.json"),true)) {exit(1);}
    unset($new["local_ustar_contributions"]);
    if (count($old)!==126 || $old!==$new) {exit(1);}'
echo 'ACADEMY_1300_TO_1501_REPEAT_SCHEMA=PASS'

# Regression for the actual production incident: upgrade from PR63 with corporate roles.
mkdir -p /stage/data/pr63_
install_sources /source/.stage-input/pr63/moodle
USTAR_STAGE_PREFIX=pr63_ install_site > /artifacts/install-pr63.log 2>&1
USTAR_STAGE_PREFIX=pr63_ php /source/tests/stage/workspace_roles_fixture.php before > /artifacts/pr63-roles-before.log 2>&1
install_sources /source/moodle
USTAR_STAGE_PREFIX=pr63_ php admin/cli/upgrade.php --non-interactive > /artifacts/upgrade-pr63.log 2>&1
USTAR_STAGE_PREFIX=pr63_ php /source/tests/stage/workspace_roles_fixture.php after > /artifacts/pr63-roles-after.log 2>&1
USTAR_STAGE_PREFIX=pr63_ php admin/cli/upgrade.php --non-interactive > /artifacts/upgrade-pr63-repeat.log 2>&1
httpresult=0
if ! USTAR_STAGE_PREFIX=stage_ bash /source/tests/stage/authenticated_shell_smoke.sh 2>&1 | tee /artifacts/authenticated-shell.log; then
    httpresult=1
fi
php public/admin/tool/phpunit/cli/init.php --disable-composer > /artifacts/phpunit-init.log 2>&1
# /stage is disposable tmpfs. Invoke Composer's PHP proxy explicitly so the
# test gate does not depend on the executable bit / mount exec policy.
php vendor/bin/phpunit \
    --testsuite local_ustar_testsuite \
    --display-notices \
    --fail-on-notice \
    --log-junit /artifacts/phpunit.xml \
    2>&1 | tee /artifacts/phpunit.log
test "$httpresult" = 0
php -r 'echo "PHP=" . PHP_VERSION . PHP_EOL;' > /artifacts/runtime.txt
git rev-parse HEAD >> /artifacts/runtime.txt
psql -h db -U ustar_fixture -d ustar_stage1 -Atc 'SELECT version();' >> /artifacts/runtime.txt
echo 'INSTALL_UPGRADE_REPEAT_AND_DB_TESTS=PASS' | tee /artifacts/stage-result.txt
