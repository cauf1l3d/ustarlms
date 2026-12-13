#!/usr/bin/env bash
# Real HTTP login and product rendering on the disposable Moodle instance.
set -Eeuo pipefail
test "$PWD" = /stage/moodle
test "${USTAR_STAGE_PREFIX:-}" = stage_
WEBROOT=http://127.0.0.1:8087
MODE=${1:-candidate}
[[ $MODE = candidate || $MODE = broken-baseline || $MODE = route-editor || $MODE = studio-browser || $MODE = operator ]]
COOKIE=/artifacts/shell-cookies.txt
SERVER_PID=
cleanup() { if [[ -n $SERVER_PID ]]; then kill "$SERVER_PID" 2>/dev/null || true; wait "$SERVER_PID" 2>/dev/null || true; fi; rm -f "$COOKIE"; }
trap cleanup EXIT
php /source/tests/stage/authenticated_shell_fixture.php
LISTEN=127.0.0.1:8087
if [[ $MODE = studio-browser ]]; then
    LISTEN=0.0.0.0:8087
    php -r 'define("CLI_SCRIPT",true);require "/stage/moodle/config.php";set_config("additionalhtmlhead","<meta name=\"ustar-head-sentinel\" content=\"preserved\">");'
fi
USTAR_STAGE_HTTP_ROOT="$WEBROOT" php -d display_errors=1 -S "$LISTEN" -t /stage/moodle/public > /artifacts/shell-http-server.log 2>&1 &
SERVER_PID=$!
for attempt in $(seq 1 30); do
    if curl -sS --max-time 2 -c "$COOKIE" "$WEBROOT/login/index.php" -o /artifacts/shell-login.html; then break; fi
    sleep 1
done
token=$(php -r '$s=file_get_contents("/artifacts/shell-login.html"); if (!preg_match("/name=\"logintoken\"[^>]*value=\"([^\"]+)\"/",$s,$m)) {fwrite(STDERR,"LOGIN_TOKEN_MISSING\n");exit(1);}echo html_entity_decode($m[1]);')
curl -fsS --max-time 30 -b "$COOKIE" -c "$COOKIE" \
    --data-urlencode 'username=admin' --data-urlencode 'password=Fixture-Only-Password1!' \
    --data-urlencode "logintoken=$token" "$WEBROOT/login/index.php" -o /artifacts/shell-login-result.html
if [[ $MODE = route-editor ]]; then
    bash /source/tests/stage/route_editor_http_smoke.sh
    exit 0
fi
if [[ $MODE = operator ]]; then
    for page in profile connect; do
        code=$(curl -sS --max-time 30 -b "$COOKIE" -o "/artifacts/connect-invitation-$page.html" \
            -w '%{http_code}' "$WEBROOT/local/ustar/$page.php")
        # The local HTTP fixture deliberately fails the personal-connect HTTPS check.
        [[ $page == profile && $code == 200 || $page == connect && $code == 403 ]]
    done
    grep -Fq 'Администратор сайта' /artifacts/connect-invitation-profile.html
    grep -Fq 'Настройки профиля' /artifacts/connect-invitation-profile.html
    grep -Fq 'Личная привязка Telegram' /artifacts/connect-invitation-connect.html
    if grep -Fq 'Создать персональную ссылку' /artifacts/connect-invitation-connect.html; then exit 1; fi
    echo 'CONNECT_OPERATOR_PROFILE_HTTP=PASS'
    exit 0
fi
if [[ $MODE = studio-browser ]]; then
    touch /artifacts/studio-browser-ready
    for attempt in $(seq 1 300); do
        if test -e /artifacts/studio-browser-done; then exit 0; fi
        kill -0 "$SERVER_PID"
        sleep 1
    done
    echo 'STUDIO_BROWSER_HOST_TIMEOUT' >&2
    exit 1
fi
if [[ $MODE = broken-baseline ]]; then
    curl -sS --max-time 60 -b "$COOKIE" "$WEBROOT/local/ustar/home.php" -o /artifacts/shell-broken-baseline.html
    php -r '$s=file_get_contents("/artifacts/shell-broken-baseline.html"); if (strpos($s,"Cannot call moodle_page::add_body_class after output has been started")===false) {fwrite(STDERR,"BASELINE_DEFECT_NOT_REPRODUCED\n");exit(1);}echo "PR71_BODY_CLASS_DEFECT=REPRODUCED\n";'
    exit 0
