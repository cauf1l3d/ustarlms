<?php
namespace local_ustar\task_workspace;
use local_ustar\{learning_tasks, task_files, workplace_color, capabilities, organization_model, org, team_access, forced_retraining,
    workflow_notifications, view_as};
defined('MOODLE_INTERNAL') || die();

/** Commands/read models on the existing task aggregate. No second employee or completion store. */
final class service {
    private static array $submissions = [];

    public static function available(): bool {
        global $DB;
        return learning_tasks::available() && $DB->get_manager()->table_exists(new \xmldb_table('local_ustar_task_meta'));
    }

    public static function actor(int $actorid): void {
        global $USER;
        if ((int)$USER->id !== $actorid || !team_access::active_actor($actorid)) { self::deny(); }
        view_as::assert_writable();
    }

    public static function can_manage(int $actorid): bool {
        if (!team_access::active_actor($actorid)) { return false; }
        if (team_access::company($actorid)) { return true; }
        return capabilities::has($actorid, capabilities::TEAM_READ)
            && !empty(organization_model::manager_scope($actorid)['allowed']);
    }

    public static function can_create(int $actorid): bool {
        return team_access::active_actor($actorid) && !view_as::active()
            && has_capability('local/ustar:use', \context_system::instance(), $actorid);
    }

    public static function can_pick_peer(int $actorid, int $userid): bool {
        return self::can_create($actorid) && ($userid === $actorid
            || (\local_ustar\accounts::participates($userid) && team_access::active_actor($userid)
                && has_capability('local/ustar:use', \context_system::instance(), $userid)));
    }

    public static function is_peer_task(int $taskid): bool {
        return !empty(self::meta($taskid)->peerassignment);
    }

    public static function is_hrd(int $actorid): bool {
        return team_access::active_actor($actorid)
            && has_capability('local/ustar:taskescalation', \context_system::instance(), $actorid);
    }

    public static function meta(int $taskid): ?\stdClass {
        global $DB;
        if (!self::available()) { return null; }
        return $DB->get_record('local_ustar_task_meta', ['taskid' => $taskid]) ?: null;
    }

    public static function can_view_record(\stdClass $task, int $actorid): bool {
        if ($task->privacy !== learning_tasks::PRIVACY_ASSIGNED || !team_access::active_actor($actorid)) { return false; }
        if ($actorid === (int)$task->assigneeid || task_people::has((int)$task->id, $actorid)) { return true; }
        if ($actorid === (int)($task->assignerid ?? 0) && self::is_peer_task((int)$task->id)) {
            return true;
        }
        return team_access::company($actorid) || learning_tasks::can_assign($actorid, (int)$task->assigneeid);
    }

    public static function reviewer(\stdClass $task): int {
        if (self::is_peer_task((int)$task->id)) {
            $creator = (int)$task->assignerid;
            return team_access::active_actor($creator) ? $creator : 0;
        }
        $manager = org::manager_id((int)$task->assigneeid);
        if ($manager > 1 && learning_tasks::can_assign($manager, (int)$task->assigneeid)) { return $manager; }
        // Explicit company actors may own a task for an employee without a reporting line.
        $creator = (int)$task->assignerid;
        return !$manager && team_access::company($creator)
            && learning_tasks::can_assign($creator, (int)$task->assigneeid) ? $creator : 0;
    }

    public static function can_review_record(\stdClass $task, int $actorid): bool {
        if (!self::can_view_record($task, $actorid)) { return false; }
        $reviewer = self::reviewer($task);
        return $reviewer ? $reviewer === $actorid : (!self::is_peer_task((int)$task->id) && self::is_hrd($actorid));
    }

