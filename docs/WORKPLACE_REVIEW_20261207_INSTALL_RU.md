# Задачи, Мессенджер и Web Push · 7 декабря 2026

Архив `ustar-workplace-review-463b72a4.tar.gz` рассчитан на server1 с установленным
`43ae851d317692443d5682f431dbccca098aff5d`. Он обновляет 14 файлов Workplace
до `463b72a482aebdf90416e481f4024bc5502e809b` с ветки `review/workplace-20261206`.
Установщик сверяет исходные файлы и версию Moodle из контейнера. Он сохраняет
предыдущие версии файлов в `/var/lib/ustar-workplace-review-463b72a4`. Во время
замены файлов `ustar_moodle` кратковременно останавливается.

Служба `ustar-webpush-runner.service` запускается после перезагрузки. Она
обрабатывает штатные задания `local_ustar\task\send_webpush` по одному
и учитывает лимит Moodle. Минутный cron продолжает плановые и прочие
фоновые задания. Между проходами служба освобождает общую блокировку
`/run/ustar-backup/lock`. Ключи VAPID и подписки сохраняются. Миграция БД
для установки архива не требуется.

## Установка на server1

Скопируйте архив в `/home/aduk`. Сверьте его SHA‑256 из сообщения о выпуске
перед распаковкой. Распакуйте под root в свой каталог с правами `0700` и
выполните из него следующие команды.

```bash
python3 -I -B update.py --verify
python3 -I -B update.py --check
# При phase=ready или phase=rolled_back
python3 -I -B update.py --upgrade --acknowledge-outage
python3 -I -B update.py --check
python3 -I -B update.py --install-runner
python3 -I -B update.py --runner-status
```

Для приложения ожидается `phase=active`. Для службы проверьте
`phase=runner_active`, `runner_active=true`, `runner_enabled=true`,
`cron_enabled=true` и `pilot_userid=0`. Повторный запуск
`--install-runner` восстанавливает запуск службы после прерванной установки.
При отказе `managed_operation_busy_retry_later` дождитесь завершения текущего
cron или резервного копирования и повторите команду. При
`moodle_needs_at_least_two_adhoc_slots` проверьте лимит исполнителей
в администрировании Moodle. Служба использует один слот.

## Проверка с телефона

Сотрудник открывает USTAR на iPhone с домашнего экрана, входит в свой аккаунт
Академии и в «Мессенджере» нажимает «Включить уведомления». Он разрешает показ
уведомлений в системном диалоге. Подписку включают на каждом устройстве.
Для проверки второй сотрудник отправляет новое личное сообщение, пока
экран получателя заблокирован. В журнале отметка `provider_accepted` означает,
что служба доставки приняла уведомление. Показ на телефоне проверяется отдельно.

```bash
sudo journalctl -u ustar-webpush-runner.service -n 25 --no-pager
```

## Откат

Для возврата к минутному исполнению остановите и отключите быструю службу.
Обычный cron продолжит обработку очереди. Если нужно вернуть также предыдущие
файлы Workplace, выполните `--recover` из того же каталога архива.

```bash
sudo systemctl disable --now ustar-webpush-runner.service
sudo python3 -I -B update.py --recover --acknowledge-outage
sudo python3 -I -B update.py --check
```

## Воспроизводимая сборка

Запустите `python3 scripts/infra/build_workplace_review_delivery.py --out /tmp/ustar-release`
в checkout поставки. Сборка берёт файлы приложения из Git-объекта
`463b72a4` и фиксирует ревизию установщика отдельно. Отпечатки
предыдущих файлов восстановлены по архивам чек-листа, Web Push,
исправления Topic и общего включения уведомлений.
