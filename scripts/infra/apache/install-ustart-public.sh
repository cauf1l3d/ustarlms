#!/usr/bin/env bash
# Activate the public Academy from the verified release bundle.
set -euo pipefail
umask 077

if (( EUID != 0 )); then
    printf '%s\n' 'Run with sudo on server1.' >&2
    exit 1
fi

package=$(cd -- "$(dirname -- "$0")" && pwd -P)
cd -- "$package"
sha256sum --strict --check SHA256SUMS

controller=/usr/local/sbin/USTAR_ACADEMY_PUBLIC_LAN_20261207.py
backup=/usr/local/sbin/USTAR_ACADEMY_PUBLIC_BACKUP_20261207.py
old_lan=9a53c578e09b078d60035c608183ae813d22ee45d77672f8a24a040d6a5f7001
release=ac75ed9153b4d576be7afd9dba9033f3bd591ff21461dd675fa3f58a05c4bc5e

work=$(mktemp -d /root/ustar-public-runtime.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT

install_operator() {
    local src=$1 dest=$2 previous=$3 temp installed
    test ! -L "$dest"
    if [[ -e "$dest" ]]; then
        if cmp -s -- "$src" "$dest"; then
            return
        fi
        installed=$(sha256sum -- "$dest")
        if [[ ${installed%% *} != "$previous" ]]; then
            printf 'Unexpected installed operator: %s\n' "$dest" >&2
            exit 1
        fi
    fi
    temp=$(mktemp /usr/local/sbin/.ustar-public-operator.XXXXXXXX)
    install -o root -g root -m 0600 -- "$src" "$temp"
    mv -T -- "$temp" "$dest"
}

install_operator academy_public_backup.py "$backup" ''
install_operator academy_public_lan.py "$controller" "$old_lan"
python3 -I -B "$controller" check-public-route

if [[ ! -x /usr/sbin/nft ]]; then
    printf '%s\n' 'Public Academy needs the nft binary for the existing IP policy.' >&2
    exit 1
fi

console_python=/opt/ustar-console/venv/bin/python
installed_console=$("$console_python" -I -c 'import hashlib; from pathlib import Path; from ustar_console import academy_access; print(hashlib.sha256(Path(academy_access.__file__).read_bytes()).hexdigest())' 2>/dev/null || true)
if [[ "$installed_console" != "$release" ]]; then
    tar --extract --gzip --no-same-owner --no-same-permissions --file ustar-console.tar.gz --directory "$work"
    bash "$work/ustar-console/deploy/update.sh"
fi

python3 -I -B "$controller" check-public
python3 -I -B "$controller" apply-public
