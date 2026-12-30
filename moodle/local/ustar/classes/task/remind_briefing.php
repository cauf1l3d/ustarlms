<?php
namespace local_ustar\task;

defined('MOODLE_INTERNAL') || die();

final class remind_briefing extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('taskremindbriefing', 'local_ustar');
    }

    public function execute(): void {
        \local_ustar\briefing\reminders::run();
        global $DB;
        $now=time();
        $due=$DB->get_records_select('user_preferences',"name LIKE 'ustar85r%' AND name < ?",
            ['ustar85r'.($now+1)],'name ASC','id,userid,name,value',0,200);
        foreach ($due as $item) {
            $uid=(int)$item->userid;
            $lock=\core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('planner:'.$uid,1);
            if (!$lock) {continue;}
            try {
                if (!$DB->record_exists('user_preferences',['id'=>$item->id,'name'=>$item->name])) {continue;}
                $note=json_decode($item->value,true);
                $at=(int)substr($item->name,8,10);
                if ($at>$now || !isset($note['title'])) {continue;}
                if ($at>$now-7*DAYSECS && $DB->record_exists('user',['id'=>$uid,'deleted'=>0,'suspended'=>0])) {
                    \local_ustar\workflow_notifications::enqueue($uid,'personal_reminder','Напоминание · '.gmdate('d.m H:i',$at+10800).' МСК',
                        $note['title'],'/local/ustar/home.php#home-planner','planner:'.$uid.':'.$item->name);
                }
                set_user_preference('ustar85s'.substr($item->name,8),$item->value,$uid);
                unset_user_preference($item->name,$uid);
            } catch (\Throwable $e) {mtrace('USTAR planner delivery deferred '.get_class($e));}
            finally {$lock->release();}
        }
        foreach ($DB->get_records_select('user_preferences',"name LIKE 'ustar85s%' AND name < ?",
            ['ustar85s'.($now-30*DAYSECS)],'name ASC','id,name,userid',0,200) as $old) {
            unset_user_preference($old->name,$old->userid);
        }

    }
}
