<?php
namespace local_ustar\privacy;

use core_message\api as messaging;
use core_privacy\local\request\{contextlist, userlist, writer};
use local_ustar\{chat_actions, chat_avatars, chat_channels, chat_feed_links, chat_files, chat_folders, chat_lists, chat_preferences, chat_reactions};
use local_ustar\task_workspace\{discussion, personal_plan, projects, task_people};

defined('MOODLE_INTERNAL') || die();

/** Core's per-user message export follows membership. Task discussions use current task access instead. */
final class workplace {
    /** Select native conversation IDs without including ordinary groups or course chats. */
    private static function discussions(): array {
        return [
            'SELECT id FROM {message_conversations}
              WHERE component IS NULL AND itemtype IN (:workmarker,:channelmarker) AND contextid = :workcontext
                    AND type = :worktype AND enabled = :workenabled',
            ['workmarker' => discussion::ITEMTYPE, 'channelmarker' => chat_channels::MARKER, 'workcontext' => \context_system::instance()->id,
                'worktype' => messaging::MESSAGE_CONVERSATION_TYPE_GROUP, 'workenabled' => messaging::MESSAGE_CONVERSATION_DISABLED],
        ];
    }

    private static function files(): array {
        return ["contextid = :filecontext AND component = 'local_ustar' AND filearea IN (:chatarea,:avatararea) AND filename <> '.'",
            ['filecontext' => \context_system::instance()->id, 'chatarea' => chat_files::AREA, 'avatararea' => chat_avatars::AREA]];
    }

    private const PERSONAL_ROLES = [
        projects::TABLE => 'ownerid',
        projects::MEMBERS => 'userid',
        task_people::TABLE => 'userid',
        chat_channels::MEMBERS => 'userid',
        chat_reactions::TABLE => 'userid',
    ];

    private static function chat_prefs_sql(): array {
        global $DB;
        return [
            '(name IN (:presence,:defaults) OR ' . $DB->sql_like('name', ':taskmuteprefix') . ' OR '
                . $DB->sql_like('name', ':channelcreatedprefix') . ')',
            ['presence' => chat_preferences::PRESENCE, 'defaults' => chat_feed_links::DEFAULT_CHANNELS,
                'taskmuteprefix' => $DB->sql_like_escape(chat_preferences::TASK_MUTE) . '%',
                'channelcreatedprefix' => $DB->sql_like_escape(chat_channels::CREATE_PREFIX) . '%'],
        ];
    }

    public static function metadata(\core_privacy\local\metadata\collection $collection): void {
        foreach ([chat_channels::MEMBERS => ['conversationid', 'userid', 'role'],
                chat_reactions::TABLE => ['messageid', 'userid', 'reaction'],
                chat_feed_links::TABLE => ['messageid', 'postid', 'autochannelid']] as $table => $fields) {
            $collection->add_database_table($table, array_fill_keys($fields, 'privacy:metadata:chatfeatures'),
                'privacy:metadata:chatfeatures');
        }
        foreach ([chat_preferences::PRESENCE, chat_feed_links::DEFAULT_CHANNELS, chat_preferences::TASK_MUTE . '*',
                chat_channels::CREATE_PREFIX . '*'] as $pref) {
            $collection->add_user_preference($pref, 'privacy:metadata:chatfeatures');
        }
        foreach ([projects::TABLE => ['ownerid', 'title', 'description', 'startdate', 'enddate'],
                projects::MEMBERS => ['userid', 'projectid', 'role'],
                task_people::TABLE => ['userid', 'taskid', 'role'],
                'local_ustar_task_series' => ['workspacejson']] as $table => $fields) {
            $collection->add_database_table($table, array_fill_keys($fields, 'privacy:metadata:workprojects'),
                'privacy:metadata:workprojects');
        }
    }

