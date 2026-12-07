#!/usr/bin/env bash
# Test the prepared HTTPS site on a separate, temporary loopback Apache listener.
set -euo pipefail
umask 077

if (( EUID != 0 )); then
    printf '%s\n' 'Run with sudo on server1.' >&2
    exit 1
fi

site=/etc/apache2/sites-available/ustart.ru.conf
apache=/usr/sbin/apache2
port=19443
expected=8539ce66c7d0e0109792e38f8ab4955969abccdd4e1a48231474f849c162aa75
test ! -L "$site"
printf '%s  %s\n' "$expected" "$site" | sha256sum --strict --check --status
python3 - "$port" <<'PY'
import socket
import sys

with socket.socket() as listener:
    listener.bind(('127.0.0.1', int(sys.argv[1])))
PY

work=$(mktemp -d /run/ustart-lan-preflight.XXXXXXXX)
pid=''
cleanup() {
    local result=$?
    if [[ -n "$pid" ]]; then
        kill "$pid" 2>/dev/null || true
        wait "$pid" 2>/dev/null || true
    fi
    if (( result != 0 )) && [[ -f "$work/error.log" ]]; then
        tail -n 15 "$work/error.log" >&2
    fi
    rm -rf -- "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM HUP

sed -n '/^<VirtualHost \*:443>$/,/^<\/VirtualHost>$/p' "$site" |
    sed -e "s/^<VirtualHost \*:443>$/<VirtualHost 127.0.0.1:$port>/" \
        -e '/^[[:space:]]*Include \/etc\/apache2\/ustar-console-observability\.conf$/d' > "$work/site.conf"

{
    printf 'ServerRoot "%s"\nDefaultRuntimeDir "%s"\n' "$work" "$work"
    printf 'ServerName ustart.ru\nListen 127.0.0.1:%s https\n' "$port"
    printf 'PidFile "%s/httpd.pid"\nErrorLog "%s/error.log"\n' "$work" "$work"
    printf 'User www-data\nGroup www-data\n'
    for module in mpm_event authz_core ssl headers proxy proxy_http; do
        printf 'LoadModule %s_module "/usr/lib/apache2/modules/mod_%s.so"\n' "$module" "$module"
    done
    printf 'Include "%s/site.conf"\n' "$work"
} > "$work/httpd.conf"

"$apache" -t -f "$work/httpd.conf"
"$apache" -f "$work/httpd.conf" -DFOREGROUND &
pid=$!

request() {
    curl --disable --silent --show-error --noproxy '*' --connect-timeout 2 --max-time 8 \
        --connect-to "ustart.ru:443:127.0.0.1:$port" \
        --output /dev/null --write-out '%{http_code}' "https://ustart.ru$1"
}

login=''
for _ in {1..20}; do
    kill -0 "$pid" 2>/dev/null || exit 1
    if login=$(request /login/index.php 2> "$work/curl-error"); then
        break
    fi
    sleep 0.2
done

case "$login" in
    200|301|302|303) printf 'USTART_TLS_LOGIN_HTTP=%s\n' "$login" ;;
    *) cat "$work/curl-error" >&2; printf 'Unexpected login HTTP status %s\n' "$login" >&2; exit 1 ;;
esac

bridge=$(request /local/ustar/connect_bridge.php)
printf 'USTART_PRIVATE_BRIDGE_HTTP=%s\n' "$bridge"
test "$bridge" = 403
