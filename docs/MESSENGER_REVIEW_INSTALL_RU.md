# Установка Мессенджера 2026112901

29 ноября 2026, МСК. Пакет предназначен для server1 с активным Мессенджером 2026112800, сборка `76814a06`. `--check` проверяет файлы приложения, схему, версию Moodle, профиль темы, службы Connect и журнал предыдущей установки. История, папки, аватары и файлы продолжают использовать текущее хранилище Moodle.

| Компонент | Ожидаемое значение после установки |
| --- | --- |
| local_ustar | `2026112901` |
| Исходники | `9b749c0eee3f4a097c1869773e14826a05e582d1` |
| theme_ustar | `2026110200` |
| Connect | `17b6141007d65207d9b594138753d28b39ab70bf` |
| Пакет | `ustar-messenger-review-9b749c0e.tar.gz` |
| SHA-256 | `91db4b401f1a1de6f521be2e2c85df0d28b9e157758666f5a26799176fec2da7` |

## Проверка архива

Скопируйте архив в `/home/aduk`. Выполните в одной SSH-сессии владельца.

```bash
sudo -v
ustar_messenger_installer=$(
  sudo bash <<'ROOT'
set -euo pipefail
umask 077
archive=ustar-messenger-review-9b749c0e.tar.gz
sha=91db4b401f1a1de6f521be2e2c85df0d28b9e157758666f5a26799176fec2da7
dir=$(mktemp -d /root/ustar-messenger-review-9b749c0e.XXXXXX)
install -m 600 "/home/aduk/$archive" "$dir/$archive"
printf '%s  %s\n' "$sha" "$dir/$archive" | sha256sum --check --strict >&2
tar --no-same-owner --no-same-permissions -xzf "$dir/$archive" -C "$dir"
python3 -I -B "$dir/update.py" --verify >&2
python3 -I -B "$dir/update.py" --check >&2
printf '%s\n' "$dir/update.py"
ROOT
) && printf 'INSTALLER=%s\n' "$ustar_messenger_installer"
```

Перейдите к установке после `package_verified` и `phase: ready` с `local_ustar: 2026112800`. При `phase: refused` сохраните вывод с причиной. `phase: active` с `local_ustar: 2026112901` подтверждает, что пакет уже применён.

## Установка

Оператор делает резервные копии кода и PostgreSQL и на время обновления включает режим обслуживания. В согласованное окно запустите команду в той же сессии. В конце ожидаются `phase: active`, `local_ustar: 2026112901` и обе службы Connect в исходном рабочем состоянии.

```bash
sudo systemd-run --wait --collect \
  --unit=ustar-messenger-review-20261129 \
  --property=Type=oneshot --property=TimeoutStartSec=30min \
  /usr/bin/python3 -I -B "${ustar_messenger_installer:?Сначала проверьте архив}" \
  --upgrade --acknowledge-outage &&
sudo python3 -I -B "$ustar_messenger_installer" --check
```

При `recovery_required` сохраните вывод `--check` и лог `sudo journalctl -u ustar-messenger-review-20261129 -n 80 --no-pager`. Восстановление использует журнал этого пакета и режим `--recover --acknowledge-outage`.

## Приёмка

1. Откройте Мессенджер, сверните список в шапке чата и перезагрузите страницу. Верните список той же кнопкой. Проверьте вкладки задач и папок.
2. Откройте создание группы рядом с вкладками. Выберите двух участников, создайте группу и проверьте доступ второй учёткой.
3. Выделите слово в черновике и выберите эмодзи. Отправьте сообщение. С телефона прокрутите диалог, вставьте эмодзи и откройте задачу по «К задаче».

4. В группе ответьте на сообщение коллеги. Пусть коллега изменит свой исходный текст. Открытый диалог должен показать обновлённую цитату. Закрепите ответ, затем снимите закреп.
5. Оставьте список открытым, отправьте сообщение из другой учётной записи в соседний чат. За один цикл обновления видимой панели (около 30 секунд) проверьте превью и признак непрочитанного.
6. Переназначьте тестовую задачу. У прежнего исполнителя, у которого нет других прав на неё, должны закрыться история обсуждения и доступ к старой ссылке на файл.

[Инженерное ревью](../context/reviews/20261129/MESSENGER_FULL_REVIEW_RU.md) · [PR 131](https://github.com/cauf1l3d/ustarlms/pull/131)
