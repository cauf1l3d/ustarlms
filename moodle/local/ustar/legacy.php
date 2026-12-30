<?php
require_once(__DIR__ . '/../../config.php');
require_login();

// Preserve the session-protected return path for administrators already in the old theme.
if (optional_param('action', '', PARAM_ALPHA) === 'disable') {
    require_sesskey();
    $context = context_system::instance();
    require_capability('local/ustar:legacyui', $context);
    if (!is_siteadmin() && !has_capability('local/ustar:admin', $context)) {
        throw new required_capability_exception($context, 'local/ustar:legacyui', 'nopermissions', '');
    }
    if (isset($SESSION->theme)) {
        $oldtheme = $SESSION->theme;
        unset($SESSION->theme);
        \local_ustar\event\legacy_ui_toggled::create([
            'context' => $context,
            'other' => ['state'=>'disabled','theme'=>$oldtheme],
        ])->trigger();
    }
}
redirect(new moodle_url('/local/ustar/home.php'));
