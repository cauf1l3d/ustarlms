<?php
namespace local_ustar;
defined('MOODLE_INTERNAL') || die();
final class analytics {
    public static function qualification_summary(int $limit=500): array {
        global $DB;
        $st=structure::get(structure::NAME_STRUCTURE); $pm=people::position_map($st); $skillmap=[];
        foreach($st['skills']??[] as $sk)$skillmap[(string)$sk['id']]=$sk;
        // Editable structure matrix is a draft. Count only explicit, published
        // nonempty position standards. Load once for the complete page.
        $codes=[];foreach($pm as $pid=>$position)$codes[standard_model::position_code((string)$pid)]=(string)$pid;
        $published=[];
        $versions=$DB->get_records_sql(
            'SELECT v.id,s.code,v.requirementsjson FROM {local_ustar_standards} s
               JOIN {local_ustar_standard_ver} v ON v.id=s.activeversionid
              WHERE s.status=:standardstatus AND v.status=:versionstatus AND v.effectivedate<=:now',
            ['standardstatus'=>standard_model::STATUS_PUBLISHED,
                'versionstatus'=>standard_model::STATUS_PUBLISHED,'now'=>time()]);
        foreach($versions as $version){
            if(!isset($codes[(string)$version->code]))continue;
            $requirements=json_decode((string)$version->requirementsjson,true);
            if(is_array($requirements)&&$requirements)$published[$codes[(string)$version->code]]=[
                'versionid'=>(int)$version->id,'requirements'=>$requirements];
        }
        $limit=max(1,$limit);
        $users=$DB->get_records_select('user','deleted=0 AND suspended=0 AND id>1', [], 'id ASC', 'id,firstname,lastname',0,$limit+1);
        $incomplete=count($users)>$limit;
        if ($incomplete) {array_pop($users);}
        $positionversions=[];
        foreach($published as $pid=>$standard)$positionversions[(string)$pid]=(int)$standard['versionid'];
        $assessedlevels=skill_assessment::current_for_users(array_keys($users),$positionversions);
        $qualified=0;$withgaps=0;$unassigned=0;$unconfigured=0;$unverified=0;$expired=0;$total=0;$gaps=[];
        foreach($users as $u){
            if(!accounts::participates((int)$u->id))continue; $total++; $pid=people::position_id((int)$u->id);
            if($pid===''||!isset($pm[$pid])){$unassigned++;continue;}
            $requirements=$published[$pid]['requirements']??[];
            if (!$requirements) {$unconfigured++;continue;}
            $ok=true;$configured=true;$unknown=false;$usergaps=[];
            foreach($requirements as $requirement){
                if(!is_array($requirement)||empty($requirement['required'])
                        ||(string)($requirement['sourcekind']??'')!=='ustar_skill'
                        ||!isset($skillmap[(string)($requirement['sourceid']??'')])){
                    $configured=false;break;
                }
                $skillid=(string)$requirement['sourceid'];
                $target=(int)($requirement['targetlevel']??0);
                if($target<1||$target>5){$configured=false;break;}
                // Course/activity completion cannot demonstrate a human skill level.
                // Until a separately reviewed and revocable level fact exists, the
                // person's qualification is unknown, not a passed standard or gap.
                $level=$assessedlevels[(int)$u->id.':'.$pid.':'.$skillid.':'
                    .(int)$published[$pid]['versionid']]??null;
                if($level===null){$unknown=true;continue;}
                if($level<$target){$ok=false;$usergaps[$skillid]=true;}
            }
            if(!$configured){$unconfigured++;continue;}
            if($unknown){$unverified++;continue;}
            foreach(array_keys($usergaps) as $skillid)$gaps[$skillid]=($gaps[$skillid]??0)+1;
            if($ok)$qualified++; else $withgaps++;
        }
        arsort($gaps);$top=[];foreach(array_slice($gaps,0,8,true) as $sid=>$count)$top[]=['name'=>(string)($skillmap[$sid]['name']??$sid),'count'=>(int)$count];
        return ['total'=>$total,'qualified'=>$qualified,'withgaps'=>$withgaps,'unassigned'=>$unassigned,
            'unconfigured'=>$unconfigured,'unverified'=>$unverified,
            'unknown'=>$unassigned+$unconfigured+$unverified,
            'assessable'=>$qualified+$withgaps,'expired'=>$expired,
            // The full employee denominator prevents unknown standards from
            // silently inflating the qualification percentage.
            'coverage'=>$total?round($qualified/$total*100):0,
            'incomplete'=>$incomplete,'topgaps'=>$top,'hastopgaps'=>!empty($top)];
    }

