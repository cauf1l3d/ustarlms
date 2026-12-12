# Активная работа · 12.12.2026

MOBILE-UX-03 · #144 D01–14, без установки.

WORKPLACE-AUDIT-02. [Ревью](../reviews/20261206/WORKPLACE_MESSENGER_RU.md). Права HR и замеры открыты. [Чек-листы](../../docs/WORKPLACE_CHECKLIST_20261204_RU.md).

Владелец сообщил об установке Workplace Communications `9556eca0`. Ожидаются итоговый `--check` с local `2026121000` и приёмка ролей на телефоне и ПК. [Наблюдение и CI](../runtime/workplace_communications_owner_report_20261210.json) · [Приёмка](../../docs/WORKPLACE_COMMUNICATIONS_INSTALL_RU.md).

[Навигация и каналы](../audits/USTAR_WORKPLACE_ATTENTION_20261211_RU.md) · [Лента](../audits/USTAR_FEED_RELEASE_REVIEW_20261211_RU.md).

Ограниченный пилот отдела на новых записях. Полный переход блокируют неподтверждённое восстановление, права и мобильная приёмка, замеры и пробный перенос. [Переезд с Битрикса](../../docs/BITRIX_MIGRATION_RU.md) · [Диагностика бэкапов](../../docs/CONSOLE_BACKUP_DIAGNOSTICS_RU.md).

[Поставка ревью и Web Push](../../docs/WORKPLACE_REVIEW_20261207_INSTALL_RU.md).

WORKPLACE-PLANNING-01 · local2026120300. [Установка и приёмка](../../docs/WORKPLACE_PLANNING_20261203_RU.md).

Мобильное приложение отложено. [Поиск в Мессенджере](../../docs/MESSENGER_SEARCH_20261201_RU.md).

## Повторная привязка Telegram

CONNECT-RELINK-01. После отзыва новый Telegram подключается по новой ссылке. [Приёмка](../../docs/CONNECT_RELINK_INSTALL_RU.md).

«Управление Библиотекой» f374d2d9 ждёт установки.
REWARD-SHOP-01. Владелец подтвердил работу магазина и показал выданную заявку.
REWARD-SHOP-UX. В PR117 собраны карточки с фото, единым действием и состояниями
остатка и баланса. Moodle 5.1.1/5.1.8 прошли браузерную проверку; поставка поверх
a7a34b49 V3. [Инструкция](../../docs/REWARD_SHOP_RU.md), [проверки](../runtime/reward_shop_ux_20261112.json).

## Установленная Академия

SCORM и discovery приняты владельцем 3–5 ноября. [Квитанция](../runtime/library_discovery_owner_deploy_20261105.json).

## Аудит и оставшаяся работа

[Общий аудит](../reviews/20261103/AUDIT_RU.md),
[углубление](../reviews/20261104/DEEP_AUDIT_RU.md),
[план T01–T10](../../docs/superpowers/plans/2026-11-03-project-audit-remediation.md).
U01/U02/U05 source fixes поставлены; U03/U04/U09/U10 и общие инженерные пакеты остаются.
PERF-01: нет рабочего дня latency/SQL/cron/concurrency; observer2900 требует successor0200.
Не сбрасывать прежниеcron19/failed2/backoff. Worker267 принят1Nov: задачи/возврат/
фото/PNG/читаемость; остальные процессы с руководством. Приёмка Mini App открыта.

## Границы

Без субагентов,agent SSH/provider sends. Новые merge требуют поручения.
Frozen installers неизменны; Docker rotation/recreate отложены до Moodle/PHP окна
или abnormal growth trigger. Принятые host/storage/DB/code/HTTPS циклы не повторять.
STATE/ADR/canonical writers обязательны. Код/CI/owner receipt/живые измерения различать.
Команды владельцу давать короткими блоками в чате после квалификации архива.
