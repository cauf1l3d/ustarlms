# USTAR Academy — начало работы

Актуально 24.11.2026. Канонический код — main: app2900/source5cc02944, theme2700.
PR110 (RSS2803) и PR111 (ролевой Connect/графика) объединены после единой FullRC.
[Интеграция](context/runtime/connect_feed_integration_order_20261101.json).

1. [STATE](context/roadmap/STATE.yaml), [ACTIVE](context/tasks/ACTIVE.md), [BACKLOG](context/roadmap/BACKLOG.yaml).
2. [Owner2900](context/runtime/connect_role_bot_owner_deploy_20261029.json).
3. [Owner267](context/runtime/connect_visual_owner_deploy_20261101.json), [архитектура](context/architecture/overview.md).

## Текущая работа

28.11.2026. [Этапы миграции с Битрикс24](docs/BITRIX_MIGRATION_RU.md). Первая задача — Мессенджер.

24.11.2026. Персональные модели должностей, PR130/local2400.
[Ревью](context/reviews/20261124/POSITION_PROFILES_RU.md), [установка](docs/POSITION_PROFILES_INSTALL_RU.md).
На server1 подтверждён local2400. [Наблюдение владельца от 28 ноября](context/runtime/position_profiles_owner_observation_20261128.json).

## Подтверждённое состояние

Owner1Nov восстановил egress и установил worker267e5587: visuals_active,
visuals_ready/recovery_required:false. Оба бота отвечают; PNG/кнопки/читаемость и
задачи/возврат/исполнение/фото приняты владельцем. Остальные процессы проверяет
руководство с2Nov; публичный HTTPS и Mini App ожидают согласования.

Merge не меняет production.
## Библиотека и Студия0200

Последняя полная terminal receipt: app719bf47c/toolaa61d595 установлен5Nov,
[квитанция](context/runtime/library_discovery_owner_deploy_20261105.json).
Marketplace скрыт по умолчанию; admin выбирает отделы. Исходники editor-only.
[Правила доступа](docs/MARKETPLACE_DEPARTMENTS_INSTALL_RU.md). Main2900 отдельно;
PR112/113/114 открыты без разрешения merge.

Preview app2cb233d9/tool ed292313 принят владельцем по работе интерфейса.
[Приёмка](context/runtime/studio_preview_owner_acceptance_20261106.json),
[квалификация](context/runtime/studio_preview_qualification_20261106.json).
Последняя полная квитанция терминала относится к discovery app719bf47c.

## PERF-01 после Библиотеки

Пассивный отчёт обычного рабочего дня ещё не получен. Сборщик2900 требует адаптации
для0200. Нет вывода о SLO, SQL/page или Web-SAPI OPcache из одного статуса служб.

## Правила продолжения

Инструкции владельцу — прямо в чат короткими командами. Push разрешён;
субагенты/agent SSH/provider sends запрещены. Merge110/111 завершён по поручению;
новые слияния без нового поручения не делать. Публичный доступ/мобильный клиент не
начинать до согласования руководства. Moodle5.2/PG17 и Docker rotation/recreate
отложены; принятые host/storage/DB-role/code/HTTPS циклы не повторять.

[AGENTS](AGENTS.md) — границы. [Риски](context/roadmap/ACCEPTED_RISKS.yaml),
[решения](context/decisions/README.md), [код](context/code_map/README.md),
[квитанции](context/runtime/README.md). Датированные receipts сохраняют область
проверки; код/CI/owner acceptance/живое измерение различать.