    /** Read-only executive breakdown. Same population and published standards as the overview. */
    public static function breakdown(): array {
        global $DB, $USER;
        $context = \context_system::instance();
        require_capability('local/ustar:executive', $context);
        require_capability('local/ustar:use', $context);
        if (view_as::active() || !employment::is_active((int)$USER->id)) {
            return [];
        }
        $structure = structure::get(structure::NAME_STRUCTURE);
        $departments = people::department_map($structure);
        $positions = people::position_map($structure);
        $selected = optional_param('division', '', PARAM_RAW_TRIMMED);
        $mode = optional_param('detail', 'people', PARAM_ALPHA);
        $modes = ['people'=>'Сотрудники', 'route'=>'Маршрутные точки', 'skills'=>'Навыки',
            'quiz'=>'Тесты Moodle', 'scorm'=>'SCORM'];
        if (feed_forms::admin()) {
            $modes += ['forms'=>'Формы ленты', 'library'=>'Тесты библиотеки'];
        }
        if (!isset($modes[$mode])) {
            $mode = 'people';
        }
        $choices = [''=>'Все подразделения', 'none'=>'Без подразделения'];
        foreach ($departments as $key=>$department) {
            $choices['d'.$key] = $department['name'];
        }
        $staff = [];
        foreach (organization_directory::users(true) as $id=>$person) {
            $key = isset($departments[$person->departmentid]) ? 'd'.$person->departmentid : 'none';
            if ($selected === '' || $selected === $key) {
                $staff[$id] = [$choices[$key], fullname($person), $positions[$person->positionid]['name'] ?? '—',
                    $person->positionid];
            }
        }
        $rows = [];
        $head = ['Подразделение', 'Сотрудник', 'Должность'];
        $counts = [];
        $push = static function($id, $cells, $status) use (&$rows, &$counts, $staff) {
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $rows[] = array_merge(array_slice($staff[$id], 0, 3), $cells, [$status]);
        };
        if ($mode === 'people' || $mode === 'route') {
            $head = array_merge($head, $mode === 'people' ? ['Текущая точка','Пройдено'] : ['Точка','Дата прохождения']);
            foreach ($staff as $id=>$person) {
                $snapshot = route_model::read_only_snapshot((string)$person[3], (int)$id);
                $points = $snapshot['points'];
                if ($mode === 'people') {
                    $push($id, [strip_tags($snapshot['currentpoint']['title'] ?? '—'),
                        $snapshot['donepoints'].' / '.count($points)],
                        !$points ? 'Нет точек' : ($snapshot['currentpoint'] ? 'В работе' : 'Завершён'));
                } else {
                    foreach ($points as $point) {
                        $push($id, [strip_tags($point['title']), $point['completedat'] ? userdate($point['completedat']) : '—'],
                            ['done'=>'Пройдена','current'=>'Текущая','locked'=>'Закрыта'][$point['status']]);
                    }
                }
            }
        } else if ($mode === 'skills') {
            $head = array_merge($head, ['Навык','Цель','Уровень']);
            $skills = array_column($structure['skills'] ?? [], 'name', 'id');
            $codes = $versions = $requirements = [];
            foreach ($positions as $pid=>$position) {
                $codes[standard_model::position_code((string)$pid)] = $pid;
            }
            $standards = $DB->get_records_sql('SELECT v.id,s.code,v.requirementsjson FROM {local_ustar_standards} s
                JOIN {local_ustar_standard_ver} v ON v.id=s.activeversionid
                WHERE s.status=? AND v.status=? AND v.effectivedate<=?',
                [standard_model::STATUS_PUBLISHED,standard_model::STATUS_PUBLISHED,time()]);
            foreach ($standards as $version) {
                if (!isset($codes[$version->code])) continue;
                $pid = $codes[$version->code];
                $versions[$pid] = (int)$version->id;
                $requirements[$pid] = json_decode($version->requirementsjson,true) ?: [];
            }
            $levels = skill_assessment::current_for_users(array_keys($staff), $versions);
            foreach ($staff as $id=>$person) {
                $pid = $person[3];
                $assigned = false;
                foreach ($requirements[$pid] ?? [] as $req) {
                    if (($req['sourcekind'] ?? '') !== 'ustar_skill') continue;
                    $assigned = true;
                    $sid = $req['sourceid'];
                    $target = (int)($req['targetlevel'] ?? 0);
                    $level = $levels[implode(':',[$id,$pid,$sid,$versions[$pid]])] ?? null;
                    $push($id, [($skills[$sid] ?? $sid).(empty($req['required']) ? ' · дополнительно' : ''),
                        $target ?: '—', $level ?? '—'], $level === null || !$target ? 'Нет оценки' :
                        ($level >= $target ? 'Достигнут' : 'Ниже цели'));
                }
                if (!$assigned) $push($id,['—','—','—'],'Нет назначений');
            }
        } else {
            $head = array_merge($head, ['Название','Попытка','Вопрос','Ответ','Дата']);
            if ($staff) self::answer_rows($mode, array_keys($staff), $push);
        }
        $head[] = 'Статус';
        if (optional_param('exportdetail', false, PARAM_BOOL)) {
            require_sesskey();
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="ustar-'.$mode.'.csv"');
            header('Cache-Control: no-store');
            $out = fopen('php://output', 'w');
            fwrite($out, chr(239).chr(187).chr(191));
            fputcsv($out,$head,';','"','');
            foreach ($rows as $row) {
                fputcsv($out,array_map(static fn($v)=>preg_match('/^[[:space:]]*[=+@-]/u',(string)$v) ? "'".$v : $v,
                    $row),';','"','');
            }
            fclose($out);
            exit;
        }
        $params = ['division'=>$selected,'detail'=>$mode];
        $url = static fn($extra)=>(new \moodle_url('/local/ustar/executive.php',$extra+$params))->out(false).'#breakdown';
        $offset = max(0, optional_param('startrow',0,PARAM_INT));
        $data = ['total'=>count($rows),'employees'=>count($staff),'headers'=>array_values($head),
            'rows'=>array_map(static fn($cells)=>['cells'=>$cells],array_slice($rows,$offset,40)),
            'download'=>$url(['exportdetail'=>1,'sesskey'=>sesskey()]),
            'previous'=>$offset ? $url(['startrow'=>max(0,$offset-40)]) : '',
            'next'=>$offset+40<count($rows) ? $url(['startrow'=>$offset+40]) : ''];
        foreach ($choices as $key=>$name) $data['divisions'][] = ['key'=>$key,'name'=>$name,'selected'=>$selected===$key];
        foreach ($modes as $key=>$name) $data['modes'][] = ['key'=>$key,'name'=>$name,'selected'=>$mode===$key];
        $colors = ['#19776e','#d79132','#5578c0','#a56388','#829794','#7156ad'];
        $start = 0;
        $parts = [];
        arsort($counts);
        foreach ($counts as $label=>$count) {
            $color = $colors[count($parts)%count($colors)];
            $end = $start + 100*$count/count($rows);
            $parts[] = $color.' '.$start.'% '.$end.'%';
            $data['legend'][] = ['color'=>$color,'label'=>$label,'count'=>$count,'percent'=>round($end-$start,1)];
            $start = $end;
        }
        $data['gradient'] = $parts ? implode(',', $parts) : '#cdd5d8,#cdd5d8';
        return $data;
    }

