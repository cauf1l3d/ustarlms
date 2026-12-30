<?php
namespace local_ustar\task_workspace;
defined('MOODLE_INTERNAL') || die();

/** Typed restrictions only. Never creates an access scope; caller supplies actor-scoped WHERE. */
final class task_filter_query {
    public const PEOPLE = ['assigner', 'assignee', 'coworker', 'observer'];
    public const STATUS = ['assigned', 'in_progress', 'in_review', 'completed', 'cancelled'];
    public const KIND = ['task', 'checklist', 'retraining'];
    public const COLORS = ['neutral','blue','teal','green','amber','red','violet'];
    public const ROLES = ['all','assignee','coworker','assigner','observer'];
    public const SORT = ['activity','due','created','color'];
    private const FLAGS = ['important','reviewrequired','photo','parent','series','nodue'];
    private const DATES = ['created','changed','due'];

    public static function fields(): array {
        $fields = ['q','id','project','status','kind','color','role','sort'];
        foreach (self::PEOPLE as $field) { $fields[] = $field.'_in'; $fields[] = $field.'_out'; }
        foreach (self::DATES as $field) { $fields[] = $field.'_from'; $fields[] = $field.'_to'; }
        return array_merge($fields, self::FLAGS);
    }

    private static function invalid(string $message): never {
        throw new input_error($message);
    }

    private static function values($input, string $field): array {
        if ($input === '' || $input === null) { return []; }
        if (!is_array($input) || !array_is_list($input) || count($input) > 50) {
            self::invalid('Выберите не более 50 значений: '.$field);
        }
        return $input;
    }

