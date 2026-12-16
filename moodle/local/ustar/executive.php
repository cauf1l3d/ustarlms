<?php
require_once(__DIR__ . '/../../config.php');

require_login();

$context = context_system::instance();

require_capability(
    'local/ustar:executive',
    $context
);

$d =
    \local_ustar\native_data::executive();

$total =
    max(
        1,
        (int)($d['totalPeople'] ?? 0)
    );

$coverage =
    min(
        100,
        (int)round(
            (
                (int)($d['assignedPeople'] ?? 0)
                /
                $total
            )
            *
            100
        )
    );

$departments =
    $d['departments']
    ?? [];

$maxpeople = 1;

foreach ($departments as $department) {
    $maxpeople =
        max(
            $maxpeople,
            (int)$department['people']
        );
}

foreach ($departments as &$department) {
    $department['share'] = round(100 * $department['people'] / $total, 1);
    $department['width'] =
        min(
            100,
            (int)round(
                (
                    (int)$department['people']
                    /
                    $maxpeople
                )
                *
                100
            )
        );
}
unset($department);

$qualification =
    \local_ustar\analytics::qualification_summary();

$company =
    \local_ustar\company_hierarchy::build();

$data = [
    'unassignedshare' => round(100 * ($d['unassignedPeople'] ?? 0) / $total, 1),
    'totalPeople' =>
        (int)($d['totalPeople'] ?? 0),

    'assignedPeople' =>
        (int)($d['assignedPeople'] ?? 0),

    'unassignedPeople' =>
        (int)($d['unassignedPeople'] ?? 0),

    'activeLearners30' =>
        (int)($d['activeLearners30'] ?? 0),

    'completedCourses30' =>
        (int)($d['completedCourses30'] ?? 0),

    'coverage' => $coverage,

    'departments' => $departments,
    'hasdepartments' => !empty($departments),

    'qualified' =>
        (int)$qualification['qualified'],

    'withgaps' =>
        (int)$qualification['withgaps'],

    'expired' =>
        (int)$qualification['expired'],

    'qualcoverage' =>
        (int)$qualification['coverage'],

    'qualcomplete' => empty($qualification['incomplete']),
    'qualincomplete' => !empty($qualification['incomplete']),

    'unconfiguredstandards' => (int)$qualification['unconfigured'],
    'unverifiedskills' => (int)$qualification['unverified'],

    'qualificationtotal' => (int)$qualification['total'],
    'qualificationassessable' => (int)$qualification['assessable'],
    'qualificationunknown' => (int)$qualification['unknown'],

    'topgaps' =>
        $qualification['topgaps'],

    'hastopgaps' =>
        !empty($qualification['topgaps']),

    'orgchart' => \local_ustar\company_hierarchy::business_view(
        $company['departments'], (int)$USER->id
    ),

    'companydepartments' =>
        $company['departments'],

    'hascompanydepartments' =>
        !empty($company['departments']),

    'exactreporting' =>
        !empty($company['exactreporting']),

    'structuralmode' =>
        !empty($company['structuralmode']),

    'generated' =>
        userdate(
            time(),
            '%d.%m.%Y %H:%M'
        ),

    'execicon' =>
        \local_ustar\ui::icon(
            'executive',
            'u-feature-icon'
        ),
];

$data["breakdown"] = \local_ustar\analytics::breakdown();
$PAGE->requires->js(new moodle_url('/local/ustar/report_views.js'));
$PAGE->set_context($context);
$PAGE->set_url(
    new moodle_url('/local/ustar/executive.php')
);
$PAGE->set_pagelayout('ustar');
$PAGE->set_title(
    'Руководство | USTAR Academy'
);
$PAGE->set_heading('USTAR Academy');

$PAGE->requires->css(
    new moodle_url(
        '/local/ustar/styles/executive_2713.css'
    )
);

$PAGE->requires->css(
    new moodle_url('/local/ustar/styles/business_orgchart.css',
        ['v' => hash_file('sha256', __DIR__ . '/styles/business_orgchart.css')])
);

$output =
    $PAGE->get_renderer('local_ustar');

echo $output->header();

echo $output->render_from_template(
    'local_ustar/executive',
    $data
);

echo $output->footer();