    /** ACL before LIMIT; no private-note rows enter any aggregate. */
    public static function scope_sql(int $actorid, string $scope = 'mine', bool $archive = false): array {
        if (!team_access::active_actor($actorid)) { self::deny(); }
        $where = "t.privacy = :privacy AND t.archivedat " . ($archive ? "> 0" : "= 0");
        $params = ['privacy' => learning_tasks::PRIVACY_ASSIGNED];
        $peerowner = '(t.assignerid = :peercreator AND EXISTS (
            SELECT 1 FROM {local_ustar_task_meta} peermeta WHERE peermeta.taskid = t.id AND peermeta.peerassignment = 1))';
        if ($scope === 'outgoing' && !self::can_manage($actorid)) {
            return [$where . ' AND ' . $peerowner, $params + ['peercreator' => $actorid]];
        }
        if ($scope === 'mine' || ($scope === 'accessible' && !self::can_manage($actorid))) {
            return [$where . ' AND (t.assigneeid = :actor OR EXISTS (
                SELECT 1 FROM {local_ustar_task_people} tp WHERE tp.taskid = t.id AND tp.userid = :participating)
                OR ' . $peerowner . ')',
                $params + ['actor' => $actorid, 'participating' => $actorid, 'peercreator' => $actorid]];
        }
        if (!self::can_manage($actorid)) { self::deny(); }
        if ($scope === 'outgoing') {
            $where .= ' AND t.assignerid = :creator'; $params['creator'] = $actorid;
        }
        if (!team_access::company($actorid)) {
            global $DB;
            $ids = array_values(array_unique(array_map('intval', organization_model::manager_scope($actorid)['userids'] ?? [])));
            if ($scope === 'accessible') {
                $params['participating'] = $actorid;
                $ids[] = $actorid;
            }
            $assignees = '1 = 0';
            if ($ids) {
                [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'scope');
                $assignees = 't.assigneeid ' . $insql;
                $params += $inparams;
            }
            if ($scope === 'accessible') {
                $assignees .= ' OR EXISTS (SELECT 1 FROM {local_ustar_task_people} tp
                    WHERE tp.taskid = t.id AND tp.userid = :participating)';
            }
            if (in_array($scope, ['accessible', 'outgoing'], true)) {
                $assignees .= ' OR ' . $peerowner;
                $params['peercreator'] = $actorid;
            }
            $where .= ' AND (' . $assignees . ')';
        }
        return [$where, $params];
    }

    public static function rows(int $actorid, string $scope, string $filter = 'all', int $page = 0,
            int $from = 0, int $to = 0, string $query = '', string $kind = '', string $status = '', int $limit = 0,
            int $projectid = 0, bool $archive = false, bool $scheduled = true, string $labelcolor = '',
            string $projectstage = '', bool $colorsort = false, ?array $smartquery = null): array {
        global $DB;
        $pagesize = $limit ?: ($status === '' ? 50 : 20);
        [$where, $params] = self::scope_sql($actorid, $scope, $archive);
        if ($projectid) {
            projects::get($projectid, $actorid);
            $where .= ' AND m.projectid = :project';
            $params['project'] = $projectid;
        }
        if ($projectid && $projectstage !== '') {
            $where .= ' AND ' . project_board::effective_stage_sql() . ' = :projectstage';
            $params['projectstage'] = $projectstage;
        }
        if (workplace_color::filter($labelcolor) !== '') {
            $where .= " AND COALESCE(m.labelcolor, 'neutral') = :labelcolor";
            $params['labelcolor'] = $labelcolor;
        }
        self::apply_task_filters($where, $params, $filter, $smartquery === null ? $query : '');
        if ($smartquery !== null) {
            [$restrictions, $bindings] = task_filter_query::compile($DB, $smartquery, $actorid, time());
            $where .= $restrictions;
            $params += $bindings;
        }
        if ($from && $to) {
            if ($to <= $from || $to - $from > 93 * DAYSECS) { throw new \invalid_parameter_exception('Окно календаря не более 93 дней.'); }
            $where .= $scheduled
                ? ' AND t.dueat >= :fromdate AND t.dueat < :todate'
                : " AND ((t.dueat >= :fromdate AND t.dueat < :todate)
                        OR (COALESCE(t.dueat, 0) = 0 AND t.status IN ('assigned','in_progress','in_review')))"; $params += ['fromdate' => $from, 'todate' => $to];
        }
        if ($kind === 'other') { $where .= " AND (m.kind IS NULL OR m.kind <> 'checklist')"; }
        else if ($kind !== '') { $where .= ' AND m.kind = :kind'; $params['kind'] = $kind; }
        if ($status !== '') {
            $where .= ' AND t.status = :kanbanstatus';
            $params['kanbanstatus'] = $status;
        }
        $sql = ' FROM {local_ustar_learning_tasks} t LEFT JOIN {local_ustar_task_meta} m ON m.taskid=t.id WHERE ' . $where;
        $total = $DB->count_records_sql('SELECT COUNT(t.id)' . $sql, $params);
        if (!$total) {
            return ['items' => [], 'total' => 0, 'page' => 0, 'hasmore' => false];
        }
        $page = min(max(0, $page), intdiv($total - 1, $pagesize));
        $order = $smartquery !== null ? task_filter_query::order($smartquery) : ($colorsort ? "COALESCE(m.labelcolor, 'neutral'), " : '') . ($scheduled ? 'COALESCE(t.dueat, 0), t.id' : 't.timemodified DESC, t.id DESC');
        $tasks = $DB->get_records_sql('SELECT t.*' . $sql . ' ORDER BY ' . $order, $params, $page * $pagesize, $pagesize);
        $out = []; $metas = []; $names = []; $coworkers = [];
        if ($tasks) {
            $metas = $DB->get_records_list('local_ustar_task_meta', 'taskid', array_keys($tasks));
            $metas = array_column(array_values($metas), null, 'taskid');
            $ids = [];
            foreach ($tasks as $task) { $ids[] = (int)$task->assigneeid; $ids[] = (int)$task->assignerid; }
            $names = self::names($ids);
            if ($status !== '') {
                [$taskset, $taskparams] = $DB->get_in_or_equal(array_keys($tasks), SQL_PARAMS_NAMED, 'boardtask');
                $coworkers = $DB->get_records_select_menu(task_people::TABLE, "taskid $taskset AND userid = :performer
                    AND role = 'coworker'", $taskparams + ['performer' => $actorid], '', 'taskid,id');
            }
        }
        foreach ($tasks as $task) {
            $meta = $metas[$task->id] ?? null;
            $item = self::present($task, $meta, true, $names);
            if ($status !== '') {
                $item['canexecute'] = !$item['archived'] && ((int)$task->assigneeid === $actorid
                    || ($item['kind'] !== 'retraining' && isset($coworkers[$task->id])));
                $item['canreview'] = $task->status === 'in_review' && ($meta
                    ? self::can_review_record($task, $actorid) : (int)$task->assignerid === $actorid);
            }
            $out[] = $item;
        }
        return ['items' => $out, 'total' => $total, 'page' => $page, 'hasmore' => ($page + 1) * $pagesize < $total];
    }

    /** Names only of participants in tasks visible in the selected existing ACL. */
    public static function filter_people(int $actorid, string $scope, bool $archive = false, bool $personalplan = false): array {
        global $DB;
        [$where, $params] = self::scope_sql($actorid, $scope, $archive);
        if ($personalplan) {
            // A personal plan contains only own open assignments, never coworker/peer visibility.
            $where .= " AND t.assigneeid=:planowner AND t.status IN ('assigned','in_progress','in_review')";
            $params['planowner'] = $actorid;
        }
        $sets = []; $userids = [];
        foreach (task_filter_query::PEOPLE as $role) {
            $from = ' FROM {local_ustar_learning_tasks} t';
            $whereRole = $where;
            $p = $params;
            if (in_array($role, ['assignee','assigner'], true)) {
                $col = 't.'.$role.'id';
            } else {
                $col = 'sfperson.userid';
                $from .= ' JOIN {local_ustar_task_people} sfperson ON sfperson.taskid=t.id';
                $whereRole .= ' AND sfperson.role=:filterpersonrole';
                $p['filterpersonrole'] = $role;
            }
            $rows = $DB->get_records_sql('SELECT DISTINCT '.$col.' AS userid'.$from.' WHERE '.$whereRole.
                ' AND '.$col.'>0 ORDER BY userid', $p, 0, 200);
            $sets[$role] = array_keys($rows);
            $userids = array_merge($userids, $sets[$role]);
        }
        $names = self::names($userids);
        foreach ($sets as $role=>$ids) {
            $sets[$role] = array_intersect_key($names, array_fill_keys($ids, true));
            asort($sets[$role], SORT_NATURAL|SORT_FLAG_CASE);
        }
        return $sets;
    }

    public static function calendar_year_counts(int $actor, string $scope, int $projectid, string $color,
            \DateTimeImmutable $start, \DateTimeImmutable $end): array {
        global $DB;
        [$where, $params] = self::scope_sql($actor, $scope);
        if ($projectid) {
            projects::get($projectid, $actor);
            $where .= ' AND m.projectid = :projectid';
            $params['projectid'] = $projectid;
        }
        if (workplace_color::filter($color) !== '') {
            $where .= " AND COALESCE(m.labelcolor, 'neutral') = :color";
            $params['color'] = $color;
        }
        $records = $DB->get_recordset_sql("SELECT t.dueat FROM {local_ustar_learning_tasks} t
            LEFT JOIN {local_ustar_task_meta} m ON m.taskid = t.id
            WHERE $where AND t.dueat >= :periodstart AND t.dueat < :periodend",
            $params + ['periodstart' => $start->getTimestamp(), 'periodend' => $end->getTimestamp()]);
        $counts = [];
        try {
            foreach ($records as $row) {
                $date = $start->setTimestamp((int)$row->dueat)->format('Y-m-d');
                $counts[$date] = ($counts[$date] ?? 0) + 1;
            }
        } finally {
            $records->close();
        }
        return $counts;
    }

    /** Narrow an existing actor-scoped WHERE; this is not an ACL. */
    public static function apply_task_filters(string &$where, array &$params, string $filter, string $query): void {
        global $DB;
        $now = time();
        if ($filter === 'active') { $where .= " AND t.status IN ('assigned','in_progress')"; }
        else if ($filter === 'review') { $where .= " AND t.status='in_review'"; }
        else if ($filter === 'late') {
            $where .= " AND t.status IN ('assigned','in_progress') AND t.dueat>0 AND t.dueat < :now"; $params['now'] = $now;
        } else if ($filter === 'done') { $where .= " AND t.status IN ('completed','cancelled')"; }
        if ($query !== '') {
            $where .= ' AND ' . $DB->sql_like('t.title', ':query', false);
            $params['query'] = '%' . $DB->sql_like_escape(clean_param($query, PARAM_TEXT)) . '%';
        }
    }

    /** Return occupied calendar days without hydrating tasks or applying list pagination. */
    public static function due_days(int $actorid, string $scope, string $filter, string $query,
            \DateTimeImmutable $start, \DateTimeImmutable $end, ?array $smartquery = null, string $labelcolor = ''): array {
        global $DB;
        if ($end <= $start || $end > $start->modify('+31 days')) {
            throw new \invalid_parameter_exception('Выберите период календаря до 31 дня.');
        }
        [$where, $params] = self::scope_sql($actorid, $scope);
        self::apply_task_filters($where, $params, $filter, $smartquery === null ? $query : '');
        if ($smartquery !== null) {
            [$restrictions, $bindings] = task_filter_query::compile($DB, $smartquery, $actorid, time());
            $where .= $restrictions;
            $params += $bindings;
        }
        if ($labelcolor !== '') {
            $where .= " AND COALESCE(m.labelcolor, 'neutral') = :duecolor";
            $params['duecolor'] = $labelcolor;
        }
        $params += ['periodstart' => $start->getTimestamp(), 'periodend' => $end->getTimestamp()];
        $fields = [];
        $dates = [];
        for ($day = $start; $day < $end; $day = $next) {
            $index = count($dates);
            $next = $day->modify('+1 day');
            $dates['day' . $index] = $day->format('Y-m-d');
            $params['s' . $index] = $day->getTimestamp();
            $params['e' . $index] = min($next->getTimestamp(), $end->getTimestamp());
            $fields[] = "MAX(CASE WHEN t.dueat >= :s$index AND t.dueat < :e$index THEN 1 ELSE 0 END) AS day$index";
        }
        $flags = $DB->get_record_sql('SELECT ' . implode(', ', $fields) . '
            FROM {local_ustar_learning_tasks} t LEFT JOIN {local_ustar_task_meta} m ON m.taskid=t.id
            WHERE ' . $where . ' AND t.dueat >= :periodstart AND t.dueat < :periodend', $params, MUST_EXIST);
        return array_intersect_key($dates, array_filter((array)$flags));
    }

    /** Fetch only the draft inputs needed by the assignee's quick report forms. */
    public static function home_report_inputs(int $actorid, array $taskids): array {
        global $DB;
        self::actor($actorid);
        if (!$taskids) {
            return [];
        }
        [$ids, $params] = $DB->get_in_or_equal($taskids, SQL_PARAMS_NAMED, 'quicktask');
        return $DB->get_records_sql("SELECT t.id, t.version, m.id AS metaid, m.requirephoto,
                                            COALESCE(v.definitionjson, m.checklistjson) AS definitionjson, r.id AS priorreport, r.answersjson, r.commenttext
                                       FROM {local_ustar_learning_tasks} t
                                  LEFT JOIN {local_ustar_task_meta} m ON m.taskid = t.id
                                  LEFT JOIN {local_ustar_task_tpl_versions} v ON v.id = m.templateversionid
                                  LEFT JOIN {local_ustar_task_reports} r ON r.taskid = t.id AND r.taskversion = (
                                                    SELECT MAX(previous.taskversion)
                                                      FROM {local_ustar_task_reports} previous WHERE previous.taskid = t.id)
                                      WHERE t.id $ids AND t.assigneeid = :actor AND t.privacy = :privacy AND t.archivedat = 0
                                            AND t.status IN ('assigned','in_progress')",
            $params + ['actor' => $actorid, 'privacy' => learning_tasks::PRIVACY_ASSIGNED]);
    }

    /** Moves that can start directly or open the normal report/review form. */
    public static function kanban_moves(array $task, int $actor): array {
        if (view_as::active() || !empty($task['archived'])) {
            return [];
        }
        if ($task['status'] === 'in_review' && !empty($task['canreview'])) {
            return ['completed' => 'approve', 'in_progress' => 'return'];
        }
        if (!($task['canexecute'] ?? ($task['assigneeid'] === $actor))) {
            return [];
        }
        $moves = $task['status'] === 'assigned' ? ['in_progress' => 'start'] : [];
        if ($task['kind'] !== 'retraining' && in_array($task['status'], ['assigned', 'in_progress'], true)) {
            $moves[$task['requirereview'] ? 'in_review' : 'completed'] = 'report';
        }
        return $moves;
    }

    public static function summary(int $actorid, string $scope, int $from = 0, int $to = 0): array {
        global $DB;
        [$where, $params] = self::scope_sql($actorid, $scope);
        if ($from && $to) {
            $where .= " AND ((t.dueat >= :f AND t.dueat < :e)
                OR (COALESCE(t.dueat, 0) = 0 AND t.status IN ('assigned','in_progress','in_review')))";
            $params += ['f' => $from, 'e' => $to];
        }
        $now = time();
        $params += ['now' => $now];
        $row = $DB->get_record_sql("SELECT COUNT(t.id) AS total,
            SUM(CASE WHEN t.status IN ('assigned','in_progress') THEN 1 ELSE 0 END) AS active,
            SUM(CASE WHEN t.status='in_review' THEN 1 ELSE 0 END) AS review,
            SUM(CASE WHEN t.status IN ('assigned','in_progress') AND t.dueat>0 AND t.dueat<:now THEN 1 ELSE 0 END) AS late
            FROM {local_ustar_learning_tasks} t WHERE $where", $params);
        return array_map('intval', (array)$row);
    }

    public static function analytics(int $actorid, string $scope, int $from, int $to): array {
        global $DB;
        if ($to <= $from || $to - $from > 93 * DAYSECS) { throw new \invalid_parameter_exception('Период аналитики: до 93 дней.'); }
        [$where, $params] = self::scope_sql($actorid, $scope);
        if ($scope === 'mine') {
            $where .= " AND t.assigneeid=:personal";
            $params['personal'] = $actorid;
        }
        $where .= " AND t.dueat>=:fromdate AND t.dueat<:todate AND t.dueat<=:cutoff AND t.status<>'cancelled'";
        $params += ['fromdate' => $from, 'todate' => $to, 'cutoff' => time()];
        $rows = $DB->get_records_sql("SELECT t.assigneeid AS id, COUNT(t.id) AS due,
            SUM(CASE WHEN t.status='completed' THEN 1 ELSE 0 END) AS accepted,
            SUM(CASE WHEN t.status='in_review' THEN 1 ELSE 0 END) AS review,
            SUM(CASE WHEN t.status IN ('assigned','in_progress') THEN 1 ELSE 0 END) AS late,
            SUM(COALESCE(g.coins,0)) AS coins,
            SUM(CASE WHEN t.status='completed' AND m.submittedat>0 AND m.submittedat<=t.dueat THEN 1 ELSE 0 END) AS ontime
            FROM {local_ustar_learning_tasks} t LEFT JOIN {local_ustar_task_meta} m ON m.taskid=t.id
            LEFT JOIN {local_ustar_reward_grants} g ON g.userid=t.assigneeid AND g.eventkey = " . $DB->sql_concat("'work-task:'", "CAST(t.id AS VARCHAR(32))") . "
            WHERE $where GROUP BY t.assigneeid ORDER BY t.assigneeid", $params, 0, 501);
        if (count($rows) > 500) { throw new \invalid_parameter_exception('Сузьте область аналитики: более 500 сотрудников.'); }
        $out = []; $names = $rows ? self::names(array_keys($rows)) : [];
        foreach ($rows as $row) { $item = (array)$row; $item['fullname'] = $names[$row->id] ?? '—'; $out[] = $item; }
        return $out;
    }

    public static function names(array $ids): array {
        global $DB;
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach ($DB->get_records_list('user', 'id', array_values(array_unique($ids)), '',
                'id,firstname,lastname,firstnamephonetic,lastnamephonetic,middlename,alternatename') as $u) {
            $out[$u->id] = fullname($u);
        }
        return $out;
    }
    public static function name(int $userid): string { return self::names([$userid])[$userid] ?? '—'; }

    public static function present(\stdClass $task, ?\stdClass $m = null, bool $loaded = false, array $names = []): array {
        if (!$loaded) { $m = self::meta((int)$task->id); }
        return ['id' => (int)$task->id, 'title' => (string)$task->title, 'status' => (string)$task->status,
            'assigneeid' => (int)$task->assigneeid, 'assignee' => $names[$task->assigneeid] ?? self::name((int)$task->assigneeid),
            'assignerid' => (int)$task->assignerid, 'assigner' => $names[$task->assignerid] ?? self::name((int)$task->assignerid),
            'changed' => (int)$task->timemodified, 'description' => (string)$task->description, 'dueat' => (int)$task->dueat, 'version' => (int)$task->version,
            'kind' => $m ? $m->kind : 'task', 'photo' => $m && !empty($m->requirephoto),
            'requirereview' => !empty($task->requirereview),
            'projectid' => (int)($m->projectid ?? 0), 'important' => !empty($m->important),
            'labelcolor' => workplace_color::get($m->labelcolor ?? null),
            'archived' => !empty($task->archivedat),
            'parentid' => $m ? (int)$m->parentid : 0, 'seriesid' => $m ? (int)$m->seriesid : 0,
            'submittedat' => $m ? (int)$m->submittedat : 0, 'reviewdueat' => $m ? (int)$m->reviewdueat : 0,
            'timezone' => $m ? $m->timezone : 'Europe/Moscow', 'kpiweight' => $m ? (int)$m->kpiweight : 0,
            'relatedtype' => $task->relatedtype, 'relatedid' => (int)$task->relatedid,
            'reviewlate' => $m && $task->status === 'in_review' && $m->reviewdueat > 0 && $m->reviewdueat < time(),
            'late' => in_array($task->status, ['assigned', 'in_progress'], true) && $task->dueat && $task->dueat < time()];
    }

    public static function detail(int $taskid, int $actorid, bool $history = false): array {
        global $DB;
        learning_tasks::view($taskid, $actorid);
        $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid], '*', MUST_EXIST);
        if ($task->privacy !== learning_tasks::PRIVACY_ASSIGNED) { self::deny(); }
        $meta = self::meta($taskid);
        $out = self::present($task, $meta, true);
        $out['meta'] = $meta;
        $out['canexecute'] = empty($task->archivedat) && ((int)$task->assigneeid === $actorid
            || ($meta && $meta->kind !== 'retraining' && task_people::can_execute($task, $actorid)));
        $out['people'] = $DB->get_records_menu(task_people::TABLE, ['taskid' => $taskid], 'userid', 'userid,role');
        $out['fields'] = self::fields($out['meta']);
        $reportwhere = ['taskid' => $taskid];
        if ((int)$task->assigneeid !== $actorid && !task_people::can_execute($task, $actorid)) {
            $reportwhere['status'] = 'final';
        }
        $out['reports'] = array_values($DB->get_records('local_ustar_task_reports', $reportwhere, 'taskversion DESC', '*', 0, 50));
        if ($meta && $meta->kind === 'task' && $out['fields']) {
            // Item participants see checklist progress, not the assignee's draft report or result files.
            $latest = isset($reportwhere['status']) ? self::latest_report($taskid) : ($out['reports'][0] ?? null);
            $out['checkanswers'] = array_intersect_key(json_decode($latest->answersjson ?? '{}', true, 512, JSON_THROW_ON_ERROR),
                array_column($out['fields'], null, 'key'));
            $out['checkfiles'] = task_files::checklist_files($taskid);
            $out['itemproofs'] = [];
            $out['itemproofcurrent'] = [];
            if (!view_as::active() && $DB->record_exists('files', ['contextid' => \context_system::instance()->id,
                    'component' => 'local_ustar', 'filearea' => task_files::ITEM_RESULT, 'itemid' => $taskid])) {
                $full = task_people::can_execute($task, $actorid);
                $proofreports = [];
                foreach ($out['reports'] as $report) { $proofreports[(int)$report->taskversion] = $report; }
                if ($latest) { $proofreports[(int)$latest->taskversion] = $latest; }
                krsort($proofreports, SORT_NUMERIC);
                foreach ($proofreports as $version => $report) {
                    $keys = self::item_result_keys($out['fields'], $report->status === 'final', $full, $actorid);
                    if ($keys) {
                        $out['itemproofs'][$version] = task_files::item_result_view($taskid, $version, $keys);
                        foreach ($keys as $fieldkey) { $out['itemproofcurrent'][$fieldkey] ??= $version; }
                    }
                }
            }
        }
        $out['files'] = task_files::list_for($taskid, $actorid);
        $out['events'] = learning_tasks::events($taskid, $actorid, 50, $history);
        $out['canreview'] = empty($task->archivedat) && ($out['meta']
            ? self::can_review_record($task, $actorid) : (int)$task->assignerid === $actorid);
        $out['canarchive'] = self::can_edit($task, $actorid);
        $out['canedit'] = $out['canarchive'] && empty($task->archivedat);
        $out['canreassign'] = $out['canedit'] && $task->status === 'assigned'
            && self::assignment_can_change($taskid, $out['meta']);
        $out['reviewer'] = self::name($out['meta'] ? self::reviewer($task) : (int)$task->assignerid);
        return $out;
    }

    /** Revising the assignee must not redirect an existing report, learning assignment or series. */
    public static function assignment_can_change(int $taskid, ?\stdClass $meta): bool {
        global $DB;
        return !$meta || (!$meta->seriesid && $meta->kind !== 'retraining'
            && !$DB->record_exists('local_ustar_task_reports', ['taskid' => $taskid]));
    }

    public static function can_read_result(int $taskid, int $actorid, int $version): bool {
        global $DB;
        if (!self::meta($taskid)) { return true; }
        $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid], '*', MUST_EXIST);
        if (!self::can_view_record($task, $actorid)) { return false; }
        return task_people::can_execute($task, $actorid) || $DB->record_exists('local_ustar_task_reports',
            ['taskid' => $taskid, 'taskversion' => $version, 'status' => 'final']);
    }

    /** Draft evidence follows the item's assignment; final evidence uses the existing task-view boundary. */
    private static function item_result_keys(array $fields, bool $final, bool $full, int $actorid): array {
        $keys = [];
        foreach ($fields as $field) {
            if (preg_match(inline_checklist::KEY_PATTERN, (string)$field['key'])
                    && ($final || $full || (int)($field['assigneeid'] ?? 0) === $actorid)) {
                $keys[] = (string)$field['key'];
            }
        }
        return $keys;
    }

    public static function can_read_item_result(int $taskid, int $actorid, int $version, string $key): bool {
        global $DB;
        if ($version <= 0 || view_as::active() || !preg_match(inline_checklist::KEY_PATTERN, $key)) { return false; }
        $meta = self::meta($taskid);
        $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid]);
        if (!$meta || $meta->kind !== 'task' || !$task || !self::can_view_record($task, $actorid)) { return false; }
        $report = $DB->get_record('local_ustar_task_reports', ['taskid' => $taskid, 'taskversion' => $version]);
        if (!$report || !in_array($report->status, ['draft', 'final'], true)) { return false; }
        return in_array($key, self::item_result_keys(self::fields($meta), $report->status === 'final',
            task_people::can_execute($task, $actorid), $actorid), true);
    }

    public static function fields(?\stdClass $meta): array {
        global $DB;
        $inline = json_decode($meta->checklistjson ?? '[]', true, 512, JSON_THROW_ON_ERROR);
        if (!$meta || !$meta->templateversionid) {
            return $inline;
        }
        $v = $DB->get_record('local_ustar_task_tpl_versions', ['id' => $meta->templateversionid], '*', MUST_EXIST);
        return json_decode($v->definitionjson, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function policy_for(int $actorid): array {
        global $DB;
        $record = $DB->get_record('local_ustar_task_settings', ['ownerid' => $actorid]);
        return $record ? policy::validate(json_decode($record->policyjson, true)) : policy::defaults();
    }

    public static function save_policy(int $actorid, array $input, int $expected): void {
        global $DB;
        self::actor($actorid);
        if (!self::can_manage($actorid)) { self::deny(); }
        $policy = policy::validate($input);
        $lock = self::lock('task-policy:' . $actorid);
        try {
            $tx = $DB->start_delegated_transaction();
            $row = $DB->get_record('local_ustar_task_settings', ['ownerid' => $actorid]);
            if (($row ? (int)$row->revision : 0) !== $expected) { self::conflict(); }
            if ($row) {
                $row->policyjson = self::json($policy); $row->revision++; $row->timemodified = time();
                $DB->update_record('local_ustar_task_settings', $row);
            } else {
                $DB->insert_record('local_ustar_task_settings', (object)['ownerid' => $actorid, 'revision' => 1,
                    'policyjson' => self::json($policy), 'timemodified' => time()]);
            }
            $tx->allow_commit();
        } finally { $lock->release(); }
    }

    public static function templates(int $actorid): array {
        global $DB;
        return array_values($DB->get_records('local_ustar_task_templates', ['ownerid' => $actorid, 'active' => 1],
            'title ASC', '*', 0, 100));
    }

    public static function save_template(int $actorid, int $id, int $expected, string $title, array $fields,
            int $weight, bool $photo): int {
        global $DB;
        self::actor($actorid);
        if (!self::can_manage($actorid)) { self::deny(); }
        $title = self::title($title); $fields = policy::definition($fields); self::weight($weight);
        $lock = self::lock('task-template:' . ($id ?: 'new-' . $actorid));
        try {
            $tx = $DB->start_delegated_transaction();
            $row = $id ? $DB->get_record('local_ustar_task_templates', ['id' => $id], '*', MUST_EXIST) : null;
            if ($row && ((int)$row->ownerid !== $actorid || !$row->active)) { self::deny(); }
            if (($row ? (int)$row->revision : 0) !== $expected) { self::conflict(); }
            if (!$row) {
                $id = $DB->insert_record('local_ustar_task_templates', (object)['ownerid' => $actorid, 'title' => $title,
                    'revision' => 1, 'versionid' => 0, 'active' => 1, 'timecreated' => time(), 'timemodified' => time()]);
                $row = $DB->get_record('local_ustar_task_templates', ['id' => $id], '*', MUST_EXIST);
            } else { $row->revision++; }
            $versionid = $DB->insert_record('local_ustar_task_tpl_versions', (object)['templateid' => $id,
                'versionno' => $row->revision, 'definitionjson' => self::json($fields), 'kpiweight' => $weight,
                'requirephoto' => $photo ? 1 : 0, 'createdby' => $actorid, 'timecreated' => time()]);
            $row->title = $title; $row->versionid = $versionid; $row->timemodified = time();
            $DB->update_record('local_ustar_task_templates', $row);
            $tx->allow_commit();
            return (int)$id;
        } finally { $lock->release(); }
    }

    /** Validate one assignment, with current org/learning scope checked before any write. */
    public static function create(int $actorid, int $assigneeid, array $input, array $uploads = [], array $checklistuploads = []): int {
        global $DB;
        self::actor($actorid);
        $reportid = (int)($input['briefreport'] ?? 0);
        $parent = (int)($input['parentid'] ?? 0);
        $key = null;
        if ($reportid) {
            $nonce = (string)($input['briefkey'] ?? '');
            if ($parent || ($input['kind'] ?? 'task') !== 'task' || !empty($input['repeat'])
                    || !preg_match('/\A[A-Za-z0-9]{20,64}\z/', $nonce)) {
                throw new input_error('Из брифинга создаётся разовое поручение. Повторно откройте форму.');
            }
            \local_ustar\briefing\service::linked_report($actorid, $reportid);
            $key = hash('sha256', implode(':', [$actorid, $reportid, $nonce]));
        }
        $lock = $key ? self::lock('briefing-task:' . $key) : ($parent ? self::lock('learning-task:' . $parent) : null);
        $projectlock = null;
        try {
            if (!empty($input['projectid'])) {
                $projectlock = self::lock('workplace-project:' . (int)$input['projectid']);
            }
            if ($key) {
                $existing = (int)$DB->get_field('local_ustar_task_meta', 'taskid', ['briefkey' => $key]);
                if ($existing) {
                    self::detail($existing, $actorid);
                    return $existing;
                }
            }
            $created = self::create_assignments($actorid, [$assigneeid], $input, $uploads, $key, $checklistuploads);
            return $created[$assigneeid];
        } finally {
            $projectlock?->release();
            $lock?->release();
        }
    }

    /** One preview, one transaction and one replay receipt for the entire submission. */
    public static function create_target(int $actorid, array $target, array $input, array $uploads = [],
            array $checklistuploads = []): array {
        global $DB;
        self::actor($actorid);
        $mode = $target['mode'];
        $managed = self::can_manage($actorid);
        if (!self::can_create($actorid) || ($mode !== 'person' && !$managed)) {
            self::deny();
        }
        if (!isset(recipients::MODES[$mode]) || !preg_match('/\A[A-Za-z0-9]{32}\z/', $target['request'])) {
            throw new \moodle_exception('taskassignmentchanged', 'local_ustar');
        }
        $reportid = (int)($input['briefreport'] ?? 0);
        $parentid = (int)($input['parentid'] ?? 0);
        $kind = $input['kind'] ?? 'task';
        if (!$managed && $kind !== 'task') {
            self::deny();
        }
        if (($mode !== 'person' && ($reportid || $parentid || $kind === 'retraining'))
                || ($reportid && ($parentid || $kind !== 'task' || !empty($input['repeat'])))) {
            throw new \moodle_exception('taskassignmentindividual', 'local_ustar');
        }
        if ($reportid) {
            \local_ustar\briefing\service::linked_report($actorid, $reportid);
        }
        $key = hash('sha256', 'workspace-create:' . $actorid . ':' . $target['request']);
        $request = [$target, $input, task_files::fingerprints($uploads)];
        if ($checklistuploads) {
            $request[] = array_map([task_files::class, 'fingerprints'], $checklistuploads);
        }
        $fingerprint = hash('sha256', self::json($request));
        $lock = self::lock('workspace-create:' . $key);
        $parentlock = null;
        $projectlock = null;
        try {
            // The historical indexed request key keeps old briefing requests and new form submits separate.
            $first = (int)$DB->get_field('local_ustar_task_meta', 'taskid', ['briefkey' => $key]);
            if ($first) {
                $event = $DB->get_field('local_ustar_learning_task_events', 'datajson',
                    ['taskid' => $first, 'actorid' => $actorid, 'eventtype' => 'task_assignment_receipt'], MUST_EXIST);
                $receipt = json_decode($event, true, 512, JSON_THROW_ON_ERROR);
                if (!hash_equals($receipt['fingerprint'], $fingerprint)) {
                    throw new \moodle_exception('taskassignmentduplicate', 'local_ustar');
                }
                return ['first' => $first, 'count' => (int)$receipt['count']];
            }
            if ($parentid) {
                $parentlock = self::lock('learning-task:' . $parentid);
            }
            $allowpeers = $mode === 'person' && $kind === 'task' && !$reportid;
            $catalog = recipients::catalog($actorid, $mode !== 'person', $allowpeers);
            $ids = recipients::selection($catalog, $mode, $target['department'], $target['position'], $target['user']);
            if (!$ids || !hash_equals(recipients::token($ids), $target['token'])) {
                throw new \moodle_exception('taskassignmentchanged', 'local_ustar');
            }
            if (count($ids) > recipients::MAX_BATCH) {
                throw new \moodle_exception('taskassignmentlimit', 'local_ustar', '', recipients::MAX_BATCH);
            }

            sort($ids, SORT_NUMERIC);
            $projectid = (int)($input['projectid'] ?? 0);
            if ($projectid) {
                $projectlock = self::lock('workplace-project:' . $projectid);
            }
            $tx = $DB->start_delegated_transaction();
            try {
                $created = self::create_assignments($actorid, $ids, $input, $uploads, $key, $checklistuploads, $allowpeers);
                $first = reset($created);
                $count = count($created);
                self::event($first, $actorid, 'task_assignment_receipt', ['fingerprint' => $fingerprint, 'count' => $count]);
                $tx->allow_commit();
                return ['first' => $first, 'count' => $count];
            } catch (\Throwable $error) {
                $tx->rollback($error);
            }
        } finally {
            if ($projectlock) {
                $projectlock->release();
            }
            if ($parentlock) {
                $parentlock->release();
            }
            $lock->release();
        }
    }

    private static function create_assignments(int $actorid, array $assignees, array $input, array $uploads,
            ?string $briefkey, array $checklistuploads, bool $allowpeers = false): array {
        global $DB;
        $title = self::title((string)($input['title'] ?? ''));
        $kind = (string)($input['kind'] ?? 'task');
        if (!in_array($kind, ['task', 'checklist', 'retraining'], true)) { throw new input_error('Неизвестный тип задачи.'); }
        $p = policy::validate($input['policy'] ?? self::policy_for($actorid));
        $dueat = ($input['date'] ?? '') === '' && empty($input['repeat']) && $kind !== 'retraining'
            ? 0 : calendar::timestamp($input['date'] ?? '', $input['clock'] ?? '', $p['timezone']);
        $parentid = (int)($input['parentid'] ?? 0);
        $projectid = (int)($input['projectid'] ?? 0);
        $peer = $allowpeers && count($assignees) === 1 && !learning_tasks::can_assign($actorid, reset($assignees));
        if ($peer && (!self::can_pick_peer($actorid, reset($assignees)) || !empty($input['repeat']))) {
            throw new input_error('Создайте разовую задачу себе или действующему сотруднику.');
        }
        $people = task_people::validate($actorid, $assignees, $input, $peer);
        if ($parentid) {
            $parent = self::detail($parentid, $actorid);
            if ($parent['archived'] || $projectid !== $parent['projectid']
                    || in_array($parent['status'], ['completed', 'cancelled', 'in_review'], true)
                    || ($parent['assigneeid'] !== $actorid && !$parent['canedit'])
                    || ($parent['dueat'] && (!$dueat || $dueat > $parent['dueat']))) {
                throw new input_error('Делегировать можно активную задачу в пределах её срока.');
            }
        }
        if (!empty($input['repeat']) && ($parentid || !calendar::is_workday($input['date'], $p))) {
            throw new input_error('Серия начинается в выбранный рабочий день и не связывается с разовым родительским поручением.');
        }
        $templateversionid = 0; $weight = (int)($input['kpiweight'] ?? 10); $photo = !empty($input['requirephoto']);
        if ($kind === 'checklist') {
            $template = $DB->get_record('local_ustar_task_templates', ['id' => (int)($input['templateid'] ?? 0),
                'ownerid' => $actorid, 'active' => 1], '*', MUST_EXIST);
            $v = $DB->get_record('local_ustar_task_tpl_versions', ['id' => $template->versionid], '*', MUST_EXIST);
            $templateversionid = (int)$v->id; $weight = (int)$v->kpiweight; $photo = !empty($v->requirephoto);
        }
        $labels = array_values(array_filter(array_map('trim', preg_split('/\R/u', $input['checklist'] ?? '') ?: []),
            static fn(string $label): bool => $label !== ''));
        $checklist = !empty($input['checklistitems'])
            ? inline_checklist::definition($input['checklistitems'], $input['checklistdepths'] ?? [],
                $input['checklistdetails'] ?? [], $p['timezone'])
            : ($labels ? policy::definition(array_map(static fn($label) => ['label' => $label, 'required' => true], $labels)) : []);
        if (($checklist && $kind !== 'task') || ($people && $kind === 'retraining')) {
            throw new input_error('Чек-лист с новыми пунктами создаётся в поручении, а повторный курс назначается одному исполнителю.');
        }
        inline_checklist::validate_uploads($checklist, $checklistuploads, $uploads);
        $checkusers = inline_checklist::users($checklist);
        task_people::validate_checklist($actorid, $checkusers, $peer);
        projects::assert_assignment($projectid, $actorid, array_values(array_unique([...$assignees, ...array_keys($people), ...$checkusers])));
        if ($peer) { $weight = 0; }
        $extra = ['peerassignment' => (int)$peer, 'projectid' => $projectid, 'important' => empty($input['important']) ? 0 : 1,
            'labelcolor' => workplace_color::get($input['labelcolor'] ?? null), 'checklistjson' => self::json($checklist)];
        self::weight($weight);
        $series = null;
        if (!empty($input['repeat'])) {
            $enddate = (string)($input['enddate'] ?? '');
            calendar::timestamp($enddate, '00:00', $p['timezone']);
            if ($enddate < $input['date'] || $enddate > calendar::date($dueat + 366 * DAYSECS, $p['timezone'])) {
                throw new input_error('Серия должна завершаться в пределах года от начала.');
            }
            $series = ['assignerid' => $actorid, 'templateversionid' => $templateversionid, 'title' => $title,
                'description' => (string)($input['description'] ?? ''), 'nextdate' => calendar::next_date($input['date'], $p['timezone']),
                'enddate' => $enddate, 'dueclock' => $input['clock'], 'timezone' => $p['timezone'],
                'weekdaysjson' => self::json($p['weekdays']), 'policyjson' => self::json($p), 'kpiweight' => $weight,
                'requirephoto' => $photo ? 1 : 0, 'revision' => 1, 'status' => 'active',
                'workspacejson' => self::json(['meta' => $extra, 'people' => $people, 'checklistanchor' => $input['date'],
                    'checklistfiles' => (bool)$checklistuploads]),
                'timecreated' => time(), 'timemodified' => time()];
        }
        $tx = $DB->start_delegated_transaction();
        try {
            $relatedid = (int)($input['briefreport'] ?? 0);
            $relatedtype = $relatedid ? 'briefing' : '';
            if ($kind === 'retraining') {
                if ($series || count($assignees) !== 1) {
                    throw new \moodle_exception('taskassignmentindividual', 'local_ustar');
                }
                $assigneeid = reset($assignees);
                $policyid = (int)($input['policyid'] ?? 0);
                $eligible = forced_retraining::topics_for_user($actorid, $assigneeid);
                if (!in_array($policyid, array_map(static fn($t) => (int)$t['policyid'], $eligible), true)) {
                    throw new input_error('Выберите ранее пройденный материал, доступный для переобучения сотрудника.');
                }
                $ids = forced_retraining::assign($actorid, $assigneeid, [$policyid], $title);
                $relatedid = (int)$ids[0]; $relatedtype = 'forced_retraining'; $photo = false;
            }
            $assignment = ['title' => $title, 'description' => (string)($input['description'] ?? ''),
                'requirereview' => $kind !== 'retraining', 'dueat' => $dueat,
                'relatedtype' => $relatedtype, 'relatedid' => $relatedid];
            if ($peer) {
                $recipient = reset($assignees);
                $created = [$recipient => learning_tasks::assign_workplace_peer($actorid, $recipient, $assignment, $uploads)];
            } else {
                $created = learning_tasks::assign_many($actorid, $assignees, $assignment, $uploads);
            }
            $first = reset($created);
            foreach ($checklistuploads as $index => $files) {
                task_files::store($first, task_files::CHECKLIST, $files, fieldkey: $checklist[$index]['key']);
            }
            if ($checklistuploads) {
                task_files::copy_checklist_files($first, task_files::CHECKLIST, array_slice(array_values($created), 1), task_files::CHECKLIST);
            }
            foreach ($created as $assigneeid => $id) {
                $seriesid = $series ? $DB->insert_record('local_ustar_task_series', (object)($series + ['assigneeid' => $assigneeid])) : 0;
                $DB->insert_record('local_ustar_task_meta', (object)(['taskid' => $id, 'kind' => $kind,
                    'parentid' => $parentid, 'templateversionid' => $templateversionid, 'seriesid' => $seriesid,
                    'occurdate' => $seriesid ? $input['date'] : '', 'timezone' => $p['timezone'],
                    'kpiweight' => $weight, 'requirephoto' => $photo ? 1 : 0, 'submittedat' => 0,
                    'reviewdueat' => 0, 'reviewedat' => 0, 'policyjson' => self::json(array_replace($p, [
                        'deadlineeditor' => !$seriesid && $kind !== 'retraining' && !empty($input['allowdue'])
                            ? (int)$assigneeid : 0,
                    ])), 'briefkey' => $briefkey] + $extra));
                task_people::insert($id, $people, $title);
                if ($checkusers) {
                    task_people::sync_checklist($id, $assigneeid, $actorid, $title, $checkusers);
                }
                if ($seriesid && $checklistuploads) {
                    task_files::copy_checklist_files($first, task_files::CHECKLIST, [$seriesid], task_files::CHECKLIST_SERIES);
                }
                $briefkey = null;
            }
            $tx->allow_commit();
            return $created;
        } catch (\Throwable $error) {
            $tx->rollback($error);
        }
    }

    /** Hide a task from working views while preserving its record, reports and history. */
    /** Move an existing standalone task while preserving its canonical identity and audit trail. */
    public static function set_project(int $taskid, int $actor, int $version, int $projectid): void {
        global $DB;
        self::actor($actor);
        $lock = self::lock('learning-task:' . $taskid);
        $projectlock = null;
        try {
            $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid], '*', MUST_EXIST);
            if (!self::can_view_record($task, $actor) || !self::can_edit($task, $actor) || $task->archivedat) {
                self::deny();
            }
            if ((int)$task->version !== $version) {
                self::conflict();
            }
            $meta = self::meta($taskid);
            if (!$meta || $meta->parentid || $meta->seriesid || $DB->record_exists('local_ustar_task_meta', ['parentid' => $taskid])) {
                throw new input_error('Связанные задачи и серии назначаются проекту при создании.');
            }
            if ((int)$meta->projectid === $projectid) {
                return;
            }
            if ($projectid) {
                $projectlock = self::lock('workplace-project:' . $projectid);
            }
            $participants = $DB->get_fieldset_select(task_people::TABLE, 'userid', 'taskid = ?', [$taskid]);
            projects::assert_assignment($projectid, $actor, [...$participants, (int)$task->assigneeid]);
            $tx = $DB->start_delegated_transaction();
            $DB->update_record('local_ustar_task_meta', (object)['id' => $meta->id,
                'projectid' => $projectid, 'projectstage' => 'auto']);
            $task->version++;
            $task->timemodified = time();
            $DB->update_record('local_ustar_learning_tasks', $task);
            self::event($taskid, $actor, 'task_project_changed', ['from' => (int)$meta->projectid, 'to' => $projectid]);
            $tx->allow_commit();
        } finally {
            $lock?->release();
            $projectlock?->release();
        }
    }

    public static function set_color(int $taskid, int $actor, int $version, string $color): void {
        global $DB;
        self::actor($actor);
        $lock = self::lock('learning-task:' . $taskid);
        try {
            $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid], '*', MUST_EXIST);
            $meta = self::meta($taskid);
            if (!$meta || !self::can_view_record($task, $actor) || !self::can_edit($task, $actor) || $task->archivedat) {
                self::deny();
            }
            if ((int)$task->version !== $version) {
                self::conflict();
            }
            $color = workplace_color::get($color);
            if ($meta->labelcolor === $color) {
                return;
            }
            $tx = $DB->start_delegated_transaction();
            $DB->set_field('local_ustar_task_meta', 'labelcolor', $color, ['id' => $meta->id]);
            $DB->update_record('local_ustar_learning_tasks', (object)['id' => $taskid,
                'version' => $version + 1, 'timemodified' => time()]);
            self::event($taskid, $actor, 'task_color_changed', ['from' => $meta->labelcolor, 'to' => $color]);
            $tx->allow_commit();
        } finally {
            $lock->release();
        }
    }

    public static function archive(int $taskid, int $actor, int $version, bool $archive): void {
        global $DB;
        self::actor($actor);
        $meta = self::meta($taskid);
        $parentid = (int)($meta->parentid ?? 0);
        $parentlock = $parentid && !$archive ? self::lock('learning-task:' . $parentid) : null;
        $lock = null;
        try {
            $lock = self::lock('learning-task:' . $taskid);
            $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid], '*', MUST_EXIST);
            if (!self::can_view_record($task, $actor) || !self::can_edit($task, $actor)) {
                self::deny();
            }
            if ((int)$task->version !== $version) {
                self::conflict();
            }
            if ($archive === !empty($task->archivedat)) {
                return;
            }
            if ($archive && $DB->record_exists_sql("SELECT 1 FROM {local_ustar_task_meta} m
                JOIN {local_ustar_learning_tasks} t ON t.id = m.taskid
                WHERE m.parentid = :parent AND t.archivedat = 0 AND t.status NOT IN ('completed','cancelled')",
                ['parent' => $taskid])) {
                throw new input_error('Завершите или уберите в архив активные подзадачи.');
            }
            if ($parentlock && !in_array($task->status, ['completed', 'cancelled'], true)) {
                $parent = $DB->get_record('local_ustar_learning_tasks', ['id' => $parentid], 'id,status,archivedat', MUST_EXIST);
                if ($parent->archivedat || !in_array($parent->status, ['assigned', 'in_progress'], true)) {
                    throw new input_error('Активную подзадачу можно восстановить только под активной задачей.');
                }
            }
            $transaction = $DB->start_delegated_transaction();
            $task->archivedat = $archive ? time() : 0;
            $task->timemodified = time();
            $task->version++;
            $DB->update_record('local_ustar_learning_tasks', $task);
            self::event($taskid, $actor, $archive ? 'task_archived' : 'task_restored', []);
            $transaction->allow_commit();
        } finally {
            $lock?->release();
            $parentlock?->release();
        }
    }

    /** Bounded, scoped picker; the command rechecks both tasks under locks. Projects are not changed. */
    public static function link_candidates(int $actor, int $parent, string $query = ''): array {
        global $DB;
        self::actor($actor);
        [$where, $params] = self::scope_sql($actor, 'accessible');
        $where .= " AND t.id<>:linkparent AND t.assignerid=:linkactor
            AND t.status IN ('assigned','in_progress') AND COALESCE(m.parentid,0)=0
            AND COALESCE(m.seriesid,0)=0 AND m.kind<>'retraining'";
        $params += ['linkparent' => $parent, 'linkactor' => $actor];
        $query = \core_text::substr(trim(clean_param($query, PARAM_TEXT)), 0, 100);
        if ($query !== '') {
            $term = $DB->sql_like('t.title', ':linktitle', false);
            $params['linktitle'] = '%' . $DB->sql_like_escape($query) . '%';
            $number = ltrim($query, '#');
            if (ctype_digit($number) && (int)$number > 0) {
                $term = "(t.id=:linkid OR $term)";
                $params['linkid'] = (int)$number;
            }
            $where .= ' AND ' . $term;
        }
        $rows = $DB->get_records_sql("SELECT t.*, m.projectid AS projectid
            FROM {local_ustar_learning_tasks} t JOIN {local_ustar_task_meta} m ON t.id=m.taskid
            WHERE $where ORDER BY t.timemodified DESC,t.id DESC", $params, 0, 80);
        $choices = [];
        foreach ($rows as $task) {
            if (self::can_view_record($task, $actor) && self::can_edit($task, $actor)) {
                $choices[] = (object)['id' => (int)$task->id, 'title' => (string)$task->title,
                    'projectid' => (int)$task->projectid];
            }
        }
        return $choices;
    }

    /** All reparenting goes through one graph lock, then the normal per-task locks. */
    public static function link_task(int $actor, int $parent, int $version, int $child, bool $detach): void {
        global $DB;
        self::actor($actor);
        if ($child < 1 || $parent < 1 || $parent === $child) { self::deny(); }
        $graph = self::lock('workspace-hierarchy');
        try {
            $first = self::lock('learning-task:' . $parent);
            $second = self::lock('learning-task:' . $child);
            $tx = $DB->start_delegated_transaction();
            try {
                foreach ([$parent, $child] as $id) {
                    $task = $DB->get_record_sql('SELECT * FROM {local_ustar_learning_tasks} WHERE id=? FOR UPDATE',
                        [$id], MUST_EXIST);
                    $meta = self::meta($id);
                    if (!$meta || $meta->seriesid || $meta->kind === 'retraining' || $task->archivedat
                            || !self::can_view_record($task, $actor) || !self::can_edit($task, $actor)
                            || !in_array($task->status, ['assigned','in_progress'], true)) {
                        self::deny();
                    }
                    $tasks[$id] = $task;
                    $metas[$id] = $meta;
                }
                if ((int)$tasks[$parent]->version !== $version
                        || (int)$metas[$child]->parentid !== ($detach ? $parent : 0)) {
                    throw new input_error('Обновите карточку. Нужна свободная задача без другого родителя.');
                }
                if (!$detach) {
                    $seen = [$child=>true];
                    for ($at = $parent; $at; $at = (int)$DB->get_field('local_ustar_task_meta','parentid',['taskid'=>$at])) {
                        if (isset($seen[$at])) { throw new input_error('Циклическая связь задач.'); }
                        $seen[$at] = true;
                    }
                    if ($tasks[$parent]->dueat && (!$tasks[$child]->dueat || $tasks[$child]->dueat > $tasks[$parent]->dueat)) {
                        throw new input_error('Укажите для подзадачи срок в пределах родительской задачи.');
                    }
                }
                $DB->set_field('local_ustar_task_meta','parentid',$detach ? 0 : $parent,['taskid'=>$child]);
                foreach ($tasks as $id=>$row) {
                    $DB->update_record('local_ustar_learning_tasks',(object)['id'=>$id,
                        'version'=>$row->version+1,'timemodified'=>time()]);
                    self::event($id,$actor,$detach ? 'task_detached' : 'task_linked',['parent'=>$parent,'child'=>$child]);
                }
                $tx->allow_commit();
            } catch (\Throwable $e) { $tx->rollback($e); }
        } finally {
            if (isset($second)) { $second->release(); }
            if (isset($first)) { $first->release(); }
            $graph->release();
        }
    }

    public static function can_edit(\stdClass $task, int $actorid): bool {
        return (int)$task->assignerid === $actorid && (self::is_peer_task((int)$task->id)
            ? self::can_create($actorid) : learning_tasks::can_assign($actorid, (int)$task->assigneeid));
    }

    public static function edit_checklist_item(int $taskid, int $actorid, int $expected, string $key, array $input,
            array $uploads, array $removeids): void {
        self::change_checklist($taskid, $actorid, $expected, $key, $input, $uploads, $removeids);
    }

    public static function add_checklist(int $taskid, int $actorid, int $expected, array $input, array $uploads): void {
        self::change_checklist($taskid, $actorid, $expected, null, $input, $uploads, []);
    }

    private static function change_checklist(int $taskid, int $actorid, int $expected, ?string $key, array $input,
            array $uploads, array $removeids): void {
        global $DB;
        self::actor($actorid);
        $projectid = (int)(self::meta($taskid)->projectid ?? 0);
        $projectlock = $projectid ? self::lock('workplace-project:' . $projectid) : null;
        $lock = null;
        try {
            $lock = self::lock('learning-task:' . $taskid);
            $tx = $DB->start_delegated_transaction();
            $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid], '*', MUST_EXIST);
            if (!self::can_view_record($task, $actorid) || !self::can_edit($task, $actorid)) {
                self::deny();
            }
            $meta = self::active_checklist_task($task);
            if ((int)$task->version !== $expected || (int)$meta->projectid !== $projectid) {
                self::conflict();
            }
            $fields = self::fields($meta);
            if ($key === null) {
                if ($fields || empty($input['checklistitems'])) {
                    throw new input_error('Добавьте пункты в задачу без готового чек-листа.');
                }
                $fields = inline_checklist::definition($input['checklistitems'], $input['checklistdepths'],
                    $input['checklistdetails'] ?? [], $meta->timezone);
                inline_checklist::validate_uploads($fields, $uploads);
                $added = inline_checklist::users($fields);
                $event = 'checklist_added';
                $log = ['items' => count($fields)];
            } else {
                $index = self::checklist_index($fields, $key);
                $settings = inline_checklist::settings($input, $meta->timezone);
                $previous = $fields[$index];
                $fields[$index] = array_replace($previous, $settings);
                if ($fields[$index] === $previous && !$uploads && !$removeids) {
                    $tx->allow_commit();
                    return;
                }
                $added = array_diff(inline_checklist::users([$fields[$index]]), inline_checklist::users([$previous]));
                $event = 'checklist_item_updated';
                $log = $settings + ['field' => $key, 'filesadded' => count($uploads), 'filesremoved' => count($removeids)];
            }
            task_people::validate_checklist($actorid, $added, !empty($meta->peerassignment));
            if ($added) {
                projects::assert_assignment($projectid, $actorid, array_values($added));
            }
            if ($key === null) {
                foreach ($uploads as $index => $files) {
                    task_files::store($taskid, task_files::CHECKLIST, $files, fieldkey: $fields[$index]['key']);
                }
            } else {
                task_files::edit_checklist_files($taskid, $key, $uploads, $removeids);
            }
            $DB->set_field('local_ustar_task_meta', 'checklistjson', self::json($fields), ['id' => $meta->id]);
            task_people::sync_checklist($taskid, (int)$task->assigneeid, (int)$task->assignerid, $task->title,
                inline_checklist::users($fields));
            $DB->update_record('local_ustar_learning_tasks', (object)['id' => $taskid, 'version' => $expected + 1,
                'timemodified' => time()]);
            self::event($taskid, $actorid, $event, $log);
            $tx->allow_commit();
        } finally {
            $lock?->release();
            $projectlock?->release();
        }
    }

    /** A checklist-only participant may update their item but cannot submit a whole task report. */
    public static function set_checklist_progress(int $taskid, int $actorid, int $expected, string $key, bool $checked): array {
        global $DB;
        self::actor($actorid);
        $lock = self::lock('learning-task:' . $taskid);
        try {
            $tx = $DB->start_delegated_transaction();
            $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid], '*', MUST_EXIST);
            if (!self::can_view_record($task, $actorid)) {
                self::deny();
            }
            $meta = self::active_checklist_task($task);
            $fields = self::fields($meta);
            $index = self::checklist_index($fields, $key);
            if ((int)($fields[$index]['assigneeid'] ?? 0) !== $actorid) {
                self::deny();
            }
            if ((int)$task->version !== $expected) {
                self::conflict();
            }
            $draft = self::latest_report($taskid);
            $answers = json_decode($draft->answersjson ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            if (!empty($answers[$key]) !== $checked) {
                $answers[$key] = (int)$checked;
                self::store_draft($task, $actorid, $answers, $draft->commenttext ?? '', (int)($draft->taskversion ?? 0), []);
                self::event($taskid, $actorid, 'checklist_item_progress', ['field' => $key, 'checked' => $checked]);
            }
            $tx->allow_commit();
            return ['version' => (int)$task->version, 'checked' => $checked,
                'completed' => count(array_filter($answers)), 'total' => count($fields),
                'late' => !$checked && !empty($fields[$index]['dueat']) && (int)$fields[$index]['dueat'] < time()];
        } finally {
            $lock->release();
        }
    }

    /** A named item executor can edit only that item's evidence in a new draft snapshot. */
    public static function save_item_photos(int $taskid, int $actorid, int $expected, string $key,
            array $uploads, array $exclude): void {
        global $DB;
        self::actor($actorid);
        $lock = self::lock('learning-task:' . $taskid);
        try {
            $tx = $DB->start_delegated_transaction();
            try {
                $task = $DB->get_record('local_ustar_learning_tasks', ['id' => $taskid], '*', MUST_EXIST);
                if (!self::can_view_record($task, $actorid)) { self::deny(); }
                $meta = self::active_checklist_task($task);
                $fields = self::fields($meta);
                $index = self::checklist_index($fields, $key);
                if ((int)($fields[$index]['assigneeid'] ?? 0) !== $actorid) { self::deny(); }
                if ((int)$task->version !== $expected) { self::conflict(); }
                if (!$uploads && !$exclude) { $tx->allow_commit(); return; }
                self::validate_photos($uploads);
                $draft = self::latest_report($taskid);
                $previous = (int)($draft->taskversion ?? 0);
                $current = task_files::item_result_files($taskid, $previous, $key);
                $ids = array_map(static fn($file): int => (int)$file->get_id(), $current);
                $exclude = array_values(array_unique(array_map('intval', $exclude)));
                if (array_diff($exclude, $ids)) { self::conflict(); }
                $names = array_column($uploads, 'filename');
                if (count($names) !== count(array_unique($names))) {
                    throw new input_error('Выберите фотографии с разными именами.');
                }
                foreach ($current as $file) {
                    if (!in_array((int)$file->get_id(), $exclude, true)) { $names[] = $file->get_filename(); }
                }
                $count = count(array_unique($names));
                if ($count > 5 || count(task_files::item_result_files($taskid, $previous)) - count($current) + $count > 50) {
                    throw new input_error('До пяти фото результата на пункт и до 50 на версию чек-листа.');
                }
                $answers = json_decode($draft->answersjson ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                self::store_draft($task, $actorid, $answers, $draft->commenttext ?? '', $previous, [], [],
                    $key, $uploads, $exclude);
                self::event($taskid, $actorid, 'checklist_item_photo_saved', ['field' => $key,
                    'reportversion' => (int)$task->version, 'filesadded' => count($uploads), 'filesexcluded' => count($exclude)]);
                $tx->allow_commit();
            } catch (\Throwable $e) { $tx->rollback($e); }
        } finally { $lock->release(); }
    }

    private static function active_checklist_task(\stdClass $task): \stdClass {
        $meta = self::meta((int)$task->id);
        if (!$meta || $meta->kind !== 'task' || $task->privacy !== learning_tasks::PRIVACY_ASSIGNED || $task->archivedat
                || !in_array($task->status, ['assigned', 'in_progress'], true)) {
            self::deny();
        }
        return $meta;
    }

    private static function checklist_index(array $fields, string $key): int {
        $index = array_search($key, array_column($fields, 'key'), true);
        if ($index === false || !preg_match(inline_checklist::KEY_PATTERN, $key)) {
            throw new input_error('Пункт чек-листа больше не доступен.');
        }
        return $index;
    }

    /** Hooks also protect legacy entrypoints; a modern task cannot bypass the report contract. */
    public static function before_transition(\stdClass $task, int $actorid, string $action, string $comment): void {
        global $DB;
        $meta = self::meta((int)$task->id);
        if (!$meta) { return; }
        self::actor($actorid);
        if ($action === 'submit') {
            if (!task_people::can_execute($task, $actorid) || $meta->kind === 'retraining' || !isset(self::$submissions[$task->id])) {
                throw new input_error('Отправьте результат через форму отчёта задачи.');
            }
            $raw = self::$submissions[$task->id];
            $draft = self::latest_report((int)$task->id);
            $draftversion = $draft ? (int)$draft->taskversion : 0;
            $exclude = $raw['exclude'];
            $hasphoto = self::report_photos($task, $actorid, $draft, $raw['uploads'], $exclude);
            if ($meta->requirephoto && !$hasphoto) { throw new input_error('Приложите фото результата.'); }
            $fields = self::fields($meta);
            $answers = policy::answers($fields, inline_checklist::report_answers($fields, $raw['answers'],
                json_decode($draft->answersjson ?? '{}', true, 512, JSON_THROW_ON_ERROR)), $hasphoto, true);
            if (!$answers && trim($raw['comment']) === '') { throw new input_error('Заполните отчёт о выполнении.'); }
            self::$submissions[$task->id] = ['answers' => $answers, 'comment' => $raw['comment'], 'draftversion' => $draftversion, 'exclude' => $exclude];
            if ($DB->record_exists_sql("SELECT 1 FROM {local_ustar_task_meta} m JOIN {local_ustar_learning_tasks} t ON t.id=m.taskid
                    WHERE m.parentid=:parent AND t.archivedat = 0 AND t.status NOT IN ('completed','cancelled')", ['parent' => $task->id])) {
                throw new input_error('Сначала завершите или отмените связанные поручения.');
            }
        }
        if (in_array($action, ['approve', 'return'], true) && !self::can_review_record($task, $actorid)) { self::deny(); }
        if ($action === 'cancel' && !self::can_edit($task, $actorid)) { self::deny(); }
    }

    public static function after_transition(\stdClass $task, string $action, int $actorid): void {
        global $DB;
        $m = self::meta((int)$task->id);
        if (!$m) { return; }
        if ($action === 'submit') {
            $data = self::$submissions[$task->id];
            self::copy_draft_photos((int)$task->id, (int)$data['draftversion'], (int)$task->version, $data['exclude']);
            task_files::copy_item_results((int)$task->id, (int)$data['draftversion'], (int)$task->version);
            $DB->insert_record('local_ustar_task_reports', (object)['taskid' => $task->id, 'taskversion' => $task->version,
                'status' => 'final', 'answersjson' => self::json($data['answers']), 'commenttext' => $data['comment'],
                'actorid' => $actorid, 'submittedat' => time(), 'timecreated' => time()]);
            $m->submittedat = time();
            $m->reviewdueat = calendar::add_minutes($m->submittedat, (int)json_decode($m->policyjson, true)['reviewminutes'],
                json_decode($m->policyjson, true));
        } else if ($action === 'approve') { $m->reviewedat = time(); $m->reviewdueat = 0; }
        else if (in_array($action, ['return', 'cancel'], true)) { $m->reviewdueat = 0; }
        if ($action === 'cancel' && $m->kind === 'retraining') {
            // Cancellation is a canonical retraining event; its history is preserved.
            forced_retraining::cancel((int)$task->assignerid, (int)$task->assigneeid, (int)$task->relatedid,
                'Отмена связанной задачи');
        }
        $DB->update_record('local_ustar_task_meta', $m);
        if ($task->status === 'completed' && $m->kind !== 'retraining'
                && empty($m->peerassignment) && (int)$task->assignerid !== (int)$task->assigneeid) {
            \local_ustar\reward_control::grant((int)$task->assigneeid,$m->kind,(string)$task->id,
                (int)$task->completedat,'work-task:'.$task->id,'task','Принята задача: '.$task->title);
        }
    }

    public static function report(int $taskid, int $actorid, int $expected, array $answers, string $comment,
            bool $final, array $uploads = [], array $exclude = []): void {
        global $DB;
        self::actor($actorid);
        if ($final) {
            self::$submissions[$taskid] = ['answers' => $answers, 'comment' => trim(clean_param($comment, PARAM_TEXT)), 'uploads' => $uploads, 'exclude' => $exclude];
            try { learning_tasks::transition($taskid, $actorid, 'submit', $expected, $comment, $uploads); }
            finally { unset(self::$submissions[$taskid]); }
            return;
        }
        $lock = self::lock('learning-task:' . $taskid);
        try {
            $tx = $DB->start_delegated_transaction();
            $task = $DB->get_record_sql('SELECT * FROM {local_ustar_learning_tasks} WHERE id=:id FOR UPDATE', ['id' => $taskid], MUST_EXIST);
            $meta = self::meta($taskid);
            if (!$meta || !empty($task->archivedat) || !task_people::can_execute($task, $actorid) || $meta->kind === 'retraining'
                    || !in_array($task->status, ['assigned', 'in_progress'], true)) { self::deny(); }
            if ((int)$task->version !== $expected) { self::conflict(); }
            $draft = self::latest_report($taskid);
            $draftversion = $draft ? (int)$draft->taskversion : 0;
            $hasphoto = self::report_photos($task, $actorid, $draft, $uploads, $exclude);
            $fields = self::fields($meta);
            $answers = policy::answers($fields, inline_checklist::report_answers($fields, $answers,
                json_decode($draft->answersjson ?? '{}', true, 512, JSON_THROW_ON_ERROR)), $hasphoto, false);
            $comment = trim(clean_param($comment, PARAM_TEXT));
            self::store_draft($task, $actorid, $answers, $comment, $draftversion, $uploads, $exclude);
            self::event($taskid, $actorid, 'report_draft_saved', ['reportversion' => $task->version]);
            $tx->allow_commit();
        } finally { unset(self::$submissions[$taskid]); $lock->release(); }
    }

    private static function latest_report(int $taskid): ?\stdClass {
        global $DB;
        $records = $DB->get_records('local_ustar_task_reports', ['taskid' => $taskid], 'taskversion DESC', '*', 0, 1);
        return reset($records) ?: null;
    }

    private static function store_draft(\stdClass $task, int $actorid, array $answers, string $comment, int $previous,
            array $uploads, array $exclude = [], string $itemkey = '', array $itemuploads = [], array $itemexclude = []): void {
        global $DB;
        $taskid = (int)$task->id;
        $task->version++;
        $task->timemodified = time();
        task_files::store($taskid, task_files::RESULT, $uploads, (int)$task->version);
        self::copy_draft_photos($taskid, $previous, (int)$task->version, $exclude);
        if ($itemkey !== '') { task_files::store($taskid, task_files::ITEM_RESULT, $itemuploads, (int)$task->version, $itemkey); }
        task_files::copy_item_results($taskid, $previous, (int)$task->version, $itemkey, $itemexclude);
        $DB->update_record('local_ustar_learning_tasks', $task);
        $DB->insert_record('local_ustar_task_reports', (object)['taskid' => $taskid, 'taskversion' => $task->version,
            'status' => 'draft', 'answersjson' => self::json($answers), 'commenttext' => $comment,
            'actorid' => $actorid, 'submittedat' => 0, 'timecreated' => time()]);
    }

    public static function validate_photos(array $uploads): bool {
        if (count($uploads) > 5) { throw new input_error('До пяти фотографий в одной отправке.'); }
        foreach ($uploads as $file) {
            if (empty($file['tmp']) || (int)$file['size'] > min(8 * 1024 * 1024, task_files::max_file_bytes())) {
                throw new input_error('Размер фотографии превышает лимит.');
            }
            $image = @getimagesize($file['tmp']);
            $extensions = ['image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp']];
            if (!$image || !isset($extensions[$image['mime']])
                    || !in_array(strtolower(pathinfo($file['filename'] ?? '', PATHINFO_EXTENSION)), $extensions[$image['mime']], true)
                    || $image[0] * $image[1] > 40000000) {
                throw new input_error('Фотоотчёт принимает только настоящие JPG, PNG и WebP.');
            }
        }
        return count($uploads) > 0;
    }

    private static function report_files(int $id, int $version): array {
        return get_file_storage()->get_directory_files(\context_system::instance()->id, 'local_ustar',
            task_files::RESULT, $id, '/v' . $version . '/', false, false);
    }

    /** Resolve selections under the task lock. Never delete earlier report files. */
    private static function report_photos(\stdClass $task, int $actorid, ?\stdClass $draft, array $uploads, array $exclude): bool {
        $hasphoto = self::validate_photos($uploads);
        $names = array_column($uploads, 'filename');
        if (count(array_unique($names)) !== count($names)) {
            throw new input_error('Выберите фотографии с разными именами.');
        }
        if ($exclude && $draft && $draft->status !== 'final' && (int)$task->assigneeid !== $actorid) {
            self::deny();
        }
        $pending = array_fill_keys($exclude, true);
        foreach ($draft ? self::report_files((int)$task->id, (int)$draft->taskversion) : [] as $file) {
            $id = (int)$file->get_id();
            if (isset($pending[$id])) {
                unset($pending[$id]);
                continue;
            }
            $names[] = $file->get_filename();
            $hasphoto = $hasphoto || in_array($file->get_mimetype(), ['image/jpeg', 'image/png', 'image/webp'], true);
        }
        if ($pending) { self::conflict(); }
        if (count(array_unique($names)) > 5) {
            throw new input_error('В новой версии отчёта допускается до пяти фотографий.');
        }
        return $hasphoto;
    }

    private static function copy_draft_photos(int $id, int $from, int $to, array $exclude = []): void {
        if (!$from || $from === $to) { return; }
        $fs = get_file_storage(); $contextid = \context_system::instance()->id;
        foreach (self::report_files($id, $from) as $file) {
            if (in_array((int)$file->get_id(), $exclude, true)) { continue; }
            if ($fs->get_file($contextid, 'local_ustar', task_files::RESULT, $id, '/v' . $to . '/', $file->get_filename())) { continue; }
            $fs->create_file_from_storedfile(['contextid' => $contextid, 'component' => 'local_ustar',
                'filearea' => task_files::RESULT, 'itemid' => $id, 'filepath' => '/v' . $to . '/',
                'filename' => $file->get_filename()], $file);
        }
    }

    public static function series(int $actorid): array {
        global $DB;
        if (!self::can_manage($actorid)) { return []; }
        return array_values($DB->get_records('local_ustar_task_series', ['assignerid' => $actorid], 'id DESC', '*', 0, 100));
    }

    public static function set_series(int $id, int $actorid, int $expected, string $status): void {
        global $DB;
        self::actor($actorid);
        if (!in_array($status, ['active', 'paused', 'cancelled'], true)) { throw new input_error('Неизвестный статус серии.'); }
        $lock = self::lock('task-series:' . $id);
        try {
            $tx = $DB->start_delegated_transaction();
            $s = $DB->get_record('local_ustar_task_series', ['id' => $id], '*', MUST_EXIST);
            if ((int)$s->assignerid !== $actorid || !learning_tasks::can_assign($actorid, (int)$s->assigneeid)) { self::deny(); }
            if ((int)$s->revision !== $expected || in_array($s->status, ['cancelled', 'finished'], true)) { self::conflict(); }
            $s->status = $status; $s->revision++; $s->timemodified = time();
            // Resume starts today; no surprise catch-up assignments for missed paused days.
            if ($status === 'active') { $s->nextdate = max($s->nextdate, calendar::date(time(), $s->timezone)); }
            $DB->update_record('local_ustar_task_series', $s);
            $tx->allow_commit();
        } finally { $lock->release(); }
    }

    public static function event(int $taskid, int $actorid, string $type, array $data): void {
        global $DB;
        $DB->insert_record('local_ustar_learning_task_events', (object)['taskid' => $taskid,
            'eventtype' => $type, 'actorid' => $actorid, 'datajson' => self::json($data), 'timecreated' => time()]);
    }

    public static function json(array $value): string { return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
    public static function lock(string $key): \core\lock\lock { $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock($key, 10);
        if (!$lock) { throw new \moodle_exception('worktaskbusy', 'local_ustar'); } return $lock; }
    private static function title(string $title): string { $title = trim(clean_param($title, PARAM_TEXT));
        if (!$title || \core_text::strlen($title) > 255) { throw new input_error('Название: 1–255 символов.'); } return $title; }
    private static function weight(int $weight): void { if ($weight < 0 || $weight > 10000) { throw new input_error('Баллы: от 0 до 10000.'); } }
    public static function deny(): void { throw new \required_capability_exception(\context_system::instance(), 'local/ustar:viewteam', 'nopermissions', ''); }
    private static function conflict(): void { throw new \moodle_exception('worktaskchanged', 'local_ustar'); }
}
