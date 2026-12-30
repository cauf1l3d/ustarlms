<?php
namespace local_ustar\briefing;

defined('MOODLE_INTERNAL') || die();

/** Stable question references and historical presentation for submitted reports. */
final class report_fields {
    public const MODES = ['off' => 'Без подсветки', 'number' => 'Сравнить с предыдущим числом', 'keywords' => 'По ключевым словам'];
    public const TONES = ['none' => 'Без цвета', 'green' => 'Зелёный', 'amber' => 'Жёлтый', 'red' => 'Красный'];
    public const CHANGES = ['increase' => 'Выше предыдущего', 'decrease' => 'Ниже предыдущего', 'equal' => 'Без изменений'];
    public const DEFAULT_TONES = ['increase' => 'green', 'decrease' => 'red', 'equal' => 'amber'];
    public const KEYWORDS = ['green' => 'Зелёный', 'amber' => 'Жёлтый', 'red' => 'Красный'];
    private const HISTORY_LIMIT = 5;

    public static function identifier(int|string $key, array $field): string {
        return $field['questionid'] ?? substr(hash('sha256', $key . ':' . self::fingerprint($field)), 0, 24);
    }

    private static function fingerprint(array $field): string {
        return hash('sha256', $field['type'] . ':' . \core_text::strtolower(trim($field['label'])));
    }

    public static function normalize(array $fields, array $previous): array {
        $known = [];
        $byfingerprint = [];
        foreach ($previous as $key => $field) {
            $id = self::identifier($key, $field);
            $known[$id] = $field;
            $byfingerprint[self::fingerprint($field)][] = $id;
        }
        $used = [];
        foreach ($fields as $key => &$field) {
            $id = (string)($field['questionid'] ?? '');
            if (!isset($field['questionid'])) {
                $fingerprint = self::fingerprint($field);
                $matches = $byfingerprint[$fingerprint] ?? [];
                if (isset($previous[$key]) && self::fingerprint($previous[$key]) === $fingerprint) {
                    $id = self::identifier($key, $previous[$key]);
                } else if (count($matches) === 1) {
                    $id = $matches[0];
                }
            }
            if ($id !== '' && (!isset($known[$id]) || isset($used[$id]))) {
                throw new input_error('Форма изменилась. Обновите страницу настройки вопросов.');
            }
            $old = $known[$id] ?? null;
            // A change of data type starts new history. Earlier content remains in its original report.
            if ($old && $old['type'] !== $field['type']) {
                $old = null;
                $id = '';
            }
            $id = $id ?: bin2hex(random_bytes(12));
            $used[$id] = true;
            $normalized = ['label' => $field['label'], 'type' => $field['type'], 'required' => !empty($field['required']),
                'questionid' => $id, 'display' => self::rule($field['display'] ?? [])];
            if ($old && (isset($old['legacy']) || !isset($old['questionid']))) {
                $normalized['legacy'] = $old['legacy'] ?? self::fingerprint($old);
            }
            $field = $normalized;
        }
        unset($field);
        return $fields;
    }

    private static function rule(array $input): array {
        $mode = $input['mode'] ?? 'off';
        if (!isset(self::MODES[$mode])) {
            throw new input_error('Проверьте режим подсветки ответа.');
        }
        if ($mode === 'number') {
            $tones = [];
            foreach (self::DEFAULT_TONES as $change => $default) {
                $tone = $input['tones'][$change] ?? $default;
                if (!isset(self::TONES[$tone])) {
                    throw new input_error('Выберите цвет для каждого изменения числа.');
                }
                $tones[$change] = $tone;
            }
            return ['mode' => $mode, 'tones' => $tones];
        }
        if ($mode === 'keywords') {
            $words = [];
            foreach (self::KEYWORDS as $tone => $label) {
                $raw = $input['words'][$tone] ?? '';
                if (\core_text::strlen($raw) > 400) {
                    throw new input_error('Укажите до 400 символов ключевых слов для одного цвета.');
                }
                $words[$tone] = array_values(array_unique(array_filter(array_map('trim',
                    preg_split('/[,;\r\n]+/u', \core_text::strtolower($raw)) ?: []), static fn(string $word): bool => $word !== '')));
            }
            return ['mode' => $mode, 'words' => $words];
        }
        return ['mode' => 'off'];
    }

