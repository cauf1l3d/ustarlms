# Установка Мессенджера 2026112900

29 ноября 2026, МСК. Пакет предназначен для server1 с активным Мессенджером 2026112800, сборка `76814a06`. `--check` проверяет файлы приложения, схему, версию Moodle, профиль темы, службы Connect и журнал предыдущей установки. История, папки, аватары и файлы продолжают использовать текущее хранилище Moodle.

| Компонент | Ожидаемое значение после установки |
| --- | --- |
| local_ustar | `2026112900` |
| Исходники | `ba8b217caa36e74c6ae7879450ad26f4d7f22581` |
| theme_ustar | `2026110200` |
| Connect | `17b6141007d65207d9b594138753d28b39ab70bf` |
| Пакет | `ustar-messenger-layout-ba8b217c.tar.gz` |
| SHA-256 | `ce1efec5577b1232641bac3d35f9ba64d30eb77659e56efbabf300607adbfcc7` |

## Проверка архива

Скопируйте архив в `/home/aduk`. Выполните в одной SSH-сессии владельца.

```bash
sudo -v
ustar_layout_installer=$(
  sudo bash <<'ROOT'
set -euo pipefail
umask 077
archive=ustar-messenger-layout-ba8b217c.tar.gz
sha=ce1efec5577b1232641bac3d35f9ba64d30eb77659e56efbabf300607adbfcc7
dir=$(mktemp -d /root/ustar-messenger-layout-ba8b217c.XXXXXX)
install -m 600 "/home/aduk/$archive" "$dir/$archive"
printf '%s  %s\n' "$sha" "$dir/$archive" | sha256sum --check --strict >&2
tar --no-same-owner --no-same-permissions -xzf "$dir/$archive" -C "$dir"
python3 -I -B "$dir/update.py" --verify >&2
python3 -I -B "$dir/update.py" --check >&2
printf '%s\n' "$dir/update.py"
ROOT
) && printf 'INSTALLER=%s\n' "$ustar_layout_installer"
```

Перейдите к установке после `package_verified` и `phase: ready` с `local_ustar: 2026112800`. При `phase: refused` сохраните вывод с причиной. `phase: active` с `local_ustar: 2026112900` подтверждает, что пакет уже применён.

## Установка

Оператор делает резервные копии кода и PostgreSQL и на время обновления включает режим обслуживания. В согласованное окно запустите команду в той же сессии. В конце ожидаются `phase: active`, `local_ustar: 2026112900` и обе службы Connect в исходном рабочем состоянии.

```bash
sudo systemd-run --wait --collect \
  --unit=ustar-messenger-layout-20261129 \
  --property=Type=oneshot --property=TimeoutStartSec=30min \
  /usr/bin/python3 -I -B "${ustar_layout_installer:?Сначала проверьте архив}" \
  --upgrade --acknowledge-outage &&
sudo python3 -I -B "$ustar_layout_installer" --check
```

При `recovery_required` сохраните вывод `--check` и лог `sudo journalctl -u ustar-messenger-layout-20261129 -n 80 --no-pager`. Восстановление использует журнал этого пакета и режим `--recover --acknowledge-outage`.

## Приёмка

1. Откройте Мессенджер, сверните список в шапке чата и перезагрузите страницу. Верните список той же кнопкой. Проверьте вкладки задач и папок.
2. Откройте создание группы рядом с вкладками. Выберите двух участников, создайте группу и проверьте доступ второй учёткой.
3. Выделите слово в черновике и выберите эмодзи. Отправьте сообщение. С телефона прокрутите диалог, вставьте эмодзи и откройте задачу по «К задаче».

[Код и обсуждение](https://github.com/cauf1l3d/ustarlms/pull/131) · [Пакет CI](https://github.com/cauf1l3d/ustarlms/actions/runs/46205276012) · [Инженерное ревью](../context/reviews/20261129/MESSENGER_ENGINEERING_RU.md)
