# Активная работа · 11.12.2026

## После установки Workplace Communications

Владелец сообщил об установке `9556eca0` из [PR 138](https://github.com/cauf1l3d/ustarlms/pull/138). Ожидаются итоговый `--check`, приёмка прав и телефонов, свежая копия и пробное восстановление. Начать с тестового пилота отдела. [Наблюдение](../runtime/workplace_communications_owner_report_20261210.json) · [Критерии перехода](https://github.com/cauf1l3d/ustarlms/blob/3579805299c350505948f5100f4f1ad51e853211/docs/BITRIX_MIGRATION_RU.md).

## PERF-01: производительность и стабильность обычного рабочего дня

PR110/111 объединены в main после единой FullRC по
[поручению владельца](../runtime/connect_feed_integration_order_20261101.json).
Код этого среза main `5cc02944`, Connect `267e5587`; обе установки подтверждены в ноябрьских квитанциях.

Следующая доступная работа — пассивное наблюдение: latency, SQL, cron lag и
нагрузка хоста/БД в обычный рабочий день. Сборщик observe.py из frozen9a поддерживает2900:
[builder/derive_observer](../../scripts/infra/build_connect_role_bot_update.py).
Исходный workday_observer.py остаётся frozen2802/2803, его напрямую для2900 не запускать;
фактический8h отчёт ещё не получен. Подготовить исходный срез, получить наблюдения,
затем выбирать изменения по найденным узким местам. SQL/page, Web-SAPI OPcache и
concurrency/SLO не выводить из Apache aggregate или одного ответа status.

Последний переданный scheduled cron29Oct03:37MSK: exit0/1.282s, new failures[],
USTAR counters0. Adhoc1/overdue56/failed2 — отдельный старый срез; не сбрасывать
историю и не объявлять очередь разгруженной без свежих данных. Напоминание30Oct
создано ранее, запуск observe/report им не подтверждён.

## INTEGRATIONS-01: принятое и ожидающее руководства

Owner29Oct установил app2900 и включил role-bot штатным9a:
[receipt](../runtime/connect_role_bot_owner_deploy_20261029.json).
Owner1Nov восстановил egress (CONNECT200/HTTP302/TLS0), оба бота отвечают;
worker267 прошёл visuals_active/visuals_ready, recovery_required:false.
[Квитанция](../runtime/connect_visual_owner_deploy_20261101.json).
PNG/кнопки/читаемость, обмен задачами2учёток, возврат/исполнение и фото приняты.
Остальные процессы с руководством с2Nov. Академия работает на `https://ustart.ru`.

Существующие Academy actor/capability/scope/writers и история сохраняются.
Инструкции владельцу — прямо в чат. Самостоятельно, без субагентов; рациональные
проверки. Разрешённые merge110/111 завершены; новых автоматических слияний,
agent SSH и provider sends нет.

## RSS-01: принят владельцем

[Owner2803](../runtime/feed2803_owner_deploy_20261029.json) принял RSS и раскрытие
вложений через «Ещё». Код2803 входит в app2900/main. Старые операторы и
квалификационные квитанции сохраняются неизменными; новый deploy не требуется.
