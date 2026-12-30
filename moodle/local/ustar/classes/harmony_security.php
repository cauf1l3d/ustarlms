<?php
namespace local_ustar;
defined('MOODLE_INTERNAL') || die();

final class harmony_security {
    public static function days($user): int {
        global $DB;
        $context=\context_system::instance();
        $id=(int)$user->id;
        if (is_siteadmin($id) || has_capability('local/ustar:admin',$context,$id) ||
                has_capability('moodle/site:config',$context,$id) || has_capability('moodle/user:update',$context,$id)) {
            return 7;
        }
        if (has_capability('local/ustar:hrmanage',$context,$id) || has_capability('local/ustar:hr',$context,$id) ||
                $DB->record_exists_sql("SELECT 1 FROM {role_assignments} ra JOIN {role} r ON r.id=ra.roleid
                  WHERE ra.userid=? AND ra.contextid=? AND r.shortname IN (?,?)",[$id,$context->id,'ustar_hr','ustar_hrd'])) {
            return 14;
        }
        return 30;
    }

    public static function until(array $rec,int $days): int {
        return min((int)($rec['end']??0),(int)($rec['created']??0)+$days*86400);
    }

    public static function loggedin(\core\event\user_loggedin $event): void {
        global $DB,$CFG,$SESSION;
        // A SCORM background request may have become the login destination.
        // Never replay it with an expired session or create a new attempt here.
        $target = $SESSION->wantsurl ?? null;
        if (is_string($target)) {
            $endpoint = preg_split('/[?#]/', $target, 2)[0];
            $path = '/mod/scorm/prereqs.php';
            if ($endpoint === $CFG->wwwroot . $path || $endpoint === $path) {
                $SESSION->wantsurl = $CFG->wwwroot . '/local/ustar/home.php';
            }
        }
        try {
            $u=$DB->get_record('user',['id'=>$event->userid,'deleted'=>0]);
            if (!$u || isguestuser($u) || self::days($u)!==7) {return;}
            $channel=$event->other['extrauserinfo']['ustar_channel']??'';
            $kind=['qr'=>'QR','passkey'=>'ключ доступа'][$channel]??'обычный вход';
            $message=new \core\message\message();
            $message->courseid=SITEID;
            $message->component='moodle';
            $message->name='newlogin';
            $message->userfrom=\core_user::get_noreply_user();
            $message->userto=$u;
            $message->notification=1;
            $message->subject='USTAR · Новый вход в аккаунт администратора';
            $message->contexturl=$CFG->wwwroot.'/local/ustar/harmonyquick.php?device=1';
            $message->contexturlname='Безопасность';
            $message->fullmessageformat=FORMAT_PLAIN;
            $message->smallmessage='Вход в Академию · '.$kind.' · '.gmdate('d.m.Y H:i',$event->timecreated).' UTC';
            $message->fullmessage=$message->smallmessage.". Если это были не вы, откройте Академию вручную, завершите все сеансы в разделе «Безопасность» и смените пароль.";
            $message->fullmessagehtml='<p>'.s($message->fullmessage).'</p>';
            if (!message_send($message)) {error_log('USTAR admin notification not queued');}
        } catch (\Throwable $e) {error_log('USTAR login notification failed '.get_class($e));}
    }

    public static function history(): string {
        global $DB,$USER;
        $out='<details><summary>Журнал входов</summary>';
        try {
            $rows=$DB->get_records('logstore_standard_log',['userid'=>(int)$USER->id,'eventname'=>'\\core\\event\\user_loggedin'],
                'timecreated DESC, id DESC','id,timecreated,ip,origin',0,12);
            if (!$rows) {return $out.'<p>В стандартном журнале пока нет записей.</p></details>';}
            foreach ($rows as $row) {
                $out.='<p>'.s(userdate($row->timecreated)).'<br><small>'.s($row->origin).' · '.s($row->ip??'').'</small></p>';
            }
        } catch (\Throwable $e) {$out.='<p>Стандартный журнал временно недоступен.</p>';}
        return $out.'</details>';
    }
}
