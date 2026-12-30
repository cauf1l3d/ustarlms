<?php
namespace local_ustar\task_workspace;
defined('MOODLE_INTERNAL') || die();

/** Private named queries. No roles, grants, actor IDs, visible results or ACL are persisted. */
final class task_filter_presets {
    public const PREFIX='local_ustar_task_filter_';
    public const MAX=12;
    // Moodle user_preferences.value has a bounded length on supported installations.
    public const MAX_BYTES=1200;
    private const QUICK=['all','active','review','late','done'];

    private static function invalid(string $message): never {
        throw new input_error($message);
    }

    private static function valid_id(string $id): bool {
        return preg_match('/^[a-f0-9]{32}$/D',$id)===1;
    }

    private static function name(string $name): string {
        $name=trim(clean_param($name,PARAM_TEXT));
        if ($name==='' || \core_text::strlen($name)>60) { self::invalid('Название фильтра: 1–60 символов.'); }
        return $name;
    }

    public static function find(array $owned,string $id): array {
        if (!self::valid_id($id) || !isset($owned[$id])) { self::invalid('Сохранённый фильтр недоступен.'); }
        return $owned[$id];
    }

    private static function compact_query(array $query,string $timezone): array {
        // Re-normalize before persisting, retaining only the public fields of the typed contract.
        if (array_diff(array_keys($query),array_merge(task_filter_query::fields(),['_timezone']))) {
            self::invalid('Неизвестное поле фильтра.');
        }
        $fields=array_intersect_key($query,array_flip(task_filter_query::fields()));
        $normalized=task_filter_query::normalize($fields,$timezone);
        $defaults=task_filter_query::normalize([],$timezone);
        return array_intersect_key(array_filter($normalized,static fn($value,$key)=>$value!==$defaults[$key],
            ARRAY_FILTER_USE_BOTH),array_flip(task_filter_query::fields()));
    }

    public static function decode(string $value,string $id,string $timezone): array {
        if (!self::valid_id($id) || strlen($value)>self::MAX_BYTES) { self::invalid('Сохранённый фильтр недоступен.'); }
        try { $row=json_decode($value,true,16,JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { self::invalid('Сохранённый фильтр недоступен.'); }
        if (!is_array($row) || array_diff(array_keys($row),['v','id','revision','name','query','quick']) ||
                ($row['v']??null)!==1 || ($row['id']??null)!==$id ||
                !is_int($row['revision']??null) || $row['revision']<1 || !is_string($row['name']??null) ||
                !is_array($row['query']??null) || !in_array($row['quick']??null,self::QUICK,true)) {
            self::invalid('Сохранённый фильтр недоступен.');
        }
        $row['name']=self::name($row['name']);
        // Reject unknown keys, including any forged authority, even for an old stored record.
        task_filter_query::normalize($row['query'],$timezone);
        return $row;
    }

    public static function plan_save(array $owned,string $id,int $revision,string $name,array $query,string $quick,string $timezone): array {
        $name=self::name($name);
        if (!in_array($quick,self::QUICK,true)) { self::invalid('Некорректный статус фильтра.'); }
        if ($id==='') {
            if ($revision!==0 || count($owned)>=self::MAX) { self::invalid('Достигнут лимит сохранённых фильтров (12).'); }
            $id=bin2hex(random_bytes(16));
            $revision=0;
        } else {
            $old=self::find($owned,$id);
            if ($old['revision']!==$revision || $revision>=PHP_INT_MAX-1) { self::invalid('Фильтр уже изменён. Обновите список.'); }
        }
        foreach ($owned as $other) {
            if ($other['id']!==$id && \core_text::strtolower($other['name'])===\core_text::strtolower($name)) {
                self::invalid('Фильтр с таким названием уже существует.');
            }
        }
        $saved=['v'=>1,'id'=>$id,'revision'=>$revision+1,'name'=>$name,'query'=>self::compact_query($query,$timezone),'quick'=>$quick];
        if (strlen(self::encode($saved))>self::MAX_BYTES) { self::invalid('Слишком много условий для сохранения. Уменьшите фильтр.'); }
        return $saved;
    }

    public static function plan_rename(array $owned,string $id,int $revision,string $name,string $timezone): array {
        $old=self::find($owned,$id);
        return self::plan_save($owned,$id,$revision,$name,$old['query'],$old['quick'],$timezone);
    }

    public static function plan_delete(array $owned,string $id,int $revision): string {
        $old=self::find($owned,$id);
        if ($old['revision']!==$revision) { self::invalid('Фильтр уже изменён. Обновите список.'); }
        return $id;
    }

    public static function encode(array $saved): string {
        return json_encode($saved,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    }

    /** Only the authenticated owner's rows; reads fresh DB values after the write lock. */
    public static function owned(int $actorid,string $timezone): array {
        global $DB;
        service::actor($actorid);
        if (\core\session\manager::is_loggedinas()) { service::deny(); }
        [$where,$params]=self::owner_where($DB,$actorid);
        $rows=$DB->get_records_select('user_preferences',$where,$params,'id ASC','id,name,value',0,self::MAX+1);
        $out=[];
        foreach ($rows as $record) {
            $id=substr($record->name,strlen(self::PREFIX));
            try { $out[$id]=self::decode($record->value,$id,$timezone); }
            catch (\invalid_parameter_exception $e) { /* Corrupt/unsupported values never grant or load conditions. */ }
        }
        return $out;
    }

    private static function owner_where($DB,int $actorid): array {
        return ['userid=:owner AND '.$DB->sql_like('name',':prefix'),
            ['owner'=>$actorid,'prefix'=>$DB->sql_like_escape(self::PREFIX).'%']];
    }

    public static function mutate(int $actorid,string $action,string $id,int $revision,string $name,array $query,string $quick,string $timezone): void {
        global $DB;
        service::actor($actorid);
        if (\core\session\manager::is_loggedinas()) { service::deny(); }
        $lock=service::lock('task_filter_presets:'.$actorid);
        try {
            $owned=self::owned($actorid,$timezone);
            if ($action==='sf_save' || $action==='sf_rename') {
                if ($id==='') {
                    [$where,$params]=self::owner_where($DB,$actorid);
                    if ($DB->count_records_select('user_preferences',$where,$params)>=self::MAX) {
                        self::invalid('Достигнут лимит сохранённых фильтров (12).');
                    }
                }
                $saved=$action==='sf_rename' ? self::plan_rename($owned,$id,$revision,$name,$timezone)
                    : self::plan_save($owned,$id,$revision,$name,$query,$quick,$timezone);
                if (set_user_preference(self::PREFIX.$saved['id'],self::encode($saved),$actorid)===false) {
                    self::invalid('Не удалось сохранить фильтр.');
                }
            } else if ($action==='sf_delete') {
                if (unset_user_preference(self::PREFIX.self::plan_delete($owned,$id,$revision),$actorid)===false) {
                    self::invalid('Не удалось удалить фильтр.');
                }
            } else { self::invalid('Некорректная операция.'); }
        } finally { $lock->release(); }
    }
}