fi
# No -L: a login redirect cannot masquerade as a successful product page.
for page in home notebook catalog messages; do
    code=$(curl -sS --max-time 60 -b "$COOKIE" -o "/artifacts/shell-$page.html" -w '%{http_code}' "$WEBROOT/local/ustar/$page.php$([[ $page = catalog ]] && echo '?editor=1' || true)")
    test "$code" = 200 || { echo "SIGNED_IN_HTTP_FAILED=$page:$code"; exit 1; }
    php -r '
        $s=file_get_contents($argv[1]);
        $expected=$argv[2]==="home"?"u-standard-width":"u-personal-wide";
        if (!preg_match("/<body\\b[^>]*class=\"[^\"]*\\b".$expected."\\b[^\"]*\"/",$s)
                || strpos($s,"data-ustar-preset=")===false
                || preg_match("/Cannot call moodle_page|codingerror|Debug info:|Stack trace:/i",$s)) {
            fwrite(STDERR,"AUTHENTICATED_SHELL_RENDER_FAILED=".$argv[2].PHP_EOL); exit(1);
        }
        echo "AUTHENTICATED_SHELL_RENDER=OK:".$argv[2].PHP_EOL;
    ' "/artifacts/shell-$page.html" "$page"
done
# A preview must never change a role, including on clients without JavaScript.
rolesurl="$WEBROOT/local/ustar/admin_feed_roles.php"
roleuser=$(php -r 'define("CLI_SCRIPT",true);require "/stage/moodle/config.php";
    echo (int)$DB->get_field("user","id",["username"=>"chatoutsider"],MUST_EXIST);')
test "$roleuser" -gt 2
role_form() {
    php -r '
        $doc=new DOMDocument();
        @$doc->loadHTML(stream_get_contents(STDIN));
        $xp=new DOMXPath($doc);
        foreach ($xp->query("//form") as $form) {
            $fields=[];
            foreach ($xp->query(".//input[@name]",$form) as $input) {
                $fields[$input->getAttribute("name")]=$input->getAttribute("value");
            }
            if (($fields["role"]??"")!=="ustar_op_authorcourses" || ($fields["action"]??"")!==$argv[1]) continue;
            if (isset($fields["confirmation"])!==($argv[2]==="confirm")) exit(2);
            echo http_build_query($fields);exit;
        }
        exit(1);
    ' "$1" "$2"
}
role_post() {
    curl -sS --max-time 30 -b "$COOKIE" --data-binary @- "$rolesurl" "$@"
}
for action in grant revoke; do
    preview=$(curl -fsS --max-time 30 -b "$COOKIE" "$rolesurl?userid=$roleuser" | role_form "$action" preview)
    confirm=$(printf '%s' "$preview" | role_post -f | role_form "$action" confirm)
    # The same action must still be available after cancelling the confirmation.
    curl -fsS --max-time 30 -b "$COOKIE" "$rolesurl?userid=$roleuser" | role_form "$action" preview >/dev/null
    code=$(printf '%s' "$confirm" | role_post -o /dev/null -w '%{http_code}')
    [[ $code == 409 ]] || { echo "ROLE_CANCEL_HTTP=$code"; exit 1; }
    confirm=$(printf '%s' "$preview" | role_post -f | role_form "$action" confirm)
    code=$(printf '%s' "$confirm" | role_post -o /dev/null -w '%{http_code}')
    test "$code" = 303
done
curl -fsS --max-time 30 -b "$COOKIE" "$rolesurl?userid=$roleuser" | role_form grant preview >/dev/null
unset preview confirm
echo 'USTAR_ROLE_CONFIRMATION_HTTP=PASS'
bash /source/tests/stage/library_http_smoke.sh
bash /source/tests/stage/route_editor_http_smoke.sh
bash /source/tests/stage/chat_http_smoke.sh
bash /source/tests/stage/adaptation_reset_http_smoke.sh
bash /source/tests/stage/course_studio_http_smoke.sh
bash /source/tests/stage/connect_bot_http_smoke.sh
echo 'AUTHENTICATED_SHELL_HTTP=PASS'
