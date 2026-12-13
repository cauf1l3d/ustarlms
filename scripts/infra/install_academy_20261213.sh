#!/bin/bash
# Run only from a new root-private directory containing both pinned tarballs.
set -euo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
cd "$(dirname "$(realpath "$0")")"
[[ $EUID = 0 && $(stat -c '%u:%a' .) = 0:700 ]]
[[ ${1:-} = --check || ${1:-} = --apply ]] || exit 2
exec 8>/run/ustar-academy-bdce590d.lock
flock -n 8 || { echo BUSY; exit 2; }
sha256sum --strict -c <<'HASH'
bfe718d91fd61caa0c79b294ec174d3f7131ac5c5296e8080e90263b0aee3727  ustar-academy-bdce590d.tar.gz
f74f9a68d57378164e26412d89df80c13eb281826d0ba14b68b9a45f4b26f473  ustar-console.tar.gz
HASH
work=$(mktemp -d "$PWD/run.XXXXXXXX")
echo "WORK=$work"
mkdir -m 700 "$work/academy"
tar --no-same-owner -xzf ustar-academy-bdce590d.tar.gz -C "$work/academy"
tar --no-same-owner -xzf ustar-console.tar.gz -C "$work"
cd "$work"
[[ $(cat ustar-console/SOURCE_COMMIT) = 851ef39dd777818538dee5a39471b0896df31ea5 ]]
for unit in ustar-console/deploy/ustar-console*.{service,timer}; do
    cmp "$unit" "/etc/systemd/system/${unit##*/}" || { echo "UNIT_DRIFT=${unit##*/}"; exit 1; }
done
systemctl is-active --quiet ustar-console.service
python3 -I -B - <<'PY'
import json, pathlib, shutil, datetime, hashlib, os
def check(ok, reason):
    if not ok:
        raise SystemExit(reason)
base=pathlib.Path('/var/lib/ustar-backup')
check(not os.path.lexists(base/'moodle-was-running.json'), 'RECOVERY_MARKER')
saved=json.loads((base/'last-hdd-success.json').read_text())
m=saved['manifest']
check(saved['success'] is True and saved['phase']=='complete' and m['readback_verified'] is True,'NO_SUCCESS')
age=datetime.datetime.now(datetime.timezone.utc)-datetime.datetime.fromisoformat(saved['finished_utc'])
check(0 <= age.total_seconds() < 86400,'BACKUP_AGE')
archive=pathlib.Path('/srv/ustar-storage/backups/managed/ustar-recovery-20261213T154118Z-a0827d24.tar.gz.age')
check(m['file']==archive.name and not archive.is_symlink(),'SNAPSHOT_CHANGED')
with archive.open('rb') as f:
    check(hashlib.file_digest(f,'sha256').hexdigest()==m['sha256']=='6e17bb659f28f44b46c4e3eb45f996f6fe54c57a50b829207c6ff71da74236c7','BACKUP_HASH')
check(min(shutil.disk_usage(p).free for p in ['/opt','/var/lib'])>5*1024**3,'LOW_FREE_SPACE')
print('BACKUP_SHA256=PASS')
PY
academy() { python3 -I -B "$work/academy/update.py" "$@"; }
academy --verify
academy --check
echo PREFLIGHT=PASS
[[ $1 = --apply ]] || exit 0
if [[ ! -f ../console.ok ]]; then
    echo CONSOLE_UPDATE=START
    if ! bash ustar-console/deploy/update.sh >console.log 2>&1; then
        grep -E '^CONSOLE_UPDATE=|^Unit differs|^Console job' console.log || true
        echo "CONSOLE_FAILED_LOG=$work/console.log"
        exit 1
    fi
    grep -E '^CONSOLE_UPDATE=PASS$|^Previous installation:' console.log
    touch ../console.ok
fi
systemctl is-active --quiet ustar-console.service
echo ACADEMY_UPDATE=START
academy --upgrade --acknowledge-outage
academy --check
systemctl is-active --quiet ustar-console.service
echo USTAR_RELEASE=PASS
