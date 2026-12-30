<?php
define('AJAX_SCRIPT',true);
require_once(__DIR__.'/../../config.php');
use local_ustar\briefing\meetings;
use local_ustar\home_layout;
require_login(null,false,null,false,true);
require_sesskey();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
function planner_stop($msg) {
    http_response_code(400);
    exit(json_encode(['error'=>$msg]));
}
$uid=(int)$USER->id;
if ($_SERVER['REQUEST_METHOD']!=='POST' || isguestuser() || \core\session\manager::is_loggedinas()
    || !isset(home_layout::blocks($uid)['planner'])) {planner_stop('Календарь недоступен.');}
$tz=new DateTimeZone('Europe/Moscow');
$date=required_param('date',PARAM_RAW);
$day=DateTimeImmutable::createFromFormat('!Y-m-d',$date,$tz);
if (!$day || $day->format('Y-m-d')!==$date || $day->format('Y')<2000 || $day->format('Y')>2100) {
    planner_stop('Проверьте дату.');
}
$start=$day->modify('first day of this month')->getTimestamp();
$end=$day->modify('first day of next month')->getTimestamp();
$action=required_param('op',PARAM_ALPHA);
$pref='ustar85planner';
if ($action!=='read') {
    \local_ustar\view_as::assert_writable();
    $lock=\core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('planner:'.$uid,5);
    if (!$lock) {planner_stop('Повторите через несколько секунд.');}
    try {
        $base=['userid'=>$uid];
        if ($action==='style') {
            $theme=required_param('theme',PARAM_ALPHA);
            if (!in_array($theme,['auto','iris','leaf','sun'],true)) {planner_stop('Проверьте цвет.');}
            set_user_preference($pref,$theme,$uid);
        } else if ($action==='add') {
            $clock=required_param('clock',PARAM_RAW);
            $title=trim(required_param('title',PARAM_TEXT));
            $icon=required_param('icon',PARAM_INT);
            $when=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$date.' '.$clock,$tz);
            if (!$when || $when->format('Y-m-d H:i')!==$date.' '.$clock || $when->getTimestamp()<=time()) {
                planner_stop('Выберите будущее время по Москве.');
            }
            if ($title==='' || core_text::strlen($title)>100 || $icon<0 || $icon>4) {planner_stop('Проверьте текст напоминания.');}
            if ($DB->count_records_select('user_preferences',"userid=? AND name LIKE 'ustar85r%'",[$uid])>=100) {
                planner_stop('Удалите ненужные напоминания. Максимум 100.');
            }
            $name='ustar85r'.$when->getTimestamp().bin2hex(random_bytes(8));
            set_user_preference($name,json_encode(['title'=>$title,'icon'=>$icon],JSON_UNESCAPED_UNICODE),$uid);
        } else if ($action==='remove') {
            $name=required_param('id',PARAM_RAW);
            if (!preg_match('/^ustar85[rs][0-9]{10}[a-f0-9]{16}$/D',$name)) {planner_stop('Проверьте запись.');}
            foreach (['r','s'] as $state) {unset_user_preference('ustar85'.$state.substr($name,8),$uid);}
        } else {planner_stop('Действие недоступно.');}
    } finally {$lock->release();}
}
$marks=[];
foreach (meetings::visible($uid,$start,$end) as $m) {
    for ($at=max($start,(int)$m->startat);$at<min($end,(int)$m->endat);$at=(int)(floor(($at+10800)/86400)+1)*86400-10800) {
        $d=gmdate('Y-m-d',$at+10800);
        $marks[$d]=($marks[$d]??0)+1;
    }
}
$rooms=[];
foreach (meetings::rooms($uid) as $room) {$rooms[$room->id]=['id'=>(int)$room->id,'name'=>$room->name,'slots'=>[]];}
$mid=$day->getTimestamp();
foreach (meetings::room_schedule($uid,$mid,$mid+DAYSECS) as $slot) {
    $id=$slot['roomid'];
    if (isset($rooms[$id])) {$rooms[$id]['slots'][]=[(int)floor(($slot['startat']-$mid)/60),(int)ceil(($slot['endat']-$mid)/60)];}
}
$notes=[];
foreach ($DB->get_records_select('user_preferences',"userid=? AND (name LIKE 'ustar85r%' OR name LIKE 'ustar85s%')",[$uid]) as $p) {
    $at=(int)substr($p->name,8,10);
    if ($at<$start || $at>=$end) {continue;}
    $n=json_decode($p->value,true);
    if (isset($n['title'],$n['icon'])) {$notes[]=['id'=>$p->name,'date'=>gmdate('Y-m-d',$at+10800),
        'clock'=>gmdate('H:i',$at+10800),'title'=>$n['title'],'icon'=>$n['icon']];}
}
echo json_encode(['marks'=>$marks,'rooms'=>array_values($rooms),'notes'=>$notes,'theme'=>get_user_preferences($pref,'auto',$uid)]);
