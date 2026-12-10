# USTAR Academy — начало работы

Актуально 11.12.2026. Код main — app2900/source5cc02944, theme2700.
PR110 (RSS2803) и PR111 (ролевой Connect/графика) объединены после единой FullRC.
[Интеграция](context/runtime/connect_feed_integration_order_20261101.json).

1. [STATE](context/roadmap/STATE.yaml), [ACTIVE](context/tasks/ACTIVE.md), [BACKLOG](context/roadmap/BACKLOG.yaml).
2. [Owner2900](context/runtime/connect_role_bot_owner_deploy_20261029.json).
3. [Owner267](context/runtime/connect_visual_owner_deploy_20261101.json), [архитектура](context/architecture/overview.md).

## Рабочий контур

10 декабря владелец сообщил об установке Workplace Communications `9556eca0` из [PR 138](https://github.com/cauf1l3d/ustarlms/pull/138). Ожидаются итоговый `--check` и приёмка ролей. [Наблюдение и CI](context/runtime/workplace_communications_owner_report_20261210.json) · [Пилот отдела](https://github.com/cauf1l3d/ustarlms/blob/3579805299c350505948f5100f4f1ad51e853211/docs/BITRIX_MIGRATION_RU.md) · [Проверка бэкапов](https://github.com/cauf1l3d/ustarlms/blob/3579805299c350505948f5100f4f1ad51e853211/docs/CONSOLE_BACKUP_DIAGNOSTICS_RU.md).

## Историческая приёмка кода main

Owner29Oct установил app2900/theme2700 и включил роли tool9a68246b. Owner1Nov
восстановил общий Telegram egress и установил worker267e5587: visuals_active,
visuals_ready/recovery_required:false. Оба бота отвечают; PNG/кнопки/читаемость и
задачи/возврат/исполнение/фото приняты владельцем. Остальные процессы проверяет
руководство с2Nov. Академия работает на `https://ustart.ru`; приёмка Mini App открыта.

Точный payload606/103 — проверенный комплект, не новая whole-host инвентаризация.
Приложение и worker имеют разные SHA; слияние Git не меняло production.
Старые контроллеры/архивы не переписывать и не применять повторно по датированной истории.

## Следующий доступный этап — PERF-01

Пассивный отчёт обычного рабочего дня: latency, SQL, cron lag и нагрузка.
Сборщик2900 уже подготовлен; фактический8h отчёт ещё не получен. Нет вывода о SLO,
SQL/page, Web-SAPI OPcache или производительности из одного статуса служб.
Предыдущий cron29Oct03:37MSK exit0/1.282s и adhoc1/overdue56/failed2 — история,
а не свежая проверка очереди. [Активная работа](context/tasks/ACTIVE.md).

## Правила продолжения

Инструкции владельцу — прямо в чат короткими командами. Push разрешён;
субагенты/agent SSH/provider sends запрещены. Merge110/111 завершён по поручению;
новые слияния без нового поручения не делать. Нативный мобильный клиент отложен.
Moodle5.2/PG17 и Docker rotation/recreate
отложены; принятые host/storage/DB-role/code/HTTPS циклы не повторять.

[AGENTS](AGENTS.md) — границы. [Риски](context/roadmap/ACCEPTED_RISKS.yaml),
[решения](context/decisions/README.md), [код](context/code_map/README.md),
[квитанции](context/runtime/README.md). Датированные receipts сохраняют область
проверки; код/CI/owner acceptance/живое измерение различать.