    public static function contexts(contextlist $contexts, int $userid): void {
        foreach (self::PERSONAL_ROLES as $table => $field) {
            $contexts->add_from_sql("SELECT c.id FROM {context} c WHERE c.contextlevel = :level
                AND EXISTS (SELECT 1 FROM {{$table}} WHERE $field = :userid)",
                ['level' => CONTEXT_SYSTEM, 'userid' => $userid]);
        }
        [$prefsql, $prefs] = self::chat_prefs_sql();
        $contexts->add_from_sql("SELECT c.id FROM {context} c WHERE c.contextlevel = :level
            AND EXISTS (SELECT 1 FROM {user_preferences} WHERE userid = :userid AND $prefsql)",
            $prefs + ['level' => CONTEXT_SYSTEM, 'userid' => $userid]);
        [$threads, $params] = self::discussions();
        [$files, $fileparams] = self::files();
        $contexts->add_from_sql("SELECT c.id FROM {context} c WHERE c.contextlevel = :worklevel AND (
              EXISTS (SELECT 1 FROM {messages} m WHERE m.conversationid IN ($threads) AND m.useridfrom = :author)
           OR EXISTS (SELECT 1 FROM {files} WHERE $files AND userid = :uploader)
           OR EXISTS (SELECT 1 FROM {user_preferences} WHERE name IN (:planpref,:folderpref,:pinpref) AND userid = :planner))",
            $params + $fileparams + ['worklevel' => CONTEXT_SYSTEM, 'author' => $userid, 'uploader' => $userid,
                'planpref' => personal_plan::PREF, 'folderpref' => chat_folders::PREF, 'pinpref' => chat_lists::PREF, 'planner' => $userid]);
        $contexts->add_from_sql("SELECT c.id FROM {context} c WHERE c.contextlevel = :level AND
              EXISTS (SELECT 1 FROM {local_ustar_chat_message} e JOIN {messages} m ON m.id = e.messageid
                WHERE m.useridfrom = :author)", ['level' => CONTEXT_SYSTEM, 'author' => $userid]);
        $contexts->add_from_sql("SELECT c.id FROM {context} c WHERE c.contextlevel = :worklevel AND
              EXISTS (SELECT 1 FROM {message_user_actions} a
                JOIN {messages} m ON m.id = a.messageid WHERE m.conversationid IN ($threads) AND a.userid = :reader)",
            $params + ['worklevel' => CONTEXT_SYSTEM, 'reader' => $userid]);
    }

