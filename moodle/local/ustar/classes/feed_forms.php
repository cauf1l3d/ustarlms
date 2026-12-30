<?php
namespace local_ustar;
defined('MOODLE_INTERNAL') || die();

final class feed_forms {
    public const TYPES = ['short'=>'Короткий ответ','long'=>'Развёрнутый ответ','number'=>'Число',
        'date'=>'Дата','choice'=>'Один вариант','many'=>'Несколько вариантов'];
    public static function admin(): bool {
        return !view_as::active() && has_capability('local/ustar:admin', \context_system::instance());
    }
    public static function pending(int $uid): array {
        global $DB;
        feed_access::require_actor($uid);
        return $DB->get_records_sql("SELECT f.id,f.title FROM {local_ustar_forms} f
            JOIN {local_ustar_form_users} r ON r.formid=f.id
            WHERE r.userid=? AND r.submitted=0 AND f.status='open' ORDER BY f.id DESC",[$uid]);
    }
    public static function people(): array {
        global $DB;
        if (!self::admin()) { throw new \invalid_parameter_exception('Нет доступа'); }
        $people = [];
        foreach ($DB->get_records_select('user','deleted=0 AND suspended=0 AND confirmed=1 AND id>1',[],
                'lastname,firstname,id', 'id,firstname,lastname,firstnamephonetic,lastnamephonetic,middlename,alternatename') as $u) {
            if (accounts::participates($u->id) && has_capability('local/ustar:use',\context_system::instance(),$u->id)) {
                $people[$u->id] = fullname($u).' · №'.$u->id;
            }
        }
        return $people;
    }
    private static function check(bool $ok, string $reason): void {
        if (!$ok) { throw new \invalid_parameter_exception($reason); }
    }
    public static function questions(array $rows): array {
        self::check(count($rows)>0 && count($rows)<=30,'Добавьте от 1 до 30 вопросов.');
        $out=[];
        foreach ($rows as $row) {
            self::check(is_array($row) && is_string($row['label']??'') && is_string($row['type']??'')
                && is_string($row['options']??''),'Проверьте поля вопроса.');
            $label=trim(clean_param($row['label']??'',PARAM_TEXT));
            $type=$row['type']??'';
            self::check($label!=='' && \core_text::strlen($label)<=250 && isset(self::TYPES[$type]),'Проверьте вопрос и тип.');
            $options=[];
            if (in_array($type,['choice','many'],true)) {
                foreach (preg_split('/\R/u',clean_param($row['options']??'',PARAM_TEXT)) as $line) {
                    $line=trim($line);
                    if ($line!=='') { $options[]=$line; }
                }
                self::check(count($options)>=2 && count($options)<=30 && count($options)===count(array_unique($options))
                    && max(array_map('core_text::strlen',$options))<=150,'Введите 2–30 разных вариантов, каждый с новой строки.');
            }
            $out[]=compact('label','type','options')+['required'=>!empty($row['required'])];
        }
        return $out;
    }
    public static function validate(array $questions,array $data): array {
        $answers=[];
        foreach ($questions as $i=>$q) {
            $type=$q['type'];
            $values=$data[$i]??'';
            if ($type==='many') {
                self::check(is_array($values) || $values==='','Недопустимый ответ.');
                $values=$values===''?[]:$values;
            } else {
                self::check(is_string($values),'Недопустимый ответ.');
                $values=trim($values)===''?[]:[trim($values)];
            }
            self::check(!$q['required'] || count($values)>0,'Заполните обязательные поля.');
            $parts=[];
            foreach ($values as $v) {
                self::check(is_string($v) && \core_text::strlen($v)<=($type==='long'?4000:250),'Проверьте длину ответа.');
                if ($q['options']) {
                    self::check(ctype_digit($v) && isset($q['options'][$v]),'Выберите ответ из списка.');
                    $v=$q['options'][$v];
                } else if ($type==='number') {
                    self::check(is_numeric($v) && is_finite((float)$v),'Введите число.');
                } else if ($type==='date') {
                    $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$v);
                    self::check($date && $date->format('Y-m-d')===$v,'Проверьте дату.');
                }
                $parts[]=$v;
            }
            $answers[]=implode("\n",array_unique($parts));
        }
        return $answers;
    }

    public static function write(int $id,int $revision,string $action,array $input): int {
        global $DB,$USER;
        $uid=(int)$USER->id;
        feed_access::require_actor($uid);
        self::check($action==='answer' || self::admin(),'Нет прав на управление формами.');
        $tx=$DB->start_delegated_transaction();
        try {
            $form=$id ? $DB->get_record_sql('SELECT * FROM {local_ustar_forms} WHERE id=? FOR UPDATE',[$id],MUST_EXIST)
                : (object)['userid'=>$uid,'revision'=>0,'timecreated'=>time(),'status'=>'draft'];
            self::check((int)$form->revision===$revision,'Форма изменилась. Обновите страницу.');
            if ($action==='answer') {
                self::check($form->status==='open' && accounts::participates($uid),'Сбор ответов закрыт.');
                $r=$DB->get_record('local_ustar_form_users',['userid'=>$uid,'formid'=>$id], '*', MUST_EXIST);
                self::check(!$r->submitted,'Ответ уже принят.');
                $r->answers=json_encode(self::validate(json_decode($form->questions,true),$input['answers']??[]),JSON_THROW_ON_ERROR);
                $r->submitted=time();
                $DB->update_record('local_ustar_form_users',$r);
            } else {
                $form->revision++;
                if ($action==='save' && $form->status==='draft') {
                    $form->title=trim(clean_param($input['title']??'',PARAM_TEXT));
                    $form->description=trim(clean_param($input['description']??'',PARAM_TEXT));
                    self::check($form->title!=='' && \core_text::strlen($form->title)<=200
                        && \core_text::strlen($form->description)<=2000,'Проверьте заголовок и описание.');
                    $form->questions=json_encode(self::questions($input['questions']??[]),JSON_THROW_ON_ERROR);
                } else if ($action==='publish' && $id && $form->status==='draft') {
                    $people=self::people();
                    $selected=array_fill_keys(array_map('intval',$input['people']??[]),true);
                    if (!empty($input['managers'])) {
                        foreach ($people as $target=>$name) {
                            if (organization_model::is_manager($target)) { $selected[$target]=true; }
                        }
                    }
                    self::check($selected && !array_diff_key($selected,$people),'Проверьте список получателей.');
                    foreach ($selected as $target=>$flag) {
                        $DB->insert_record('local_ustar_form_users',(object)['userid'=>$target,'formid'=>$id,'answers'=>'[]','submitted'=>0]);
                        // The form's locked draft transition and recipient write own the transaction.
                        // Keep this notice in Academy only; external delivery is a separate policy.
                        workflow_notifications::enqueue((int)$target, 'form_published', 'Новая форма',
                            'Вам назначена форма для заполнения.',
                            (new \moodle_url('/local/ustar/forms.php', ['id'=>$id]))->out(false),
                            'form-published:'.$id.':'.$target, false);
                    }
                    $form->status='open';
                } else if ($action==='close' && $form->status==='open') {
                    $form->status='closed';
                } else {
                    throw new \invalid_parameter_exception('Недопустимый переход.');
                }
                if ($id) { $DB->update_record('local_ustar_forms',$form); }
                else { $id=$DB->insert_record('local_ustar_forms',$form); }
            }
            $tx->allow_commit();
            return $id;
        } catch (\Throwable $e) {
            $tx->rollback($e);
            throw $e;
        }
    }
}
