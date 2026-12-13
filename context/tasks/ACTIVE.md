# Единая база разработки · 13.12.2026

MOBILE-UX-03 · ветка `codex/academy-unified-20261213` объединяет
[декабрьский RC](../audits/ACADEMY_DECEMBER_RC_20261212_RU.md) и
[инструкции](../audits/AGENT_HARNESS_20261213_RU.md). [PR #148](https://github.com/cauf1l3d/ustarlms/pull/148)
содержит оба исходных PR с историей. До интеграции сверить head и FullRC.
В fddbafc6 исправлен DEFAULT gradekey. На 5c5f2adc в изолированном Moodle 5.1.8
с PostgreSQL 17 совпали 126 таблиц при обновлении, повторе и чистой установке.
В 608a809e исправлены два вызова Privacy API. Старые пакеты не предназначены для установки этой ветки. Состояние main и установки отдельно в STATE.
[Предыдущая передача](https://github.com/cauf1l3d/ustarlms/blob/665c4ac7daac717d0406e94de03efb8888766503/context/tasks/ACTIVE.md).

WORKPLACE-AUDIT-02. [Ревью](../reviews/20261206/WORKPLACE_MESSENGER_RU.md). Права HR и замеры открыты. [Чек-листы](../../docs/WORKPLACE_CHECKLIST_20261204_RU.md).

Владелец сообщил об установке Workplace Communications `9556eca0`. Ожидаются итоговый `--check` с local `2026121000` и приёмка ролей на телефоне и ПК. [Наблюдение и CI](../runtime/workplace_communications_owner_report_20261210.json) · [Приёмка](../../docs/WORKPLACE_COMMUNICATIONS_INSTALL_RU.md).

[Навигация и каналы](../audits/USTAR_WORKPLACE_ATTENTION_20261211_RU.md) · [Лента](../audits/USTAR_FEED_RELEASE_REVIEW_20261211_RU.md).

Ограниченный пилот отдела на новых записях. Полный переход блокируют неподтверждённое восстановление, права и мобильная приёмка, замеры и пробный перенос. [Переезд с Битрикса](../../docs/BITRIX_MIGRATION_RU.md) · [Диагностика бэкапов](../../docs/CONSOLE_BACKUP_DIAGNOSTICS_RU.md).

Статус установки cda99872 не подтверждён. Поставка Библиотеки f374d2d9 и приёмка Mini App открыты.
## Аудит и оставшаяся работа

[Общий аудит](../reviews/20261103/AUDIT_RU.md),
[углубление](../reviews/20261104/DEEP_AUDIT_RU.md),
[план T01–T10](../../docs/superpowers/plans/2026-11-03-project-audit-remediation.md).
U01/U02/U05 source fixes поставлены; U03/U04/U09/U10 и общие инженерные пакеты остаются.
PERF-01: нет рабочего дня latency/SQL/cron/concurrency; observer2900 требует successor0200.
Не сбрасывать прежниеcron19/failed2/backoff. Worker267 принят1Nov: задачи/возврат/
фото/PNG/читаемость; остальные процессы с руководством. Приёмка Mini App открыта.

Frozen installers неизменны. Docker rotation/recreate отложены до Moodle/PHP окна
или abnormal growth trigger. Принятые host/storage/DB/code/HTTPS циклы не повторять.
