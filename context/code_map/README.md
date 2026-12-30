# Карта кода

Сверяй [STATE](../roadmap/STATE.yaml) с Git. generated относится к code_baseline.
Для development_candidate используй его manifest. related_candidate проверяй в указанной
ветке. Это сведения об исходниках, не снимок сервера.

Generated: [manifest](generated/source_manifest.json), [классы](generated/classes.md),
[таблицы](generated/database_tables.md), [API](generated/web_services.md).
Обновление: bash scripts/build_code_map.sh EXACT_SOURCE_COMMIT.
[Токены](../design/tokens.yaml), [capability references](../architecture/access_matrix.yaml),
[домены](../domains). Исторические development_source.json и
connect_role_bot_development_source.json сохраняют прежние кандидатные snapshots;
канонический текущий источник — generated/source_manifest.json и STATE.code_baseline.

[Connect](../domains/connect.yaml) использует текущие Academy writers/права/историю.
frontend — legacy; server-console имеет отдельную ops identity и собственный CI.
