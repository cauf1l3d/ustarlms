#!/usr/bin/env bash
set -Eeuo pipefail
test "$PWD" = /stage
test ! -e /stage/moodle
test -d /source/.stage-input/workplace-baseline/moodle/local/ustar
mkdir -p /artifacts /stage/data/stage_ /stage/data/fresh_ /stage/phpunitdata
cp -a /opt/moodle /stage/moodle
cp /source/tests/stage/config.php /stage/moodle/config.php
cd /stage/moodle

install_site() {
    php admin/cli/install_database.php --agree-license --adminpass='Fixture-Only-Password1!' \
        --adminemail=stage@example.invalid --fullname='USTAR workplace fixture' --shortname=ustar-workplace
}

export USTAR_STAGE_PREFIX=stage_
export USTAR_DISPOSABLE_FIXTURE=workplace
cp -a /source/.stage-input/workplace-baseline/moodle/local/ustar public/local/
cp -a /source/.stage-input/workplace-baseline/moodle/theme/ustar public/theme/
install_site > /artifacts/workplace-install-baseline.log 2>&1
php /source/tests/stage/workplace_fixture.php seed > /artifacts/workplace-fixture.json
php /source/tests/stage/schema_snapshot.php > /artifacts/workplace-schema-before.json
rm -rf public/local/ustar public/theme/ustar
cp -a /source/moodle/local/ustar public/local/
cp -a /source/moodle/theme/ustar public/theme/
php admin/cli/upgrade.php --non-interactive > /artifacts/workplace-upgrade.log 2>&1
php /source/tests/stage/schema_snapshot.php > /artifacts/workplace-schema-upgrade.json
php -r '
    $before = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    $after = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    $added = ["local_ustar_channel_member", "local_ustar_chat_feed_link", "local_ustar_chat_message", "local_ustar_chat_reaction",
        "local_ustar_contributions", "local_ustar_form_users", "local_ustar_forms",
        "local_ustar_meeting_series", "local_ustar_pos_profile_users", "local_ustar_pos_profiles",
        "local_ustar_project_members", "local_ustar_projects", "local_ustar_task_people"];
    if (array_keys(array_diff_key($after, $before)) !== $added) { exit(1); }
    $additional = ["local_ustar_learning_tasks" => ["archivedat"],
        "local_ustar_meetings" => ["labelcolor", "optionsjson", "seriesid", "showsbusy", "remindat"],
        "local_ustar_task_meta" => ["projectid", "important", "checklistjson", "labelcolor", "projectstage", "peerassignment"],
        "local_ustar_task_series" => ["workspacejson"]];
    foreach ($additional as $table => $fields) {
        $new = array_diff_key($after[$table]["columns"], $before[$table]["columns"]);
        if (count($new) !== count($fields) || array_diff($fields, array_keys($new))) { exit(1); }
        $after[$table]["columns"] = array_diff_key($after[$table]["columns"], $new);
    }
    $after["local_ustar_task_meta"]["indexes"] = array_values(array_filter($after["local_ustar_task_meta"]["indexes"],
        static fn(array $index): bool => $index["columns"] !== ["projectid"]));
    $after["local_ustar_meetings"]["indexes"] = array_values(array_filter($after["local_ustar_meetings"]["indexes"],
        static fn(array $index): bool => !in_array($index["columns"], [["seriesid", "startat"], ["remindat"]], true)));
    if (array_diff_key($after, array_flip($added)) !== $before) { exit(1); }
' /artifacts/workplace-schema-before.json /artifacts/workplace-schema-upgrade.json
php admin/cli/upgrade.php --non-interactive > /artifacts/workplace-repeat.log 2>&1
php /source/tests/stage/schema_snapshot.php > /artifacts/workplace-schema-repeat.json
cmp /artifacts/workplace-schema-upgrade.json /artifacts/workplace-schema-repeat.json
USTAR_STAGE_PREFIX=fresh_ install_site > /artifacts/workplace-install-fresh.log 2>&1
USTAR_STAGE_PREFIX=fresh_ php /source/tests/stage/schema_snapshot.php > /artifacts/workplace-schema-fresh.json
cmp /artifacts/workplace-schema-upgrade.json /artifacts/workplace-schema-fresh.json
echo 'WORKPLACE_FRESH_UPGRADE_REPEAT_SCHEMA=OK'

php public/admin/tool/phpunit/cli/init.php --disable-composer > /artifacts/workplace-phpunit-init.log 2>&1
for suite in workplace communication workplace_communications task_workspace connect_bot connect_identity connect_invitation connect_notification position_profiles route_studio_commands scorm_route_launch route_point_access grade_rules grade_initial_assignment assessment_authoring_review; do
    php vendor/bin/phpunit --display-warnings --fail-on-warning --display-notices --fail-on-notice --fail-on-empty-test-suite \
        --log-junit "/artifacts/workplace-$suite.xml" "public/local/ustar/tests/${suite}_test.php" \
        2>&1 | tee "/artifacts/workplace-$suite.log"
done
USTAR_DISPOSABLE_FIXTURE=briefing USTAR_STAGE_PREFIX=fresh_ php /source/tests/stage/briefing_smoke.php /stage/moodle \
    | tee /artifacts/workplace-briefing-smoke.log

USTAR_STAGE_HTTP_ROOT=http://127.0.0.1:8087 php -d upload_max_filesize=25M -d post_max_size=55M -d memory_limit=256M \
    -S 0.0.0.0:8087 -t public > /artifacts/workplace-http.log 2>&1 &
webpid=$!
trap 'kill "$webpid" 2>/dev/null || true; wait "$webpid" 2>/dev/null || true' EXIT
for attempt in $(seq 1 30); do
    if curl --fail --silent --max-time 2 http://127.0.0.1:8087/login/index.php >/dev/null; then
        touch /artifacts/workplace-browser-ready
        wait "$webpid"
        exit
    fi
    sleep 1
done
exit 1
