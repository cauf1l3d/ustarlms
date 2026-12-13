<?php

defined('MOODLE_INTERNAL') || die();

// USTAR admin: employee learning-history reset.
if ($hassiteconfig) {
    $ADMIN->add('localplugins', new admin_externalpage('local_ustar_reward_shop', 'USTAR · Магазин наград',
        new moodle_url('/local/ustar/reward_shop_admin.php'), 'moodle/site:config'));
    $ADMIN->add('localplugins', new admin_externalpage('local_ustar_rewards','USTAR · Управление геймификацией',
        new moodle_url('/local/ustar/reward_control.php'),'moodle/site:config'));
    if (is_siteadmin()) {
        $ADMIN->add('accounts', new admin_externalpage(
            'local_ustar_employee_roles',
            'USTAR · Доступ и роли сотрудников',
            new moodle_url('/local/ustar/admin_feed_roles.php'),
            'moodle/role:assign'
        ));
    }
    $ADMIN->add('localplugins', new admin_externalpage(
        'local_ustar_feed_publishers',
        'USTAR · Издатели и модераторы Ленты',
        new moodle_url('/local/ustar/admin_feed_roles.php'),
        'moodle/site:config'
    ));
    $ADMIN->add('localplugins', new admin_externalpage(
        'local_ustar_user_history_reset',
        'USTAR · Очистка учебной истории',
        new moodle_url('/local/ustar/admin_user_history_reset.php'),
        'moodle/site:config'
    ));
}
