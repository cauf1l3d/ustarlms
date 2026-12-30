<?php
namespace local_ustar;
defined('MOODLE_INTERNAL') || die();
/** Presentation guidance only; does not grant access or learning evidence. */
final class academy_guide {
    public static function role(): string {
        global $USER;
        if (!isloggedin() || isguestuser() || view_as::active()) { return ''; }
        $c = \context_system::instance();
        if (is_siteadmin($USER) || has_capability('local/ustar:admin', $c) || has_capability('local/ustar:hr', $c)) { return 'hrd'; }
        if (has_capability('local/ustar:executive', $c)) { return 'executive'; }
        if (has_capability('local/ustar:viewteam', $c)) { return 'manager'; }
        return has_capability('local/ustar:use', $c) ? 'employee' : '';
    }
    public static function chapters(string $role): array {
        $catalog = json_decode(file_get_contents(__DIR__ . '/../guide_catalog.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ([
            ['Календарь и встречи','tasks.php?view=calendar','Выберите день и откройте встречу. Проверьте время, участников и пересечения с задачами.'],
            ['Проекты и задачи','tasks.php?view=projects','Откройте карточку проекта и проверьте исполнителей и сроки. В задаче приложите результат и отправьте отчёт.'],
            ['Инициативы и Обратная связь','contributions.php','Выберите категорию и опишите проблему или материал. Решение и сумму смотрите во вкладке одобренных заявок.'],
        ] as [$title,$path,$goal]) {
            $catalog[] = ['roles'=>['employee','manager','hrd','executive'],'title'=>$title,'goal'=>$goal,
                'entry'=>'/local/ustar/'.$path,'steps'=>[['#u-main','Следующий шаг','Вернитесь в гид, чтобы выбрать другой раздел.']]];
        }
        return array_values(array_filter($catalog, static fn(array $item): bool => in_array($role, $item['roles'], true)));
    }
}
