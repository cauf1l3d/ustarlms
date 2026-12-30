<?php
namespace local_ustar;
defined('MOODLE_INTERNAL') || die();

/** Personal presentation settings; visibility never grants product capabilities. */
final class home_layout {
    public static function blocks(int $userid): array {
        $blocks = ['hero'=>'Приветствие','next'=>'Следующее действие','tasks'=>'Мои задачи','projects'=>'Мои проекты',
            'checklists'=>'Мои чек-листы','notes'=>'Личные заметки','links'=>'Быстрые переходы',
            'achievements'=>'Достижения'];
        if (\local_ustar\briefing\meetings::allowed($userid)
                && (has_capability('local/ustar:use', \context_system::instance(), $userid) || team_access::company($userid))) {
            $blocks = array_slice($blocks, 0, 2, true) + ['meetings' => 'Ближайшие встречи','planner'=>'Календарь'] + $blocks;
        }
        if (has_capability('local/ustar:viewteam', \context_system::instance(), $userid)) { $blocks['team']='Моя команда'; }
        if (has_capability('local/ustar:managecompetition', \context_system::instance(), $userid)) { $blocks['competition']='Соревнования'; }
        return $blocks;
    }
    public static function defaults(int $userid): array {
        $items = []; $i=0;
        foreach (self::blocks($userid) as $id=>$label) {
            $items[$id]=['order'=>$i++,'span'=>in_array($id,['tasks','projects','checklists','notes','planner'],true)?4:($id==='meetings'?8:12),
                'visible'=>!in_array($id,['achievements','team','competition'],true),'style'=>'plain'];
        }
        return ['revision'=>0,'items'=>$items];
    }
    public static function read(int $userid): array {
        global $DB;
        $data=json_decode((string)$DB->get_field('user_preferences','value',['userid'=>$userid,'name'=>'ustar_home_layout']),true);
        $out=self::defaults($userid);$out['revision']=(int)($data['revision']??0);
        foreach ($out['items'] as $id=>&$item) { if (isset($data['items'][$id])) { $item=array_merge($item,$data['items'][$id]); } }
        unset($item);
        if (isset($out['items']['planner']) && !isset($data['items']['planner'])) {
            $m=&$out['items']['meetings'];
            if ($m['span']==12) {$m['span']=8;}
            foreach ($out['items'] as $k=>&$other) {
                if ($k!=='planner' && $other['order']>$m['order']) {$other['order']++;}
            }
            $out['items']['planner']['order']=$m['order']+1;
        }
        // Append once to an existing personal layout without shifting saved blocks.
        if (!empty($data['items']) && !isset($data['items']['projects'])) {
            $items = &$out['items'];
            $items['projects']['order'] = 101;
            uasort($items, static fn($a, $b) => $a['order'] <=> $b['order']);
            foreach (array_keys($items) as $index => $key) {
                $items[$key]['order'] = $index;
            }
        }
        return $out;
    }
    public static function save(int $userid,int $revision,array $input): array {
        global $USER;
        view_as::assert_writable();
        if ((int)$USER->id!==$userid || !team_access::active_actor($userid)) {
            throw new \required_capability_exception(\context_system::instance(),'local/ustar:use','nopermissions','');
        }
        $allowed=self::blocks($userid);$items=[];
        foreach ($input as $id=>$item) {
            if (!isset($allowed[$id]) || !is_array($item) || !is_int($item['order']??null)
                    || $item['order']<0 || $item['order']>100 || !in_array($item['span']??0,[4,6,8,12],true)
                    || !is_bool($item['visible']??null) || !in_array($item['style']??'',['plain','soft','accent'],true)) {
                throw new \invalid_parameter_exception('Некорректная настройка блока главной.');
            }
            $items[$id]=array_intersect_key($item,array_flip(['order','span','visible','style']));
        }
        $lock=\core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('home-layout:'.$userid,10);
        if (!$lock) { throw new \moodle_exception('Настройки сейчас сохраняются.'); }
        try {
            $current=self::read($userid);
            if ($current['revision']!==$revision) { throw new \moodle_exception('Настройки изменены в другой вкладке. Обновите страницу.'); }
            $data=['revision'=>$revision+1,'items'=>array_merge($current['items'],$items)];
            set_user_preference('ustar_home_layout',json_encode($data),$userid);return $data;
        } finally { $lock->release(); }
    }
}