    public static function history(int $actor, string $week, array $departments): array {
        global $DB;
        if (!$departments) {
            return [];
        }
        if (!service::overview_allowed($actor) && array_diff($departments, array_keys(service::manager_departments($actor)))) {
            service::deny();
        }
        service::week_start($week);
        [$where, $params] = $DB->get_in_or_equal(array_values(array_unique($departments)), SQL_PARAMS_NAMED, 'historydept');
        $rows = $DB->get_records_sql("SELECT r.id, r.departmentid, r.weekkey, r.schemajson, r.answersjson
            FROM {local_ustar_brief_reports} r JOIN (
                SELECT id, ROW_NUMBER() OVER (PARTITION BY departmentid ORDER BY weekkey DESC, id DESC) AS report_rank
                FROM {local_ustar_brief_reports}
                WHERE weekkey < :week AND submittedat > 0 AND departmentid $where
            ) ranked ON ranked.id = r.id AND ranked.report_rank <= :historylimit
            ORDER BY r.weekkey ASC, r.id ASC", $params + ['week' => $week, 'historylimit' => self::HISTORY_LIMIT]);
        $out = [];
        foreach ($rows as $row) {
            $schema = service::decode($row->schemajson);
            $answers = service::decode($row->answersjson);
            $snapshot = ['week' => $row->weekkey, 'byid' => [], 'legacy' => []];
            foreach ($schema['fields'] as $key => $field) {
                $answer = (string)($answers[$key] ?? '');
                if (isset($field['questionid'])) {
                    $snapshot['byid'][$field['questionid']] = $answer;
                } else {
                    $snapshot['legacy'][self::fingerprint($field)][] = $answer;
                }
            }
            $out[$row->departmentid][] = $snapshot;
        }
        return $out;
    }

    public static function previous(array $field, array $snapshots, bool $distinctlegacy): array {
        $id = $field['questionid'] ?? '';
        $legacy = $field['legacy'] ?? ($id === '' ? self::fingerprint($field) : '');
        $out = [];
        foreach ($snapshots as $snapshot) {
            if ($id !== '' && array_key_exists($id, $snapshot['byid'])) {
                $out[] = ['week' => $snapshot['week'], 'value' => $snapshot['byid'][$id]];
                continue;
            }
            $matches = $distinctlegacy ? ($snapshot['legacy'][$legacy] ?? []) : [];
            if (count($matches) === 1) {
                $out[] = ['week' => $snapshot['week'], 'value' => $matches[0]];
            }
        }
        return $out;
    }

    public static function legacy_matches(array $field, array $fields): bool {
        $key = $field['legacy'] ?? self::fingerprint($field);
        $matches = 0;
        foreach ($fields as $candidate) {
            if (($candidate['legacy'] ?? self::fingerprint($candidate)) === $key && ++$matches > 1) {
                return false;
            }
        }
        return true;
    }

    /** Return a label as well as color so the change is readable in any theme or print. */
    public static function highlight(array $field, string $value, ?string $previous): array {
        $rule = $field['display'] ?? [];
        if (($rule['mode'] ?? '') === 'number' && $previous !== null) {
            $current = self::number($value);
            $baseline = self::number($previous);
            if ($current !== null && $baseline !== null) {
                $change = $current > $baseline ? 'increase' : ($current < $baseline ? 'decrease' : 'equal');
                return [$rule['tones'][$change] ?? self::DEFAULT_TONES[$change], self::CHANGES[$change]];
            }
        } else if (($rule['mode'] ?? '') === 'keywords') {
            $value = \core_text::strtolower($value);
            foreach (['red', 'amber', 'green'] as $tone) {
                foreach ($rule['words'][$tone] ?? [] as $word) {
                    if ($word !== '' && str_contains($value, $word)) {
                        return [$tone, 'Ключевое слово · ' . $word];
                    }
                }
            }
        }
        return ['none', ''];
    }

    private static function number(string $raw): ?float {
        $raw = preg_replace('/[\x{00a0}\x{202f}]/u', ' ', trim($raw));
        if ($raw === null || !preg_match('/\A[+-]?(?:\d{1,3}(?: \d{3})+|\d+)(?:[,.]\d+)?\z/u', $raw)) {
            return null;
        }
        $number = (float)str_replace([' ', ','], ['', '.'], $raw);
        return is_finite($number) ? $number : null;
    }
}
