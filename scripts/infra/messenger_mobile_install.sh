#!/usr/bin/env bash
set -euo pipefail
dir=$(cd "$(dirname "$0")" && pwd)
root=/opt/ustar/data/moodle/public/public
mode=${1:---check}
case "$mode" in --check|--apply|--rollback) ;; *) exit 2;; esac

exec 9>/run/lock/ustar-messenger-live.lock
flock -n 9
cd "$root"

files=(
    local/ustar/classes/communication.php
    local/ustar/messages.js
    local/ustar/styles/workchat.css
    local/ustar/templates/messages.mustache
)
for file in "${files[@]}"; do
    if [[ ! -f "$file" || -L "$file" ]]; then
        printf 'Invalid source file %s\n' "$file" >&2
        exit 1
    fi
done

cli=(docker exec -u www-data ustar_moodle php)
"${cli[@]}" -r '
define("CLI_SCRIPT", true);
require "/var/www/html/public/config.php";
exit((int)get_config("local_ustar", "version") === 2026112901
    && (int)get_config("theme_ustar", "version") === 2026110200 ? 0 : 1);
'

verify_runtime() {
    "${cli[@]}" -r '
    define("CLI_SCRIPT", true);
    require "/var/www/html/public/config.php";
    foreach (array_slice($argv, 2) as $file) {
        if (!is_readable($CFG->dirroot . "/" . $file)) {
            fwrite(STDERR, "Unreadable as www-data: " . $file . PHP_EOL);
            exit(1);
        }
    }
    if (!class_exists(\local_ustar\communication::class)
            || \local_ustar\communication::ASSET_VERSION !== $argv[1]) {
        fwrite(STDERR, "Moodle could not load the expected Messenger class" . PHP_EOL);
        exit(1);
    }
    ' -- "$1" "${files[@]}"
}

apply_patch() (
    # Only the public plugin source is rewritten here. The operator can unpack
    # the archive with umask 077 in a root-only directory.
    umask 022
    git apply "$@" "$dir/mobile.patch"
)

apply_permissions_and_purge() {
    chmod 0644 "${files[@]}"
    "${cli[@]}" /var/www/html/admin/cli/purge_caches.php
}

if [[ "$mode" == --rollback ]]; then
    sha256sum --check --strict "$dir/after.sha256"
    git apply --reverse --check "$dir/mobile.patch"
    apply_patch --reverse
    sha256sum --check --strict "$dir/before.sha256"
    apply_permissions_and_purge
    verify_runtime 20261129-messenger-live
    echo rolled_back
    exit 0
fi

if ! sha256sum --check --strict --status "$dir/after.sha256"; then
    sha256sum --check --strict "$dir/before.sha256"
    git apply --check "$dir/mobile.patch"
    verify_runtime 20261129-messenger-live
    if [[ "$mode" == --check ]]; then
        echo ready
        exit 0
    fi
    apply_patch
    sha256sum --check --strict "$dir/after.sha256"
fi

# Re-running --apply also repairs permissions of the previously installed payload.
if [[ "$mode" == --apply ]]; then
    apply_permissions_and_purge
fi
verify_runtime 20261129-messenger-mobile
echo active
