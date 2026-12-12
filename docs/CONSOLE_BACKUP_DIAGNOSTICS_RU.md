# Почему пульт может не показывать резервную копию

Проверено 10 декабря 2026 года по выпуску пульта `f0477e2b` и архиву включения публичной Академии `ustar-academy-public-3cac1fc7.tar.gz`. Текущее состояние источников на сервере предстоит подтвердить выводом ниже.

## Что показал журнал включения домена

Установщик дошёл до `CONSOLE_UPDATE=PASS`, затем вернул `owned_config_changed` на проверке перед применением настроек. Сценарий записывает обёртку `USTAR_ACADEMY_PUBLIC_BACKUP_20261207.py` заранее, а подключает её к `ustar-hdd-backup.service` только на этапе применения. Наличие файла обёртки подтверждает подготовку. Текущий `ExecStart` и `ExecStopPost` покажут, какой оператор действительно использует systemd.

Известный старый оператор с SHA `a604fbcd…` проверяет прежний HTTPS-хост `ustar.local` и его сертификат. Если эта проверка входа перестала проходить после смены адреса, оператор может создать зашифрованный файл, остановиться на `readiness` и сохранить только квитанцию попытки. `last-hdd-success.json` обновляется после успешной проверки входа. Признак этой причины — старая привязка systemd, новая неуспешная попытка с `phase=readiness` и устаревшая или отсутствующая успешная квитанция. Это гипотеза о текущем сервере, подтверждённая логикой двух пакетов.

[Оператор HDD](https://github.com/cauf1l3d/ustarlms/blob/9556eca0d45b79619e8391794ef1c73a309fc32e/scripts/infra/hdd_backup.py) · [Сборщик пульта](https://github.com/cauf1l3d/ustarlms/blob/f0477e2b5fe71e994cae2e9cd7b9b6e09f4918a3/server-console/backend/ustar_console/collector.py)

## Диагностика на сервере

Команда читает свойства служб, квитанции и метаданные архива. Результат можно переслать для разбора. Из файлов выводятся только поля статуса. Архив целиком не читается и новый бэкап не запускается.

```bash
sudo /opt/ustar-console/venv/bin/python -I -B - <<'PY'
import json
import subprocess
from pathlib import Path
from ustar_console import collector, data


def unit(name):
    properties = ('LoadState', 'ActiveState', 'SubState', 'Result',
                  'NextElapseUSecRealtime', 'ExecStart', 'ExecStopPost')
    result = subprocess.run(['/usr/bin/systemctl', 'show', name, '--no-pager',
                             '-p', ','.join(properties)], capture_output=True, text=True, timeout=8)
    fields = dict(line.split('=', 1) for line in result.stdout.splitlines() if '=' in line)
    summary = {k: fields[k] for k in properties[:5] if fields.get(k)}
    if name == 'ustar-hdd-backup.service':
        summary['public_start'] = 'USTAR_ACADEMY_PUBLIC_BACKUP_20261207.py' in fields.get('ExecStart', '')
        summary['public_after_service'] = 'USTAR_ACADEMY_PUBLIC_BACKUP_20261207.py' in fields.get('ExecStopPost', '')
    return summary


def receipt(name):
    try:
        row = data.safe_json(collector.BACKUP / name, owner=0)
    except (OSError, ValueError, TypeError) as error:
        return {'read': type(error).__name__}
    keys = ('success', 'phase', 'finished_utc', 'error_type', 'exit_code', 'recovery_required')
    return {'read': 'ok', **{k: row[k] for k in keys if k in row}}


def backup_probe():
    try:
        result = collector.backup()
    except (OSError, ValueError, KeyError, TypeError) as error:
        known = {'Unsupported success receipt', 'Unsupported manifest', 'Archive metadata changed',
                 'Untrusted data parent', 'Untrusted data file', 'Timestamp lacks timezone'}
        return {'status': 'unavailable', 'reason': str(error) if str(error) in known else type(error).__name__}
    keys = ('status', 'completed_at', 'age_seconds', 'attempt_phase', 'recovery_marker_present')
    return {k: result.get(k) for k in keys}


snapshot = data.snapshot(Path('/run/ustar-console-data/snapshot.json'))
checks = {c['id']: {k: c.get(k) for k in ('status', 'reason_code')} for c in snapshot['checks']
          if c['id'] in ('collector', 'backup', 'hdd', 'recovery')}
print(json.dumps({
    'units': {name: unit(name) for name in ('ustar-console-collect.timer', 'ustar-console-collect.service',
                                           'ustar-hdd-backup.timer', 'ustar-hdd-backup.service')},
    'snapshot': {'stale': snapshot.get('stale'), 'age_seconds': snapshot.get('age_seconds'), 'checks': checks},
    'scheduled': receipt('last-hdd-scheduled-run.json'),
    'success': receipt('last-hdd-success.json'),
    'attempt': receipt('last-hdd-attempt.json'),
    'host_backup_probe': backup_probe(),
}, ensure_ascii=False, indent=2))
PY
```

| Результат | Что проверять дальше |
| --- | --- |
| `public_start=false` или `public_after_service=false`, свежая неуспешная попытка остановилась на `readiness` | Сверить конфигурацию публичного перехода и связать запускаемый systemd-оператор с актуальным HTTPS. Поправку квалифицировать для фактических конфигов перед включением |
| `scheduled.success=false`, `attempt` в `prepare`, `capture` или `verify`, либо архив или квитанция отсутствуют | Разобрать исходный бэкап и наличие HDD. Один файл `.age` ещё не подтверждает завершение операции |
| `host_backup_probe.status=unavailable`, причина относится к манифесту или метаданным | Сверить квитанцию, наличие файла и HDD, имя, владельца, размер и время изменения. Сборщик отклоняет несовместимые метаданные независимо от наличия файла |
| Прямая проверка бэкапа успешна, `snapshot.stale=true` или в нём `source_unavailable` | Проверить таймер и результат сборщика. Пульт читает снимок сборщика, который обновляется раз в 15 секунд и теряет свежесть после 45 секунд |
| Снимок свежий, прямая проверка успешна, но снимок содержит `backup=no_data` | Сравнить права, метаданные и доступность HDD из контекста службы сборщика. Прямой вызов выполняется от root в контексте хоста |
| Снимок свежий, архив найден и `backup=warning` или `critical` | Проверить дату последней успешной копии и текущий запуск. Возраст по квитанции свыше 26 часов даёт предупреждение, свыше 48 часов — критический статус. Возраст сам по себе сохраняет карточку |

Кнопка скачивания зависит от роли в пульте. Видимость карточки и право скачать архив проверяются отдельно. Дамп PostgreSQL, сделанный установщиком Workplace, принадлежит другому сценарию. Пульт ожидает управляемую зашифрованную HDD-копию. Восстановление проверяется отдельным прогоном на изолированном стенде.