    public static function users(userlist $users): void {
        foreach (self::PERSONAL_ROLES as $table => $field) {
            $users->add_from_sql('userid', "SELECT DISTINCT $field AS userid FROM {{$table}} WHERE $field > 0", []);
        }
        [$threads, $params] = self::discussions();
        [$files, $fileparams] = self::files();
        $users->add_from_sql('userid', "SELECT DISTINCT useridfrom AS userid FROM {messages}
            WHERE conversationid IN ($threads) AND useridfrom > 0", $params);
        $users->add_from_sql('userid', "SELECT DISTINCT a.userid FROM {message_user_actions} a
            JOIN {messages} m ON m.id = a.messageid WHERE m.conversationid IN ($threads) AND a.userid > 0", $params);
        $users->add_from_sql('userid', "SELECT DISTINCT userid FROM {files} WHERE $files AND userid > 0", $fileparams);
        $users->add_from_sql('userid', 'SELECT userid FROM {user_preferences} WHERE name IN (:preference,:folders,:pins)', ['preference' => personal_plan::PREF, 'folders' => chat_folders::PREF, 'pins' => chat_lists::PREF]);
        [$prefsql, $prefs] = self::chat_prefs_sql();
        $users->add_from_sql('userid', "SELECT DISTINCT userid FROM {user_preferences} WHERE $prefsql", $prefs);
        $users->add_from_sql('userid', 'SELECT DISTINCT m.useridfrom AS userid FROM {local_ustar_chat_message} e
            JOIN {messages} m ON m.id = e.messageid WHERE m.useridfrom > 0', []);
    }

    public static function export_preference(int $userid): void {
        global $DB;
        [$prefsql, $prefs] = self::chat_prefs_sql();
        foreach ($DB->get_records_select('user_preferences', "userid = :viewer AND $prefsql",
                $prefs + ['viewer' => $userid], '', 'id,name,value') as $pref) {
            writer::export_user_preference('local_ustar', $pref->name, $pref->value,
                get_string('privacy:metadata:chatfeatures', 'local_ustar'));
        }
        foreach ([personal_plan::PREF => 'privacy:metadata:workplan', chat_folders::PREF => 'privacy:metadata:chatfeatures',
                chat_lists::PREF => 'privacy:metadata:chatfeatures'] as $name => $label) {
            $raw = $DB->get_field('user_preferences', 'value', ['userid' => $userid, 'name' => $name]);
            if ($raw !== false) {
                writer::export_user_preference('local_ustar', $name, $raw, get_string($label, 'local_ustar'));
            }
        }
    }

    public static function export(int $userid): void {
        global $DB;
        $context = \context_system::instance();
        [$threads, $params] = self::discussions();
        [$files, $fileparams] = self::files();
        $data = writer::with_context($context);
        foreach (self::PERSONAL_ROLES as $table => $field) {
            $records = $DB->get_recordset($table, [$field => $userid], 'id ASC');
            try {
                foreach ($records as $record) {
                    $data->export_data(['Workplace', $table, (string)$record->id], $record);
                }
            } finally {
                $records->close();
            }
        }
        $messages = $DB->get_recordset_sql("SELECT m.id, m.conversationid, c.itemtype, c.itemid AS taskid, m.timecreated, m.fullmessage AS text
            FROM {messages} m JOIN {message_conversations} c ON c.id = m.conversationid
            WHERE m.conversationid IN ($threads) AND m.useridfrom = :actor ORDER BY m.id",
            $params + ['actor' => $userid]);
        try {
            foreach ($messages as $message) {
                $channel = ($message->itemtype ?? null) === chat_channels::MARKER;
                $data->export_data([$channel ? 'Channels' : 'Task discussions',
                    (string)($channel ? $message->conversationid : $message->taskid), (string)$message->id], $message);
            }
        } finally {
            $messages->close();
        }
        $entries = $DB->get_recordset_sql("SELECT DISTINCT itemid, filearea FROM {files} WHERE $files AND userid = :actor",
            $fileparams + ['actor' => $userid]);
        try {
            foreach ($entries as $entry) {
                $label = $entry->filearea === chat_files::AREA ? 'Chat attachments' : 'Chat avatars';
                $data->export_area_files([$label, (string)$entry->itemid], 'local_ustar', $entry->filearea, (int)$entry->itemid);
            }
        } finally {
            $entries->close();
        }
        $meta = $DB->get_records_sql("SELECT e.messageid, e.replyto, e.revision, e.pinned
            FROM {local_ustar_chat_message} e JOIN {messages} m ON m.id = e.messageid WHERE m.useridfrom = :actor",
            ['actor' => $userid]);
        $shares = $DB->get_records_sql('SELECT l.messageid, l.postid, l.autochannelid
            FROM {' . chat_feed_links::TABLE . '} l JOIN {messages} m ON m.id = l.messageid WHERE m.useridfrom = :author',
            ['author' => $userid]);
        if ($meta || $shares) {
            $data->export_data(['Chat message metadata'],
                (object)['messages' => array_values($meta), 'feedlinks' => array_values($shares)]);
        }
    }

    /** Remove grants and unlink owned projects without erasing other people's tasks. */
    private static function erase_project_data(?array $userids): void {
        global $DB;
        if ($userids === null) {
            $DB->set_field('local_ustar_task_meta', 'projectid', 0);
            $DB->set_field('local_ustar_task_series', 'workspacejson', null);
            $DB->delete_records(task_people::TABLE);
            $DB->delete_records(projects::MEMBERS);
            $DB->delete_records(projects::TABLE);
            return;
        }
        [$ids, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'workplaceprivacy');
        $owned = array_map('intval', $DB->get_fieldset_select(projects::TABLE, 'id', "ownerid $ids", $params));
        if ($owned) {
            [$projects, $projectparams] = $DB->get_in_or_equal($owned, SQL_PARAMS_NAMED, 'ownedproject');
            $DB->set_field_select('local_ustar_task_meta', 'projectid', 0, "projectid $projects", $projectparams);
            $DB->delete_records_select(projects::MEMBERS, "projectid $projects", $projectparams);
            $DB->delete_records_select(projects::TABLE, "id $projects", $projectparams);
        }
        $DB->delete_records_select(task_people::TABLE, "userid $ids", $params);
        $DB->delete_records_select(projects::MEMBERS, "userid $ids", $params);
        $records = $DB->get_recordset_select('local_ustar_task_series', 'workspacejson IS NOT NULL', [], 'id', 'id,workspacejson');
        try {
            foreach ($records as $record) {
                $workspace = json_decode($record->workspacejson, true, 512, JSON_THROW_ON_ERROR);
                $people = array_diff_key($workspace['people'] ?? [], array_flip($userids));
                $projectid = (int)($workspace['meta']['projectid'] ?? 0);
                if ($people !== ($workspace['people'] ?? []) || in_array($projectid, $owned, true)) {
                    $workspace['people'] = $people;
                    if (in_array($projectid, $owned, true)) {
                        $workspace['meta']['projectid'] = 0;
                    }
                    $DB->set_field('local_ustar_task_series', 'workspacejson',
                        json_encode($workspace, JSON_THROW_ON_ERROR), ['id' => $record->id]);
                }
            }
        } finally {
            $records->close();
        }
    }

    /** Called inside the privacy provider's transaction. Moodle owns physical file reclamation. */
    public static function erase(?array $userids): void {
        global $DB;
        self::erase_project_data($userids);
        $contextid = \context_system::instance()->id;
        [$threads, $params] = self::discussions();
        $messageids = "SELECT id FROM {messages} WHERE conversationid IN ($threads)";
        $storage = get_file_storage();
        [$prefsql, $prefs] = self::chat_prefs_sql();
        if ($userids === null) {
            $DB->delete_records_select('user_preferences', $prefsql, $prefs);
            $DB->delete_records(chat_feed_links::TABLE);
            $DB->delete_records(chat_reactions::TABLE);
            $DB->delete_records(chat_channels::MEMBERS);
            $DB->delete_records_select('message_conversation_actions', "conversationid IN ($threads)", $params);
            $DB->delete_records(chat_actions::TABLE);
            $DB->delete_records_list('user_preferences', 'name', [chat_folders::PREF, chat_lists::PREF]);
            $storage->delete_area_files($contextid, 'local_ustar', chat_avatars::AREA);
            $DB->delete_records_select('message_user_actions', "messageid IN ($messageids)", $params);
            $DB->delete_records_select('messages', "conversationid IN ($threads)", $params);
            $DB->delete_records_select('message_conversations', "id IN ($threads)", $params);
            $DB->delete_records('user_preferences', ['name' => personal_plan::PREF]);
            $storage->delete_area_files($contextid, 'local_ustar', chat_files::AREA);
            return;
        }
        [$users, $userparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'privateuser');
        $authored = "SELECT id FROM {messages} WHERE useridfrom $users";
        $DB->delete_records_select('user_preferences', "userid $users AND $prefsql", $userparams + $prefs);
        $DB->delete_records_select(chat_feed_links::TABLE, "messageid IN ($authored)", $userparams);
        $DB->delete_records_select(chat_reactions::TABLE, "messageid IN ($authored)", $userparams);
        $DB->delete_records_select(chat_reactions::TABLE, "userid $users", $userparams);
        $DB->delete_records_select(chat_channels::MEMBERS, "userid $users", $userparams);
        $DB->set_field_select('message_conversations', 'itemid', 0, "itemtype = :channelmarker AND itemid $users",
            ['channelmarker' => chat_channels::MARKER] + $userparams);
        $DB->delete_records_select('message_conversation_actions', "conversationid IN ($threads) AND userid $users",
            $params + $userparams);
        $DB->delete_records_select(chat_actions::TABLE, "messageid IN ($authored)
            OR NOT EXISTS (SELECT 1 FROM {messages} m WHERE m.id = {local_ustar_chat_message}.messageid)", $userparams);
        $DB->set_field_select(chat_actions::TABLE, 'replyto', 0, "replyto IN ($authored)
            OR (replyto > 0 AND NOT EXISTS (SELECT 1 FROM {messages} m WHERE m.id = {local_ustar_chat_message}.replyto))", $userparams);
        $DB->delete_records_select('user_preferences', "name IN (:folderpref,:pinpref) AND userid $users",
            $userparams + ['folderpref' => chat_folders::PREF, 'pinpref' => chat_lists::PREF]);
        $DB->delete_records_select('message_user_actions', "userid $users AND messageid IN ($messageids)", $params + $userparams);
        $DB->delete_records_select('message_user_actions', "messageid IN ($messageids AND useridfrom $users)", $params + $userparams);
        $DB->delete_records_select('messages', "conversationid IN ($threads) AND useridfrom $users", $params + $userparams);
        $DB->delete_records_select('user_preferences', "name = :planpref AND userid $users", ['planpref' => personal_plan::PREF] + $userparams);
        [$filewhere, $fileparams] = self::files();
        $records = $DB->get_recordset_select('files', "$filewhere AND userid $users", $fileparams + $userparams, '', 'id');
        try {
            foreach ($records as $file) {
                $stored = $storage->get_file_by_id((int)$file->id);
                if ($stored) {
                    $stored->delete();
                }
            }
        } finally {
            $records->close();
        }
    }
}
