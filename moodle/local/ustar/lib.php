<?php

defined('MOODLE_INTERNAL') || die();

/**
 * Serve USTAR-owned content files.
 *
 * Files:
 *
 * context   = system
 * component = local_ustar
 * filearea  = content_version
 * itemid    = content version id
 */
function local_ustar_pluginfile(
    $course,
    $cm,
    $context,
    string $filearea,
    array $args,
    bool $forcedownload,
    array $options = []
): bool {
    global $USER;

    require_login();


    if (
        $context->contextlevel
        !==
        CONTEXT_SYSTEM
    ) {
        return false;
    }
    if ($filearea === 'meeting_docs') {
        if (count($args) !== 2 || !ctype_digit((string)$args[0]) || \local_ustar\view_as::active()
                || !\local_ustar\team_access::active_actor((int)$USER->id)) { return false; }
        $id = (int)$args[0];
        $detail = \local_ustar\briefing\meetings::detail((int)$USER->id,$id);
        if ($detail['meeting']->cancelled) { return false; }
        $file = get_file_storage()->get_file($context->id,'local_ustar',$filearea,$id,'/',$args[1]);
        if (!$file || $file->is_directory()) { return false; }
        send_stored_file($file,0,0,true,['cacheability'=>'private']);
        return true;
    }


    if ($filearea === 'initiative') {
        global $DB;
        if (count($args)!==2 || !ctype_digit($args[0]) || \local_ustar\view_as::active()
                || \core\session\manager::is_loggedinas()
                || !has_capability('local/ustar:use', $context)) {
            return false;
        }
        $owner = $DB->get_field('local_ustar_contributions','userid',['id'=>(int)$args[0]]);
        if (!$owner || ((int)$owner !== (int)$USER->id && !\local_ustar\contributions::can_moderate((int)$USER->id))) {
            return false;
        }
        $file = get_file_storage()->get_file($context->id,'local_ustar','initiative',(int)$args[0],'/',$args[1]);
        if (!$file || $file->is_directory()) { return false; }
        header('X-Content-Type-Options: nosniff');
        send_stored_file($file,0,0,true,['cacheability'=>'private']);
        return true;
    }

    if ($filearea === \local_ustar\reward_shop_cover::AREA) {
        if (count($args) !== 2 || !ctype_digit($args[0])) { return false; }
        [$offerid, $filename] = $args;
        if (!\local_ustar\reward_shop_cover::can_read((int)$USER->id, (int)$offerid)) { return false; }
        $file = get_file_storage()->get_file($context->id, 'local_ustar', $filearea, (int)$offerid, '/', $filename);
        if (!$file || $file->is_directory()) { return false; }
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none';");
        send_stored_file($file, 0, 0, $forcedownload, $options);
        return true;
    }

    if ($filearea === \local_ustar\chat_avatars::AREA) {
        if (count($args) !== 2 || !ctype_digit($args[0])) {
            return false;
        }
        [$conversationid, $filename] = $args;
        try {
            \local_ustar\communication::require_conversation((int)$USER->id, (int)$conversationid);
        } catch (invalid_parameter_exception | required_capability_exception $e) {
            return false;
        }
        $file = get_file_storage()->get_file($context->id, 'local_ustar', $filearea, (int)$conversationid, '/', $filename);
        if (!$file || $file->is_directory()) {
            return false;
        }
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none';");
        \core\session\manager::write_close();
        send_stored_file($file, 0, 0, $forcedownload, $options);
        return true;
    }

    if ($filearea === \local_ustar\chat_files::AREA) {
        if (count($args) !== 2 || !ctype_digit($args[0])) { return false; }
        $messageid = (int)array_shift($args);
        if (!\local_ustar\chat_files::can_read((int)$USER->id, $messageid)) { return false; }
        $file = get_file_storage()->get_file($context->id, 'local_ustar', $filearea,
            $messageid, '/', array_shift($args));
        if (!$file || $file->is_directory()) { return false; }
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none'; media-src 'self';");
        // Core's preview option makes responses cacheable for a day. Protect previews like originals.
        \core\session\manager::write_close();
        $preview = $options['preview'] ?? null;
        unset($options['preview']);
        if ($preview !== null) {
            if ($preview !== 'bigthumb' || $forcedownload) {
                return false;
            }
            $file = \local_ustar\chat_files::preview($file);
            if (!$file) {
                return false;
            }
        }
        $inline = in_array($file->get_mimetype(), ['image/jpeg', 'image/png', 'image/gif', 'image/webp',
            'video/mp4', 'video/webm', 'video/quicktime', 'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/x-wav'], true);
        send_stored_file($file, 0, 0, $forcedownload || !$inline, $options);
        return true;
    }

    if ($filearea === \local_ustar\feed_files::AREA) {
        if (!$args) {
            return false;
        }
        $postid = (int)array_shift($args);
        if ($postid <= 0 || count($args) !== 2 || $args[0] !== 'v1') {
            return false;
        }
        try {
            // readable() applies workforce participation or feedmanage and the
            // current audience, including the source of a repost.
            \local_ustar\feed_access::readable($postid, (int)$USER->id);
        } catch (\Throwable $e) {
            return false;
        }
        $filename = array_pop($args);
        $file = get_file_storage()->get_file($context->id, 'local_ustar', $filearea,
            $postid, '/v1/', $filename);
        if (!$file || $file->is_directory()) {
            return false;
        }
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none';");
        $image = in_array($file->get_mimetype(), ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
        send_stored_file($file, 0, 0, $forcedownload || !$image, $options);
        return true;
    }

    if ($filearea === \local_ustar\feed_files::SAVED_AREA) {
        if (!\local_ustar\employment::is_active((int)$USER->id) || \local_ustar\view_as::active()
                || count($args) !== 2) {
            return false;
        }
        $savedid = (int)array_shift($args);
        $filename = array_shift($args);
        if ($savedid <= 0 || !$filename || !\local_ustar\accounts::participates((int)$USER->id)
                || !has_capability('local/ustar:use', $context, (int)$USER->id)) {
            return false;
        }
        global $DB;
        $saved = $DB->get_record('local_ustar_feed_saves',
            ['id' => $savedid, 'userid' => (int)$USER->id, 'filename' => $filename]);
        if (!$saved) {
            return false;
        }
        $file = get_file_storage()->get_file($context->id, 'local_ustar', $filearea,
            $savedid, '/', $filename);
        if (!$file || $file->is_directory()) {
            return false;
        }
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none';");
        send_stored_file($file, 0, 0, true, $options);
        return true;
    }

    if (in_array($filearea, [\local_ustar\task_files::ATTACHMENT, \local_ustar\task_files::RESULT,
            \local_ustar\task_files::CHECKLIST, \local_ustar\task_files::ITEM_RESULT], true)) {
        if (!$args || !\local_ustar\employment::is_active((int)$USER->id)) {
            return false;
        }
        if ($filearea === \local_ustar\task_files::ITEM_RESULT && (!ctype_digit((string)$args[0]) || !empty($options['preview']))) {
            return false;
        }
        $taskid = (int)array_shift($args);
        if ($taskid <= 0 || !$args) {
            return false;
        }
        // The task itself is the ACL; HR/admin roles never bypass a private note.
        try {
            \local_ustar\learning_tasks::view($taskid, (int)$USER->id);
        } catch (\Throwable $e) {
            return false;
        }
        $filename = array_pop($args);
        $filepath = '/' . ($args ? implode('/', $args) . '/' : '');
        $checklist = $filearea === \local_ustar\task_files::CHECKLIST;
        if ($filearea === \local_ustar\task_files::ITEM_RESULT) {
            if (count($args) !== 2 || !preg_match('/^v([1-9][0-9]*)$/D', $args[0], $proofversion)
                    || !preg_match(\local_ustar\task_workspace\inline_checklist::KEY_PATTERN, $args[1])
                    || !\local_ustar\task_workspace\service::can_read_item_result($taskid, (int)$USER->id,
                        (int)$proofversion[1], $args[1])) { return false; }
        } else if ($checklist ? (count($args) !== 1 || !preg_match(\local_ustar\task_workspace\inline_checklist::KEY_PATTERN, $args[0]))
                : ($filepath !== '/' && !preg_match('~^/v[1-9][0-9]*/$~', $filepath))) {
            return false;
        }
        if ($filearea === \local_ustar\task_files::RESULT && preg_match('~^/v(\d+)/$~', $filepath, $version)
                && !\local_ustar\task_workspace\service::can_read_result($taskid, (int)$USER->id, (int)$version[1])) {
            return false;
        }
        $file = get_file_storage()->get_file($context->id, 'local_ustar', $filearea,
            $taskid, $filepath, $filename);
        if (!$file || $file->is_directory()) {
            return false;
        }
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none';");
        $image = in_array($file->get_mimetype(), ['image/jpeg', 'image/png', 'image/webp'], true);
        send_stored_file($file, 0, 0, $forcedownload || !$image, $options);
        return true;
    }


    if ($filearea === 'game_question_image') {
        global $DB;

        if (!$args) {
            return false;
        }

        $questionid = (int)array_shift($args);
        if ($questionid <= 0 || !$args) {
            return false;
        }

        $question = $DB->get_record('local_ustar_questions', ['id' => $questionid]);
        if (!$question) {
            return false;
        }

        $game = $DB->get_record('local_ustar_games', ['id' => $question->gameid]);
        if (!$game) {
            return false;
        }

        $isadmin = has_capability('local/ustar:admin', $context);
        if (!$isadmin) {
            require_capability('local/ustar:use', $context);
            if (!\local_ustar\employment::learning_allowed((int)$USER->id)) {
                return false;
            }
            if (empty($game->active) || empty($question->active)) {
                return false;
            }

            $resolved = \local_ustar\structure::resolve_user((int)$USER->id);
            $department = (string)($resolved['position']['department'] ?? '');
            if (!empty($game->department) && (string)$game->department !== $department) {
                return false;
            }
        }

        $filename = array_pop($args);
        $filepath = '/' . ($args ? implode('/', $args) . '/' : '');
        $file = get_file_storage()->get_file(
            $context->id,
            'local_ustar',
            'game_question_image',
            $questionid,
            $filepath,
            $filename
        );

        if (!$file || $file->is_directory()) {
            return false;
        }

        $mimetype = (string)$file->get_mimetype();
        if (!in_array($mimetype, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            return false;
        }

        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; sandbox;');
        send_stored_file($file, DAYSECS, 0, false, $options);
        return true;
    }


    if (in_array($filearea, ['catalog_image', 'catalog_source'], true)) {
        if ($filearea === 'catalog_source'
                && !\local_ustar\catalog::can_download_source((int)$USER->id)) {
            return false;
        }
        if (!$args) {
            return false;
        }

        $itemid = (int)array_shift($args);
        if ($itemid <= 0 || !$args || !\local_ustar\catalog::get($itemid)) {
            return false;
        }

        if (!\local_ustar\library_runtime::catalog_allowed($itemid, (int)$USER->id, $filearea === 'catalog_image')) {
            return false;
        }

        $filename = array_pop($args);
        $filepath = '/' . ($args ? implode('/', $args) . '/' : '');
        $file = get_file_storage()->get_file(
            $context->id,
            'local_ustar',
            $filearea,
            $itemid,
            $filepath,
            $filename
        );

        if (!$file || $file->is_directory()) {
            return false;
        }

        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');

        if ($filearea === 'catalog_image') {
            $mimetype = (string)$file->get_mimetype();
            if (!in_array($mimetype, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                return false;
            }
            header("Content-Security-Policy: default-src 'none'; img-src 'self'; sandbox;");
            send_stored_file($file, DAYSECS, 0, false, $options);
            return true;
        }

        send_stored_file($file, 0, 0, true, $options);
        return true;
    }


    if ($filearea === 'material_scorm_package') {
        if (!$args) {
            return false;
        }
        $blueprintid = (int)array_shift($args);
        if ($blueprintid <= 0 || !$args) {
            return false;
        }
        $file = \local_ustar\material_studio::package_file($blueprintid, (int)$USER->id);
        $filename = array_pop($args);
        $filepath = '/' . ($args ? implode('/', $args) . '/' : '');
        if (!$file || $file->is_directory() || $filename !== $file->get_filename()
                || $filepath !== $file->get_filepath()) {
            return false;
        }
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: sandbox; default-src \'none\';');
        send_stored_file($file, 0, 0, true, $options);
        return true;
    }


    if (
        $filearea
        !==
        'content_version'
    ) {
        return false;
    }


    if (!$args) {
        return false;
    }


    $versionid =
        (int)array_shift(
            $args
        );


    if ($versionid <= 0) {
        return false;
    }


    if (
        !\local_ustar\content::can_access_version($versionid, (int)$USER->id)
        && !\local_ustar\material_access::can_download($versionid, (int)$USER->id)
    ) {
        return false;
    }


    if (!$args) {
        return false;
    }


    $filename =
        array_pop(
            $args
        );


    $filepath =
        '/'
        .
        (
            $args
                ? implode(
                    '/',
                    $args
                )
                    .
                    '/'
                : ''
        );


    $file =
        get_file_storage()
            ->get_file(
                $context->id,
                'local_ustar',
                'content_version',
                $versionid,
                $filepath,
                $filename
            );


    if (
        !$file
        ||
        $file->is_directory()
    ) {
        return false;
    }


    /*
     * USTAR_ACTIVE_CONTENT_SECURITY
     *
     * Active content must never inherit the Moodle / USTAR
     * application origin.
     *
     * HTML:
     *   - opaque sandboxed origin
     *   - scripts allowed only when their SHA-256 matches
     *   - no network access
     *   - no forms / frames / objects
     *
     * SVG:
     *   - scripts disabled completely
     */
    $mimetype =
        (string)$file->get_mimetype();


    if ($mimetype === 'text/html') {

        $html =
            $file->get_content();

        $hashes = [];


        if (
            preg_match_all(
                '~<script\b[^>]*>(.*?)</script>~is',
                $html,
                $matches
            )
        ) {

            foreach ($matches[1] as $script) {

                $hashes[] =
                    "'sha256-"
                    .
                    base64_encode(
                        hash(
                            'sha256',
                            $script,
                            true
                        )
                    )
                    .
                    "'";
            }
        }


        $hashes =
            array_values(
                array_unique(
                    $hashes
                )
            );


        $scriptpolicy =
            $hashes
                ? 'script-src '
                    .
                    implode(
                        ' ',
                        $hashes
                    )
                    .
                    '; '
                : "script-src 'none'; ";


        header(
            'Content-Security-Policy: '
            .
            'sandbox allow-scripts; '
            .
            "default-src 'none'; "
            .
            $scriptpolicy
            .
            "style-src 'unsafe-inline'; "
            .
            'img-src data: blob:; '
            .
            'font-src data:; '
            .
            'media-src data: blob:; '
            .
            "connect-src 'none'; "
            .
            "frame-src 'none'; "
            .
            "object-src 'none'; "
            .
            "form-action 'none'; "
            .
            "base-uri 'none'; "
            .
            "frame-ancestors 'self';"
        );


        header(
            'Referrer-Policy: no-referrer'
        );

        header(
            'X-Content-Type-Options: nosniff'
        );


    } else if (
        $mimetype
        ===
        'image/svg+xml'
    ) {

        header(
            'Content-Security-Policy: '
            .
            'sandbox; '
            .
            "default-src 'none'; "
            .
            "script-src 'none'; "
            .
            "style-src 'unsafe-inline'; "
            .
            'img-src data:; '
            .
            "object-src 'none'; "
            .
            "base-uri 'none'; "
            .
            "frame-ancestors 'self';"
        );


        header(
            'Referrer-Policy: no-referrer'
        );

        header(
            'X-Content-Type-Options: nosniff'
        );
    }


    send_stored_file(
        $file,
        DAYSECS,
        0,
        $forcedownload,
        $options
    );


    return true;
}

/** Render a persistent fixed banner on every page in the isolated Route Tester session. */
function local_ustar_before_footer_original(): string {
    try {
        if (class_exists('\\local_ustar\\route_tester') && \local_ustar\route_tester::active()) {
            return \local_ustar\route_tester::banner_html();
        }
    } catch (\Throwable $e) {
        // Never break a Moodle page because the optional developer banner failed.
    }
    return '';
}

/**
 * Existing footer output + route sequential navigation.
 */
function local_ustar_before_footer(): string {
    return local_ustar_before_footer_original() . \local_ustar\route_continue::footer_button();
}

/** Enforce configured route review access in native SCORM player and pluginfile requests. */
function local_ustar_after_require_login($courseorid, $autologinguest, $cm, $setwantsurltome, $preventredirect): void {
    global $USER, $SESSION;
    static $checking = false;
    if ($checking || !$cm || empty($cm->id) || empty($USER->id) || is_siteadmin()
            || (defined('CLI_SCRIPT') && CLI_SCRIPT)) { return; }
    $checking = true;
    try {
        $modname = $cm->modname ?? get_coursemodule_from_id(null, (int)$cm->id)->modname;
        if (!\local_ustar\library_runtime::native_allowed((int)$cm->id,(int)$USER->id)) {
            \local_ustar\library_access::fail('Доступ к материалу можно открыть в Библиотеке.');
        }
        if ($modname !== 'scorm') { return; }
        // Remediation has its own independently authorised lifecycle window.
        $launch = $SESSION->ustar_scorm_route ?? [];
        if (($launch['mode'] ?? '') === 'assessment_remediation' && (int)($launch['cmid'] ?? 0) === (int)$cm->id) {
            \local_ustar\assessment_lifecycle::validate_remediation_context((int)$USER->id,$launch);
            return;
        }
        if (\local_ustar\route_point_access::allowed_cmid((int)$USER->id,(int)$cm->id) === false
                && !\local_ustar\library_runtime::independent_native_grant((int)$cm->id,(int)$USER->id)) {
            throw new moodle_exception('Повторный доступ к материалу закрыт. Продолжите обучение в своём маршруте.');
        }
    } finally { $checking = false; }
}
