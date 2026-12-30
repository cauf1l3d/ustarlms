#!/usr/bin/env bash
# Current production-source baseline versus candidate. Only disposable compose runtime.
set -Eeuo pipefail
trap 'rc=$?; if [ "$rc" -ne 0 ]; then tail -n 40 /artifacts/current-native-*.log 2>/dev/null || true; fi; exit "$rc"' EXIT
test "$PWD" = /stage
test ! -e /stage/moodle
test -d /source/.stage-input/current-native-baseline/moodle/local/ustar
test -d /source/.stage-input/current-native-baseline/moodle/theme/ustar
test -d /source/moodle/local/ustar
mkdir -p /artifacts /stage/data/stage_ /stage/data/fresh_ /stage/phpunitdata
cp -a /opt/moodle /stage/moodle
cp /source/tests/stage/config.php /stage/moodle/config.php
cd /stage/moodle
install_sources() {
    local sourcepath="$1"
    test "$PWD" = /stage/moodle
    rm -rf /stage/moodle/public/local/ustar /stage/moodle/public/theme/ustar
    cp -a "$sourcepath/local/ustar" /stage/moodle/public/local/ustar
    cp -a "$sourcepath/theme/ustar" /stage/moodle/public/theme/ustar
}
install_site() {
    php admin/cli/install_database.php --agree-license --adminpass='Fixture-Only-Password1!' \
        --adminemail=stage@example.invalid --fullname='USTAR current native fixture' --shortname=ustar-current
}
export USTAR_STAGE_PREFIX=stage_
install_sources /source/.stage-input/current-native-baseline/moodle
install_site > /artifacts/current-native-install-baseline.log 2>&1
php /source/tests/stage/schema_snapshot.php > /artifacts/schema-current-baseline.json
install_sources /source/moodle
php admin/cli/upgrade.php --non-interactive > /artifacts/current-native-upgrade.log 2>&1
php /source/tests/stage/schema_snapshot.php > /artifacts/schema-current-upgrade.json
php admin/cli/upgrade.php --non-interactive > /artifacts/current-native-repeat.log 2>&1
php /source/tests/stage/schema_snapshot.php > /artifacts/schema-current-repeat.json
cmp /artifacts/schema-current-upgrade.json /artifacts/schema-current-repeat.json
USTAR_STAGE_PREFIX=fresh_ install_site > /artifacts/current-native-install-fresh.log 2>&1
USTAR_STAGE_PREFIX=fresh_ php /source/tests/stage/schema_snapshot.php > /artifacts/schema-current-fresh.json
cmp /artifacts/schema-current-upgrade.json /artifacts/schema-current-fresh.json
echo 'CURRENT_NATIVE_SCHEMA_FRESH_UPGRADE_REPEAT=PASS'

# Exercise actual current feature and role suites against Moodle APIs and PostgreSQL.
# All listed suites must exist and run; gather each result, preserving failures.
php public/admin/tool/phpunit/cli/init.php --disable-composer > /artifacts/current-native-phpunit-init.log 2>&1
failed=0
for suite in employee_roles organization_identity workplace workplace_communications task_workspace communication \
        home_layout notebook_board material_catalog library_quick_sync reward_workspace feed_forms \
        position_profiles notification_delivery connect_notification_action; do
    test -f "public/local/ustar/tests/${suite}_test.php" || { echo "Missing required suite $suite" >&2; exit 1; }
    if ! php vendor/bin/phpunit --display-warnings --fail-on-warning --display-notices --fail-on-notice --fail-on-empty-test-suite \
        --log-junit "/artifacts/current-native-$suite.xml" "public/local/ustar/tests/${suite}_test.php" \
        2>&1 | tee "/artifacts/current-native-$suite.log"; then
        failed=1
    fi
done
php -r 'echo "PHP=".PHP_VERSION.PHP_EOL;' > /artifacts/current-native-runtime.txt
psql -h db -U ustar_fixture -d ustar_stage1 -Atc 'SELECT version();' >> /artifacts/current-native-runtime.txt
test "$failed" -eq 0
echo 'CURRENT_NATIVE_REQUIRED_SUITES=PASS'