    private static function answer_rows(string $mode, array $ids, callable $push): void {
        global $DB;
        [$in,$args] = $DB->get_in_or_equal($ids);
        if ($mode === 'forms' || $mode === 'library') {
            if (!feed_forms::admin()) return;
            $forms = $mode === 'forms';
            $sql = $forms ? "SELECT r.id,r.userid,f.title,f.questions,r.answers,r.submitted
                FROM {local_ustar_form_users} r JOIN {local_ustar_forms} f ON f.id=r.formid
                WHERE r.submitted>0 AND r.userid $in ORDER BY r.submitted DESC,r.id" :
                "SELECT r.id,r.userid,f.title,r.questionsjson AS questions,r.answersjson AS answers,r.submittedat AS submitted
                FROM {local_ustar_library_attempt} r JOIN {local_ustar_library_assessment} f ON f.id=r.assessmentid
                WHERE r.status='submitted' AND r.userid $in ORDER BY r.submittedat DESC,r.id";
            foreach ($DB->get_records_sql($sql,$args) as $r) {
                $answers = json_decode($r->answers,true);
                foreach (json_decode($r->questions,true) ?: [] as $i=>$q) {
                    $value = $answers[$forms ? $i : 'q'.$i] ?? null;
                    $answer = $forms ? $value : ($q['options'][$value] ?? null);
                    $status = $forms ? 'Получен' : ($value === $q['correct'] ? 'Верно' : 'Ошибка');
                    $push($r->userid,[$r->title,$r->id,$q['label'] ?? $q['text'],$answer,userdate($r->submitted)],
                        $answer === null || $answer === '' ? 'Нет ответа' : $status);
                }
            }
            return;
        }
        // Per-module report rights. Restrict group-limited contexts to viewers with all-groups access.
        $allowed = [];
        $check = static function($instance) use (&$allowed,$mode) {
            if (!isset($allowed[$instance])) {
                $cm = get_coursemodule_from_instance($mode,$instance);
                if (!$cm) return false;
                $context = \context_module::instance($cm->id);
                $allowed[$instance] = has_capability('mod/'.$mode.':viewreports',$context)
                    && has_capability('moodle/site:accessallgroups',$context);
            }
            return $allowed[$instance];
        };
        if ($mode === 'quiz') {
            $sql = "SELECT q.id,a.userid,a.quiz,m.name,a.attempt,q.questionsummary,q.responsesummary,a.timefinish,
                    (SELECT s.state FROM {question_attempt_steps} s WHERE s.questionattemptid=q.id
                     AND s.sequencenumber=(SELECT MAX(t.sequencenumber) FROM {question_attempt_steps} t
                        WHERE t.questionattemptid=q.id)) AS finalstate
                FROM {quiz_attempts} a JOIN {quiz} m ON m.id=a.quiz
                JOIN {question_attempts} q ON q.questionusageid=a.uniqueid
                WHERE a.preview=0 AND a.state='finished' AND a.userid $in AND q.maxmark>0
                ORDER BY a.timefinish DESC,a.id,q.slot";
            foreach ($DB->get_records_sql($sql,$args) as $r) {
                if (!$check($r->quiz)) continue;
                $status = ['gradedright'=>'Верно','gradedwrong'=>'Ошибка','gradedpartial'=>'Частично',
                    'mangrright'=>'Верно','mangrwrong'=>'Ошибка','mangrpartial'=>'Частично',
                    'gaveup'=>'Нет ответа'][$r->finalstate] ?? 'Без итога';
                $push($r->userid,[$r->name,$r->attempt,$r->questionsummary,$r->responsesummary,userdate($r->timefinish)],$status);
            }
            return;
        }
        $sql = "SELECT v.id,a.userid,a.scormid,m.name,a.attempt,v.attemptid,v.scoid,e.element,v.value,v.timemodified
            FROM {scorm_scoes_value} v JOIN {scorm_attempt} a ON a.id=v.attemptid
            JOIN {scorm} m ON m.id=a.scormid JOIN {scorm_element} e ON e.id=v.elementid
            WHERE a.userid $in AND e.element LIKE 'cmi.interactions.%'
            ORDER BY v.timemodified DESC,v.id DESC";
        $items = [];
        foreach ($DB->get_records_sql($sql,$args) as $r) {
            if (!$check($r->scormid) || !preg_match('/^cmi\.interactions\.(\d+)\.(id|description|student_response|learner_response|result)$/D',
                    $r->element,$match)) continue;
            $key = $r->attemptid.':'.$r->scoid.':'.$match[1];
            $items[$key]['row'] ??= $r;
            $items[$key][$match[2]] ??= $r->value;
        }
        foreach ($items as $item) {
            $r = $item['row'];
            $answer = $item['learner_response'] ?? $item['student_response'] ?? null;
            if ($answer === null && !isset($item['result'])) continue;
            $status = ['correct'=>'Верно','wrong'=>'Ошибка','incorrect'=>'Ошибка'][$item['result'] ?? ''] ?? 'Без итога';
            $push($r->userid,[$r->name,$r->attempt,$item['description'] ?? $item['id'] ?? '—',
                $answer ?? 'Не передан',userdate($r->timemodified)],$status);
        }
    }
}
