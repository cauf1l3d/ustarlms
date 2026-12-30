# USTAR Academy · начало работы

[Правила](AGENTS.md) действуют для всех задач. Установи цель и критерий готовности.

## Выбор базы

Сверь GitHub main, локальный HEAD и состояние дерева. Для продолжения PR проверь его
текущий head, diff и CI. По умолчанию начинай от актуального main. Если нужная функция
существует только в кандидате, проверь поручение и используй соответствующую ветку.
Не смешивай разные линии разработки.

[STATE](context/roadmap/STATE.yaml) хранит code_baseline и production.
development_candidate описывает дерево этой ветки, related_candidate — отдельную линию.
Сверяй дату и область квитанции. [ACTIVE](context/tasks/ACTIVE.md) даёт точку продолжения.
В [BACKLOG](context/roadmap/BACKLOG.yaml) выбирай нужную задачу и её зависимости.

## По задаче

- Backend и новые функции — [границы](context/architecture/boundaries.md),
  [домены](context/domains), [карта кода](context/code_map/README.md), [ADR](context/decisions/README.md).
- UI — [дизайн](context/design/README.md), домен, реальные шаблоны, стили и [браузерные проверки](tests/mobile).
- Production — [квитанции](context/runtime/README.md), [риски](context/roadmap/ACCEPTED_RISKS.yaml).
- Релиз — [операции](context/runtime/OPERATIONS.md), конкретный оператор и [CI](.github/workflows).
- Контекст — [навигация](context/CONTEXT_INDEX.md), [MCP](harness/ustar-contextd/README.md).
- Сложная задача или смена агента — [методика](context/agents/astra.md), [передача](context/roadmap/AGENT_PROTOCOL.md).

Открывай историю при наличии зависимости, расхождения или необходимости доказательства.

## Актуальная передача и сверка

- [Передача аудита от 21.12.2026](docs/audit/USTAR_AUDIT_HANDOFF.md).
- [История вводной от 01.11.2026](docs/audit/START_HERE_20261101_history.md).
- На 30.12.2026 код и БД production: local_ustar 2026122800. Исходники сверяются с фактическим сервером; это не подтверждает полное совпадение репозитория и production.
