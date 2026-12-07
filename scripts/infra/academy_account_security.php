<?php
// Harden passwords and stage administrator-only MFA using Moodle's native settings.
declare(strict_types=1);

define('CLI_SCRIPT', true);
ini_set('display_errors', '0');

function ustar_account_require(bool $condition, string $reason): void {
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function ustar_account_report(array $admins): array {
    global $CFG, $DB;
    $enrolled = 0;
    $verified = 0;
    foreach ($admins as $admin) {
        $filter = ['userid' => (int)$admin->id, 'factor' => 'totp', 'revoked' => 0];
        if ($DB->record_exists('tool_mfa', $filter)) {
            $enrolled++;
        }
        if ($DB->record_exists_select('tool_mfa',
                'userid = :userid AND factor = :factor AND revoked = :revoked AND lastverified > 0', $filter)) {
            $verified++;
        }
    }
    $flags = [];
    foreach (['admin', 'totp', 'nosetup'] as $name) {
        $flags[$name] = [
            'enabled' => (bool)get_config('factor_' . $name, 'enabled'),
            'weight' => (int)get_config('factor_' . $name, 'weight'),
        ];
    }
    return ['origin' => $CFG->wwwroot, 'release' => $CFG->release,
        'password_policy' => !empty($CFG->passwordpolicy), 'min_password_length' => (int)$CFG->minpasswordlength,
        'policy_check_on_login' => !empty($CFG->passwordpolicycheckonlogin),
        'mfa' => (bool)get_config('tool_mfa', 'enabled'), 'factors' => $flags,
        'admin_count' => count($admins), 'admins_with_totp' => $enrolled, 'admins_verified_with_totp' => $verified];
}

function ustar_account_password_plan(): array {
    global $CFG;
    $minimum = max(15, (int)$CFG->minpasswordlength);
    $changes = [];
    if (empty($CFG->passwordpolicy)) {
        $changes['passwordpolicy'] = '1';
    }
    if ($minimum !== (int)$CFG->minpasswordlength) {
        $changes['minpasswordlength'] = (string)$minimum;
    }
    foreach (array_keys($changes) as $key) {
        ustar_account_require(!array_key_exists($key, $CFG->config_php_settings), 'password_policy_forced_in_config_php');
    }
    if ($changes) {
        ustar_account_require(empty($CFG->passwordpolicycheckonlogin), 'password_change_on_login_is_configured');
        // The current HR importer generates 16 characters, with one
        // guaranteed character from each of the four standard classes.
        ustar_account_require($minimum <= 16 && (int)$CFG->minpassworddigits <= 1
            && (int)$CFG->minpasswordlower <= 1 && (int)$CFG->minpasswordupper <= 1
            && (int)$CFG->minpasswordnonalphanum <= 1 && empty($CFG->maxconsecutiveidentchars),
            'hr_import_password_profile_requires_review');
    }
    return $changes;
}

function ustar_account_mfa_expect_profile(array $report, bool $bootstrap): void {
    $expected = ['admin', 'totp'];
    if ($bootstrap) {
        $expected[] = 'nosetup';
    }
    $active = array_map(static fn($factor) => $factor->name, \tool_mfa\plugininfo\factor::get_enabled_factors());
    sort($expected);
    sort($active);
    ustar_account_require($report['mfa'] && $active === $expected, 'mfa_profile_changed');
    foreach ($expected as $name) {
        ustar_account_require($report['factors'][$name]['weight'] === 100, 'mfa_factor_weight_changed');
    }
}

$lock = null;
$status = 0;
try {
    require '/var/www/html/public/config.php';
    ustar_account_require($CFG->wwwroot === 'https://ustart.ru', 'unexpected_academy_origin');
    $action = getenv('USTAR_ACCOUNT_ACTION') ?: 'check';
    ustar_account_require(in_array($action, ['check', 'prepare', 'enforce'], true), 'unknown_account_action');
    if ($action !== 'check') {
        $lock = \core\lock\lock_config::get_lock_factory('local_ustar')->get_lock('public-admin-auth-policy', 5);
        ustar_account_require((bool)$lock, 'account_policy_operation_in_progress');
    }
    $admins = get_admins();
    ustar_account_require(count($admins) > 0, 'site_admin_missing');
    $report = ustar_account_report($admins);
    $bootstrap = (bool)get_config('local_ustar', 'admin_mfa_bootstrap');
    $phase = 'checked';

    if ($action === 'prepare' && $bootstrap) {
        ustar_account_mfa_expect_profile($report, true);
        $phase = 'awaiting_admin_totp_enrollment';
    } elseif ($action === 'prepare') {
        ustar_account_require(!$report['mfa'] && !\tool_mfa\plugininfo\factor::get_enabled_factors(),
            'existing_mfa_configuration_requires_review');
        ustar_account_require($report['admins_with_totp'] === 0, 'previous_admin_totp_enrollment_exists');
        foreach (['admin', 'totp', 'nosetup'] as $name) {
            ustar_account_require((bool)\tool_mfa\plugininfo\factor::get_factor($name), 'required_mfa_factor_missing');
        }
        $changes = ustar_account_password_plan();
        $transaction = $DB->start_delegated_transaction();
        foreach ($changes as $name => $value) {
            set_config($name, $value, null, true);
        }
        foreach (['admin', 'totp', 'nosetup'] as $name) {
            \tool_mfa\manager::set_factor_config(['enabled' => 1, 'weight' => 100], 'factor_' . $name);
        }
        if (get_config('factor_totp', 'window') === false) {
            \tool_mfa\manager::set_factor_config(['window' => 15], 'factor_totp');
        }
        \tool_mfa\manager::set_factor_config(['factor_order' => 'admin,totp,nosetup'], 'tool_mfa');
        set_config('admin_mfa_bootstrap', 1, 'local_ustar', true);
        set_config('enabled', 1, 'tool_mfa', true);
        $report = ustar_account_report($admins);
        ustar_account_mfa_expect_profile($report, true);
        ustar_account_require($report['password_policy'] && $report['min_password_length'] >= 15, 'password_policy_not_effective');
        $transaction->allow_commit();
        $phase = 'awaiting_admin_totp_enrollment';
    } elseif ($action === 'enforce') {
        ustar_account_mfa_expect_profile($report, $bootstrap);
        ustar_account_require($report['admins_verified_with_totp'] === $report['admin_count'], 'admin_totp_login_not_verified');
        if ($bootstrap) {
            $transaction = $DB->start_delegated_transaction();
            \tool_mfa\manager::set_factor_config(['enabled' => 0], 'factor_nosetup');
            \tool_mfa\manager::set_factor_config(['factor_order' => 'admin,totp'], 'tool_mfa');
            unset_config('admin_mfa_bootstrap', 'local_ustar', true);
            $report = ustar_account_report($admins);
            ustar_account_mfa_expect_profile($report, false);
            $transaction->allow_commit();
        }
        $phase = 'admin_mfa_required';
    }

    echo json_encode(['phase' => $phase] + $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
} catch (Throwable $error) {
    if (isset($transaction) && !$transaction->is_disposed()) {
        try {
            $transaction->rollback($error);
        } catch (Throwable $rollback) {
            $error = $rollback;
        }
    }
    $reason = $error instanceof RuntimeException && preg_match('/^[a-z0-9_]{1,100}$/', $error->getMessage())
        ? $error->getMessage() : get_class($error);
    fwrite(STDERR, json_encode(['phase' => 'refused', 'reason' => $reason]) . PHP_EOL);
    $status = 1;
} finally {
    if ($lock) {
        $lock->release();
    }
}
exit($status);
