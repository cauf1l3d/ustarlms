# Установка Мессенджера

Выпуск `2026112800` (`1.24.0-rc.1`) обновляет персональные модели `2026112400` до Мессенджера из [PR 131](https://github.com/cauf1l3d/ustarlms/pull/131). Проверяется точный состав установленного кода и активный журнал предыдущего выпуска. Установка добавляет таблицу метаданных сообщений и делает резервную копию кода и PostgreSQL.

- Архив `ustar-messenger-76814a06.tar.gz`
- SHA-256 `893c1c9c9c26c569e8a63a29d2f566864ca8c00768811b7acc63c7578e3fe046`
- [Проверки Moodle](https://github.com/cauf1l3d/ustarlms/actions/runs/46171633511) и [сборка архива](https://github.com/cauf1l3d/ustarlms/actions/runs/46171633537)

## Проверка на server1

Скопируйте архив в `/home/aduk/`. Выполните блок из обычной сессии пользователя `aduk`.

~~~bash
ustar_messenger_installer=$(sudo bash <<'ROOT'
set -euo pipefail
umask 077
archive=ustar-messenger-76814a06.tar.gz
sha=893c1c9c9c26c569e8a63a29d2f566864ca8c00768811b7acc63c7578e3fe046
dir=$(mktemp -d /root/ustar-messenger.XXXXXX)
install -m 600 "/home/aduk/$archive" "$dir/$archive"
printf '%s  %s\n' "$sha" "$dir/$archive" | sha256sum --check --strict >&2
tar --no-same-owner --no-same-permissions -xzf "$dir/$archive" -C "$dir"
python3 -I -B "$dir/update.py" --verify >&2
python3 -I -B "$dir/update.py" --check >&2
printf '%s\n' "$dir/update.py"
ROOT
) && printf 'INSTALLER=%s\n' "$ustar_messenger_installer"
~~~

Ожидаются `package_verified`, затем `phase=ready`, `local_ustar=2026112400` и `application_commit=2d88d505c2c0b17ad4385bef009f98740f4d23f5`. Если вывод содержит `phase=refused`, передайте JSON с полем `reason`.

## Установка в окно обслуживания

При `phase=ready` выполните в той же сессии.

~~~bash
sudo systemd-run --wait --collect \
  --unit=ustar-messenger-20261128 \
  --property=Type=oneshot --property=TimeoutStartSec=30min \
  /usr/bin/python3 -I -B "${ustar_messenger_installer:?Сначала проверьте архив}" \
  --upgrade --acknowledge-outage &&
sudo python3 -I -B "$ustar_messenger_installer" --check
~~~

Ожидаются `phase=active`, `local_ustar=2026112800`, `theme_ustar=2026110200`, `application_commit=76814a0605bdbcc629caae881881201788fb1194` и активные службы Connect. Журнал находится в `/var/lib/ustar-messenger-20261128/state.json`. При `phase=recovery_required` продолжите из того же проверенного каталога через `update.py --recover --acknowledge-outage` в окно обслуживания.

После установки проверьте профиль, личную переписку, права тестовой группы и переход в задачу с телефона. [Инструкция приёмки](MESSENGER_RU.md)
