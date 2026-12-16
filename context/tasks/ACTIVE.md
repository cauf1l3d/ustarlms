# Harmony · 16.12.2026
По логу владельца PR160 ACTIVE 3396dd26, backup 70f50fbf. Следующий кандидат — мобильный диалог, меню, участники и аналитика. Не установлен.

# Единая база разработки · 14.12.2026

MOBILE-UX-03 · ветка `codex/academy-unified-20261213` объединяет
[декабрьский RC](../audits/ACADEMY_DECEMBER_RC_20261212_RU.md) и
[инструкции](../audits/AGENT_HARNESS_20261213_RU.md). [PR #148](https://github.com/cauf1l3d/ustarlms/pull/148)
содержит оба исходных PR с историей. FullRC прошёл на 70ed48de. При смене head повторить.
В fddbafc6 исправлен DEFAULT gradekey. На 5c5f2adc в изолированном Moodle 5.1.8
с PostgreSQL 17 совпали 126 таблиц при обновлении, повторе и чистой установке.
В 608a809e исправлены два вызова Privacy API. Старые пакеты не предназначены для установки этой ветки. Состояние main и установки отдельно в STATE.
[Предыдущая передача](https://github.com/cauf1l3d/ustarlms/blob/665c4ac7daac717d0406e94de03efb8888766503/context/tasks/ACTIVE.md).

WORKPLACE-AUDIT-02. [Ревью](../reviews/20261206/WORKPLACE_MESSENGER_RU.md). Права HR и замеры открыты. [Чек-листы](../../docs/WORKPLACE_CHECKLIST_20261204_RU.md).

[Сверка production и функциональная ревизия](../reviews/20261213/ACADEMY_RU.md).
[PR #151](https://github.com/cauf1l3d/ustarlms/pull/151) · bdce590d, FullRC прошёл. [Установка Академии подтверждена](../runtime/academy_access_owner_20261214.yaml). Проверить роли в админке без назначения прав, откат на копии и видимость чек-листа. [Пульт](../runtime/academy_release_20261213.md) 416081e6 установлен. Сверить ночной бэкап за 14.12.
Ноябрьская точная квитанция в STATE относится к прежнему срезу.

[Навигация и каналы](../audits/USTAR_WORKPLACE_ATTENTION_20261211_RU.md) · [Лента](../audits/USTAR_FEED_RELEASE_REVIEW_20261211_RU.md).

Ограниченный пилот отдела на новых записях. Полный переход блокируют неподтверждённое восстановление, права и мобильная приёмка, замеры и пробный перенос. [Переезд с Битрикса](../../docs/BITRIX_MIGRATION_RU.md) · [Диагностика бэкапов](../../docs/CONSOLE_BACKUP_DIAGNOSTICS_RU.md).

Отдельная установка f374d2d9 не подтверждена. Приёмка Mini App открыта.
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
