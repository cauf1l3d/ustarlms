<?php
namespace local_ustar;
defined('MOODLE_INTERNAL') || die();

/** Read composition of existing Library, catalog, saved feed files and mandatory route. */
final class library_view {
    public static function url(array $params=[]): string { return (new \moodle_url('/local/ustar/library.php',$params))->out(false); }
    public static function mine(int $userid,string $query='',int $page=0): array {
        global $DB;
        $items=[];$seen=[];$total=0;$page=max(0,$page);
        $needle=\core_text::strtolower($query);
        $append=static function(array $item) use(&$items,&$total,$needle,$page): void {
            if ($needle!=='' && \core_text::strpos(\core_text::strtolower($item['title'].' '.$item['summary']),$needle)===false) { return; }
            if ($total >= $page*24 && count($items)<24) { $items[]=$item; }
            $total++;
        };
        foreach (library_grant::batches_for_user($userid) as $grants) {
            $ids=array_values(array_unique(array_map(static fn($g)=>(int)$g->offerid,$grants)));
            $offers=$DB->get_records_list('local_ustar_library_offer','id',$ids);
            $states=library_access::resolve_many(array_values($offers),$userid);
            foreach ($grants as $grant) {
                $offer=$offers[$grant->offerid]??null;
                if (!$offer || empty($states[$offer->id]['canopen'])) { continue; }
                $key=$offer->itemtype.':'.$offer->itemid;
                if (isset($seen[$key])) { continue; }$seen[$key]=true;
                $append(['title'=>$offer->title,'summary'=>$offer->summary,'typelabel'=>$grant->source==='purchase'?'Открыто за USCOIN':'Назначено',
                    'url'=>self::url(['open'=>$offer->id]),'offerid'=>(int)$offer->id,'date'=>userdate($grant->timecreated,'%d.%m.%Y')]);
            }
        }
        foreach (learning_events::library_for_user($userid) as $item) {
            if (isset($seen['content:'.$item['id']])) { continue; }
            $url=content::open_url((int)$item['id'],$userid);if (!$url) { continue; }
            $append(['title'=>$item['title'],'summary'=>$item['summary']??'','typelabel'=>'Изученные материалы',
                'url'=>$url->out(false),'contentid'=>(int)$item['id'],'date'=>userdate((int)($item['library_lastaccessedat']??$item['timemodified']),'%d.%m.%Y')]);
        }
        $slice=$items;
        $saved=feed_files::saved_for_library($userid,$query,$page);
        return ['materials'=>$slice,'hasmaterials'=>(bool)$slice,'materialcount'=>$total,
            'savedfiles'=>$saved['items'],'hassavedfiles'=>(bool)$saved['items'],
            'hasmore'=>$total>($page+1)*24 || $saved['hasnext']];
    }
    public static function catalog(int $userid,int $parent,int $product,string $query='',int $page=0): array {
        $detail=null;$cards=[];$crumbs=[];
        if ($product) {
            if (!library_runtime::catalog_allowed($product,$userid)) { library_access::fail('Доступ к карточке можно открыть в Маркетплейсе.'); }
            $detail=catalog::view($product);if (!$detail) { library_access::fail('Карточка недоступна.'); }
            $parent=(int)$detail['parentid'];
        }
        if ($parent) {
            if (!library_access::catalog_active($parent)) { library_access::fail('Раздел недоступен.'); }
            $crumbs=catalog::ancestors($parent);$row=catalog::get($parent);
            $crumbs[]=['id'=>$parent,'title'=>$row->title];
            foreach ($crumbs as &$c) { $c['url']=self::url(['tab'=>'catalog','parent'=>$c['id']]); }unset($c);
        }
        // Apply access rules before counting. Stop after the first visible card of the next page.
        $skip = $page * 24;
        $more = false;
        for ($offset = 0; !$detail; $offset += 32) {
            $rows = catalog::browse($parent ?: null, $query, $offset, 32);
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                if (!library_runtime::catalog_allowed($id, $userid, true)) { continue; }
                $open = library_runtime::catalog_allowed($id, $userid);
                if (!$open) {
                    $offer = library_offer::for_subject('catalog', $id);
                    if (!$offer || !library_access::can_view_marketplace($userid)) { continue; }
                }
                if ($skip > 0) { $skip--; continue; }
                if (count($cards) === 24) { $more = true; break 2; }
                $row['url'] = $open ? self::url(['tab' => 'catalog', $row['isfolder'] ? 'parent' : 'product' => $id])
                    : self::url(['tab' => 'shop', 'open' => $offer->id]);
                $row['locked'] = !$open;
                $cards[] = $row;
            }
            if (count($rows) < 32) { break; }
        }
        return ['cards'=>$cards,'hascards'=>(bool)$cards,'detail'=>$detail,'hasdetail'=>(bool)$detail,
            'breadcrumbs'=>$crumbs,'catalogroot'=>self::url(['tab'=>'catalog']),
            'hasmore'=>$more];
    }
    public static function checks(int $userid,string $query='',int $page=0): array {
        global $DB;$items=[];
        $names=['quick'=>'Товар','group'=>'Группа товаров','topic'=>'Тема','skill'=>'Навык'];
        $rows=$DB->get_records('local_ustar_library_assessment',['status'=>'published'],'title,id');
        foreach ($rows as $row) {
            if ($query!=='' && \core_text::strpos(\core_text::strtolower($row->title),\core_text::strtolower($query))===false) { continue; }
            $offer=library_offer::for_subject('assessment',(int)$row->id);
            if ($offer && !library_access::resolve((int)$offer->id,$userid)['canview']) { continue; }
            if (in_array($row->targettype,['quick','group'],true) && !library_runtime::catalog_allowed((int)$row->targetkey,$userid,true)) { continue; }
            $canopen=library_assessment::can_open($row,$userid);
            if (!$canopen && (!$offer || !library_access::can_view_marketplace($userid))) { continue; }
            $best=library_assessment::best((int)$row->id,$userid);
            $items[]=['title'=>$row->title,'meta'=>($names[$row->targettype]??'Проверка').' · '.$row->questioncount.' вопросов · от '.$row->passpercent.'%',
                'result'=>$best ? ($best->passed?'Пройдено · ':'Последний лучший результат · ').$best->score.'%' : '',
                'url'=>$canopen ? (new \moodle_url('/local/ustar/library_check.php',['id'=>$row->id]))->out(false) : self::url(['tab'=>'shop','open'=>$offer->id??0]),
                'action'=>$canopen?'Пройти':'Открыть доступ'];
        }
        $total=count($items);$items=array_slice($items,$page*24,24);
        return ['assessments'=>$items,'hasassessments'=>(bool)$items,'assessmentcount'=>$total,'hasmore'=>$total>($page+1)*24];
    }
}
