# Активная работа · 01.12.2026

Руководители. «Главная» в ролевых меню и сверка доступа к «Моей команде» и брифингу.
[Инструкция](../../docs/MANAGER_WORKSPACE_20261201_RU.md).

MESSENGER-01. local2026120100. Поиск по мере ввода и по должности, компактные сообщения и вставка изображений из буфера. [Установка и проверка](../../docs/MESSENGER_SEARCH_20261201_RU.md).

Предыдущая поставка local3003 прошла CI. [Чек-лист](../../docs/MESSENGER_POLISH_20261130_RU.md).

WORKPLACE. local3001 установлен. [Квитанция](../runtime/workplace_calendar_owner_deploy_20261130.json).
Мобильное приложение отложено.

POSITION-PERSONAL-01, PR130/local2400. [Ревью](../reviews/20261124/POSITION_PROFILES_RU.md),
[установка](../../docs/POSITION_PROFILES_INSTALL_RU.md).
На server1 подтверждён local2400. [Наблюдение владельца](../runtime/position_profiles_owner_observation_20261128.json).
Приёмка рабочих ролей и измерения рабочего дня ожидаются.

## Повторная привязка Telegram

CONNECT-RELINK-01. Отзыв освобождает возможность подключить другой Telegram после
новой ссылки и подтверждения. История связей и прежний контроль владельца сохранены.
[Разбор](../reviews/20261111/CONNECT_RELINK.md), [проверки](../runtime/connect_relink_qualification_20261111.json),
[установка](../../docs/CONNECT_RELINK_INSTALL_RU.md).

Владелец подтвердил, что «Управление Библиотекой» f374d2d9 ещё не установлено.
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
фото/PNG/читаемость; остальные процессы с руководством. Public HTTPS/Mini App ждут согласования.

## Границы

Без субагентов,agent SSH/provider sends. Новые merge требуют поручения.
Frozen installers неизменны; Docker rotation/recreate отложены до Moodle/PHP окна
или abnormal growth trigger. Принятые host/storage/DB/code/HTTPS циклы не повторять.
STATE/ADR/canonical writers обязательны. Код/CI/owner receipt/живые измерения различать.
Команды владельцу давать короткими блоками в чате после квалификации архива.