    private static function ids($input, string $field): array {
        $out = [];
        foreach (self::values($input,$field) as $value) {
            if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$value)
                    || (int)$value > 2147483647) {
                self::invalid('Некорректный ID: '.$field);
            }
            $out[] = (int)$value;
        }
        return array_values(array_unique($out));
    }

    private static function choices($input, array $allowed, string $field): array {
        $out = [];
        foreach (self::values($input,$field) as $value) {
            if (!is_string($value) || !in_array($value,$allowed,true)) { self::invalid('Некорректное значение: '.$field); }
            $out[] = $value;
        }
        return array_values(array_unique($out));
    }

    private static function date($date, string $field, \DateTimeZone $zone): string {
        if ($date === '' || $date === null) { return ''; }
        if (!is_string($date) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$date)) { self::invalid('Некорректная дата: '.$field); }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d',$date,$zone);
        if (!$d || $d->format('Y-m-d') !== $date || $date < '1970-01-02' || $date > '2100-12-31') {
            self::invalid('Некорректная дата: '.$field);
        }
        return $date;
    }

    /** GET fields use sf_* names, otherwise one canonical JSON string for pagination/bookmarks. */
    public static function read(array $get, string $timezone, string $legacyquery = ''): array {
        $raw = [];
        if (($get['sf_apply'] ?? null) === '1') {
            foreach (self::fields() as $field) {
                if (array_key_exists('sf_'.$field,$get)) { $raw[$field] = $get['sf_'.$field]; }
            }
            if (isset($get['q'])) { $raw['q'] = $get['q']; }
            foreach (['id','project'] as $field) {
                if (isset($raw[$field]) && is_string($raw[$field])) {
                    $raw[$field] = trim($raw[$field]) === '' ? [] : array_map('trim', explode(',', $raw[$field]));
                }
            }
        } else if (isset($get['sf'])) {
            if (!is_string($get['sf']) || strlen($get['sf']) > 16000) { self::invalid('Фильтр слишком большой.'); }
            try { $raw = json_decode($get['sf'],true,16,JSON_THROW_ON_ERROR); }
            catch (\JsonException $e) { self::invalid('Фильтр не распознан.'); }
            if (!is_array($raw)) { self::invalid('Фильтр не распознан.'); }
        } else {
            $raw['q'] = $legacyquery;
        }
        return self::normalize($raw,$timezone);
    }

    public static function normalize(array $raw, string $timezone): array {
        if (array_diff(array_keys($raw), self::fields())) { self::invalid('Неизвестное поле фильтра.'); }
        $q = $raw['q'] ?? '';
        if (!is_string($q) || \core_text::strlen($q)>200) { self::invalid('Поиск: не более 200 символов.'); }
        $out = ['q'=>trim($q)];
        foreach (['id','project'] as $field) { $out[$field]=self::ids($raw[$field]??[],$field); }
        foreach (self::PEOPLE as $field) {
            foreach (['_in','_out'] as $suffix) { $out[$field.$suffix]=self::ids($raw[$field.$suffix]??[],$field.$suffix); }
            if (array_intersect($out[$field.'_in'],$out[$field.'_out'])) {
                self::invalid('Один сотрудник одновременно включён и исключён: '.$field);
            }
        }
        foreach (['status'=>self::STATUS,'kind'=>self::KIND,'color'=>self::COLORS] as $field=>$allowed) {
            $out[$field]=self::choices($raw[$field]??[],$allowed,$field);
        }
        foreach (['role'=>self::ROLES,'sort'=>self::SORT] as $field=>$allowed) {
            $value=$raw[$field]??$allowed[0];
            if (!is_string($value) || !in_array($value,$allowed,true)) { self::invalid('Некорректное поле: '.$field); }
            $out[$field]=$value;
        }
        foreach (self::FLAGS as $field) {
            $value=$raw[$field]??'';
            if (!in_array($value,['','0','1',0,1],true)) { self::invalid('Некорректное поле: '.$field); }
            $out[$field]=(string)$value;
        }
        $zone=new \DateTimeZone($timezone);
        foreach (self::DATES as $field) {
            foreach (['_from','_to'] as $suffix) { $out[$field.$suffix]=self::date($raw[$field.$suffix]??'',$field.$suffix,$zone); }
            if ($out[$field.'_from']!=='' && $out[$field.'_to']!=='' && $out[$field.'_from']>$out[$field.'_to']) {
                self::invalid('Начальная дата позже конечной: '.$field);
            }
        }
        if ($out['nodue']==='1' && ($out['due_from']!=='' || $out['due_to']!=='')) {
            self::invalid('Нельзя одновременно выбрать «Без срока» и даты срока.');
        }
        return $out+['_timezone'=>$timezone];
    }

    public static function encode(array $query): string {
        return json_encode(array_intersect_key($query,array_flip(self::fields())),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }

    /** Returns only AND-connected predicates, with a reserved sf parameter namespace. */
    public static function compile($db, array $query, int $actorid, int $now): array {
        $parts=[]; $params=[];
        $bind=static function($v) use (&$params): string { $k='sf'.count($params); $params[$k]=$v; return ':'.$k; };
        $in=static function(array $v) use ($bind): string {return '('.implode(',',array_map($bind,$v)).')';};
        if ($query['q']!=='') {
            $like='%'.$db->sql_like_escape($query['q']).'%';
            $text=[$db->sql_like('t.title',$bind($like),false),$db->sql_like('t.description',$bind($like),false)];
            if (preg_match('/^[1-9][0-9]{0,9}$/D',$query['q']) && (int)$query['q']<=2147483647) { $text[]='t.id='.$bind((int)$query['q']); }
            $parts[]='('.implode(' OR ',$text).')';
        }
        foreach (['id'=>'t.id','project'=>'COALESCE(m.projectid,0)','status'=>'t.status',
            'kind'=>"COALESCE(m.kind,'task')",'color'=>"COALESCE(m.labelcolor,'neutral')"] as $field=>$col) {
            if ($query[$field]) { $parts[]=$col.' IN '.$in($query[$field]); }
        }
        foreach (self::PEOPLE as $field) {
            foreach (['_in','_out'] as $op) {
                $values=$query[$field.$op];
                if (!$values) { continue; }
                $neg=$op==='_out';
                if (in_array($field,['assigner','assignee'],true)) {
                    $parts[]='COALESCE(t.'.$field.'id,0)'.($neg?' NOT IN ':' IN ').$in($values);
                } else {
                    $parts[]=($neg?'NOT ':'').'EXISTS (SELECT 1 FROM {local_ustar_task_people} sfp WHERE sfp.taskid=t.id AND sfp.role='.$bind($field).
                        ' AND sfp.userid IN '.$in($values).')';
                }
            }
        }
        if ($query['role']!=='all') {
            $role=$query['role'];
            if (in_array($role,['assigner','assignee'],true)) { $parts[]='t.'.$role.'id='.$bind($actorid); }
            else { $parts[]='EXISTS (SELECT 1 FROM {local_ustar_task_people} sfr WHERE sfr.taskid=t.id AND sfr.role='.$bind($role).' AND sfr.userid='.$bind($actorid).')'; }
        }
        foreach (['important'=>'m.important','reviewrequired'=>'t.requirereview','photo'=>'m.requirephoto',
            'parent'=>'m.parentid','series'=>'m.seriesid'] as $field=>$col) {
            if ($query[$field]!=='') { $parts[]='COALESCE('.$col.',0)'.($query[$field]==='1'?'>0':'=0'); }
        }
        if ($query['nodue']!=='') { $parts[]='COALESCE(t.dueat,0)'.($query['nodue']==='1'?'=0':'>0'); }
        $zone=new \DateTimeZone($query['_timezone']);
        foreach (['created'=>'t.timecreated','changed'=>'t.timemodified','due'=>'t.dueat'] as $field=>$col) {
            if ($query[$field.'_from']!=='' || $query[$field.'_to']!=='') { $parts[]=$col.'>0'; }
            foreach (['_from','_to'] as $suffix) {
                $date=$query[$field.$suffix];
                if ($date==='') { continue; }
                $d=new \DateTimeImmutable($date.' 00:00:00',$zone);
                if ($suffix==='_to') { $d=$d->modify('+1 day'); }
                $parts[]=$col.($suffix==='_to'?' < ':' >= ').$bind($d->getTimestamp());
            }
        }
        return [$parts?' AND ('.implode(' AND ',$parts).')':'',$params];
    }

    public static function order(array $query): string {
        return match($query['sort']) {
            'due'=>'CASE WHEN COALESCE(t.dueat,0)=0 THEN 1 ELSE 0 END, t.dueat ASC, t.id ASC',
            'created'=>'t.timecreated DESC, t.id DESC',
            'color'=>"COALESCE(m.labelcolor,'neutral'), t.timemodified DESC, t.id DESC",
            default=>'t.timemodified DESC, t.id DESC',
        };
    }
}
