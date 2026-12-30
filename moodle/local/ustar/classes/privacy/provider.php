<?php
namespace local_ustar\privacy;

defined('MOODLE_INTERNAL') || die();

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_ustar\reward_shop;

/** Privacy requests for the supported USTAR data domains. */
final class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\user_preference_provider {

    private const OWNED_FIELDS = [
        'local_ustar_form_users' => ['userid','formid','answers','submitted'],
        'local_ustar_forms' => ['userid','title','description','questions','status','revision','timecreated'],
        'local_ustar_contributions' => ['userid', 'materialid', 'sourceversion', 'category', 'description', 'status', 'decision', 'coins', 'timecreated', 'timemodified'],
        'local_ustar_brief_reports' => ['userid', 'departmentid', 'weekkey', 'schemajson', 'answersjson', 'submittedat', 'timemodified'],
        'local_ustar_brief_minutes' => ['userid', 'weekkey', 'content', 'timemodified'],
        'local_ustar_meetings' => ['ownerid', 'title', 'agenda', 'roomid', 'startat', 'endat', 'cancelled'],
        'local_ustar_meeting_members' => ['userid', 'meetingid', 'rsvp'],
    ];

    private const PROFILE_EVENTS = ['position_profile_saved', 'position_profile_assigned', 'position_profile_route_changed'];

    public static function get_metadata(collection $collection): collection {
        workplace::metadata($collection);
        $collection->add_database_table(\local_ustar\chat_actions::TABLE, array_fill_keys(
            ['messageid', 'conversationid', 'replyto', 'revision', 'pinned'], 'privacy:metadata:chatfeatures'),
            'privacy:metadata:chatfeatures');
        $collection->add_user_preference(\local_ustar\chat_folders::PREF, 'privacy:metadata:chatfeatures');
        $collection->add_user_preference(\local_ustar\chat_lists::PREF, 'privacy:metadata:chatfeatures');
        $collection->add_user_preference(\local_ustar\webpush::PREFIX . '*', 'privacy:metadata:webpush');
        $collection->add_database_table('local_ustar_pos_profiles', ['usermodified' => 'privacy:metadata:positionprofiles'],
            'privacy:metadata:positionprofiles');
        $collection->add_database_table('local_ustar_pos_profile_users', array_fill_keys(
            ['userid', 'positionid', 'profileid', 'staffassignmentid', 'revision', 'timemodified'], 'privacy:metadata:positionprofiles'),
            'privacy:metadata:positionprofiles');
        foreach (self::OWNED_FIELDS as $table => $fields) {
            $label = $table === 'local_ustar_contributions' ? 'privacy:metadata:contributions' :
                (str_starts_with($table,'local_ustar_form') ? 'privacy:metadata:forms' : 'privacy:metadata:briefing');
            $collection->add_database_table($table, array_fill_keys($fields, $label), $label);
        }
        $collection->add_database_table('local_ustar_route_access', array_fill_keys(
            ['userid','pointid','versionid','studyat','openedat','deadline','closedat','closereason'],
            'privacy:metadata:route_access'), 'privacy:metadata:route_access');
        foreach (['local_ustar_conn_dialogs'=>['userid','identityhash','linkid','linkrevision','revision','phase','payload','expiresat','ratewindow','ratecount','timemodified','authority'],
                'local_ustar_conn_actions'=>['userid','dialogid','revision','intent','payload','summary','status','resultjson','expiresat','timecreated','tokenhash','authority'],
                'local_ustar_conn_updates'=>['userid','identityhash','linkrevision','payloadhash','responsejson','timecreated','eventhash','authority']] as $table=>$fields) {
            $collection->add_database_table($table,array_fill_keys($fields,'privacy:metadata:connect:bot'),'privacy:metadata:connect:bot');
        }
        $collection->add_subsystem_link('core_files',[],'privacy:metadata:connect:bot');
        $collection->add_database_table('local_ustar_conn_links', [
            'userid' => 'privacy:metadata:connect:userid',
            'provider' => 'privacy:metadata:connect:provider',
            'tenant' => 'privacy:metadata:connect:provider',
            'subject' => 'privacy:metadata:connect:subject',
            'identityhash' => 'privacy:metadata:connect:hash',
            'userchannelhash' => 'privacy:metadata:connect:hash',
            'state' => 'privacy:metadata:connect:state',
            'revision' => 'privacy:metadata:connect:state',
            'botinvited' => 'privacy:metadata:connect:state',
            'timecreated' => 'privacy:metadata:connect:time',
            'timemodified' => 'privacy:metadata:connect:time',
        ], 'privacy:metadata:connect');
        $collection->add_database_table('local_ustar_conn_challenges', [
            'userid' => 'privacy:metadata:connect:userid',
            'provider' => 'privacy:metadata:connect:provider',
            'tenant' => 'privacy:metadata:connect:provider',
            'subject' => 'privacy:metadata:connect:subject',
            'expectedsubject' => 'privacy:metadata:connect:subject',
            'issuedby' => 'privacy:metadata:connect:userid',
            'codehash' => 'privacy:metadata:connect:hash',
            'browserhash' => 'privacy:metadata:connect:hash',
            'proofhash' => 'privacy:metadata:connect:hash',
            'timecreated' => 'privacy:metadata:connect:time',
            'expiresat' => 'privacy:metadata:connect:time',
            'confirmedlinkid' => 'privacy:metadata:connect:state',
            'confirmedrevision' => 'privacy:metadata:connect:state',
        ], 'privacy:metadata:connect');
        $collection->add_database_table('local_ustar_conn_proofs', [
            'proofhash' => 'privacy:metadata:connect:hash',
            'challengeid' => 'privacy:metadata:connect:state',
            'timecreated' => 'privacy:metadata:connect:time',
            'expiresat' => 'privacy:metadata:connect:time',
        ], 'privacy:metadata:connect');
        foreach (['local_ustar_conn_launches', 'local_ustar_conn_sessions'] as $table) {
            $fields = [];
            foreach (['userid', 'provider', 'tenant', 'subject', 'keyid', 'identityhash',
                    'timecreated', 'expiresat'] as $field) {
                $fields[$field] = 'privacy:metadata:connect:' . match ($field) {
                    'userid' => 'userid', 'subject' => 'subject', 'identityhash' => 'hash',
                    'timecreated', 'expiresat' => 'time', default => 'provider',
                };
            }
            foreach ($table === 'local_ustar_conn_launches' ? ['noncehash', 'consumedat'] :
                    ['tokenhash', 'browserhash', 'linkid', 'linkrevision', 'revokedat',
                     'scope', 'authdate', 'actorready', 'lastseenat', 'authstamp', 'scopestamp'] as $field) {
                $fields[$field] = 'privacy:metadata:connect:' .
                    (str_ends_with($field, 'hash') || str_ends_with($field, 'stamp') ? 'hash'
                        : (in_array($field, ['authdate', 'lastseenat'], true) ? 'time' : 'state'));
            }
            $collection->add_database_table($table, $fields, 'privacy:metadata:connect');
        }
        $collection->add_database_table('local_ustar_conn_signups', [
            'identityhash' => 'privacy:metadata:connect:hash', 'commandhash' => 'privacy:metadata:connect:hash',
            'payloadhash' => 'privacy:metadata:connect:hash', 'keyid' => 'privacy:metadata:connect:provider',
            'userid' => 'privacy:metadata:connect:userid', 'requestid' => 'privacy:metadata:connect:state',
            'linkid' => 'privacy:metadata:connect:state', 'linkrevision' => 'privacy:metadata:connect:state',
            'timecreated' => 'privacy:metadata:connect:time', 'expiresat' => 'privacy:metadata:connect:time',
        ], 'privacy:metadata:connect');
        $collection->add_database_table('local_ustar_conn_acktokens', [
            'tokenhash' => 'privacy:metadata:connect:hash', 'userid' => 'privacy:metadata:connect:userid',
            'notificationid' => 'privacy:metadata:connect:state', 'deliveryid' => 'privacy:metadata:connect:state',
            'attempt' => 'privacy:metadata:connect:state', 'provider' => 'privacy:metadata:connect:provider',
            'tenant' => 'privacy:metadata:connect:provider', 'subject' => 'privacy:metadata:connect:subject',
            'linkid' => 'privacy:metadata:connect:state', 'linkrevision' => 'privacy:metadata:connect:state',
            'timecreated' => 'privacy:metadata:connect:time', 'expires' => 'privacy:metadata:connect:time',
        ], 'privacy:metadata:connect:acktokens');
        $collection->add_user_preference(\local_ustar\connect\notification_preferences::NAME, 'privacy:metadata:connect:preferences');
        $collection->add_user_preference(\local_ustar\task_workspace\personal_plan::PREF, 'privacy:metadata:workplan');
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:workchat');
        $collection->add_database_table('local_ustar_notify_delivery', [
            'notificationid' => 'privacy:metadata:connect:state', 'channel' => 'privacy:metadata:connect:provider',
            'status' => 'privacy:metadata:connect:state', 'attempts' => 'privacy:metadata:connect:state',
            'providerref' => 'privacy:metadata:connect:state', 'lasterror' => 'privacy:metadata:connect:state',
            'connectversion' => 'privacy:metadata:connect:state', 'connlinkid' => 'privacy:metadata:connect:state',
            'connrevision' => 'privacy:metadata:connect:state', 'connkeyid' => 'privacy:metadata:connect:provider',
            'connleasehash' => 'privacy:metadata:connect:hash', 'connexpires' => 'privacy:metadata:connect:time',
            'connleaseuntil' => 'privacy:metadata:connect:time', 'connbegun' => 'privacy:metadata:connect:time',
            'timecreated' => 'privacy:metadata:connect:time', 'timemodified' => 'privacy:metadata:connect:time',
            'nextattempt' => 'privacy:metadata:connect:time',
        ], 'privacy:metadata:connect');
        foreach (['local_ustar_library_grant'=>['userid','grantedby','revokerid','offerid','source','comment','validfrom','validto','revokedat','refundedat'],
                'local_ustar_library_attempt'=>['userid','assessmentid','versionno','score','passed','answersjson','startedat','submittedat']] as $table=>$fields) {
            $collection->add_database_table($table,array_fill_keys($fields,'privacy:metadata:library'),'privacy:metadata:library');
        }
        foreach ([reward_shop::ORDER=>['userid','offerid','title','price','status','ledgerid',
                    'timecreated','resolvedat','resolvedby','reason'],
                reward_shop::OFFER=>['usermodified','timemodified']] as $table=>$fields) {
            $collection->add_database_table($table, array_fill_keys($fields, 'privacy:metadata:rewardshop'),
                'privacy:metadata:rewardshop');
        }
        return $collection;
    }

    public static function get_contexts_for_userid(int $userid): contextlist {
        $contexts = new contextlist();
        workplace::contexts($contexts, $userid);
        if (\local_ustar\webpush::device_count($userid) > 0) {
            $contexts->add_system_context();
        }
        $contexts->add_from_sql('SELECT DISTINCT contextid FROM {files} WHERE component=:component AND filearea=:area AND userid=:uid',
            ['component'=>'local_ustar','area'=>'connectbotdraft','uid'=>$userid]);
        $contexts->add_from_sql('SELECT c.id FROM {context} c WHERE c.contextlevel = :level
            AND (EXISTS (SELECT l.id FROM {local_ustar_conn_links} l WHERE l.userid = :linkuser)
              OR EXISTS (SELECT x.id FROM {local_ustar_conn_challenges} x WHERE x.userid = :challengeuser OR x.issuedby = :issuer)
              OR EXISTS (SELECT a.id FROM {local_ustar_conn_launches} a WHERE a.userid = :launchuser)
              OR EXISTS (SELECT s.id FROM {local_ustar_conn_sessions} s WHERE s.userid = :sessionuser)
              OR EXISTS (SELECT r.id FROM {local_ustar_conn_signups} r WHERE r.userid = :signupuser)
              OR EXISTS (SELECT a.id FROM {local_ustar_conn_acktokens} a WHERE a.userid = :actionuser)
              OR EXISTS (SELECT p.id FROM {user_preferences} p WHERE p.userid = :prefuser AND p.name = :prefname)
              OR EXISTS (SELECT d.id FROM {local_ustar_notify_delivery} d JOIN {local_ustar_notifications} n
                    ON n.id = d.notificationid WHERE d.connectversion = 1 AND n.userid = :deliveryuser))',
            ['level' => CONTEXT_SYSTEM, 'linkuser' => $userid, 'challengeuser' => $userid, 'issuer' => $userid,
                'launchuser' => $userid, 'sessionuser' => $userid, 'signupuser' => $userid,
                'actionuser' => $userid, 'prefuser' => $userid, 'prefname' => \local_ustar\connect\notification_preferences::NAME, 'deliveryuser' => $userid]);
        $contexts->add_from_sql('SELECT c.id FROM {context} c WHERE c.contextlevel=:level AND EXISTS
            (SELECT a.id FROM {local_ustar_route_access} a WHERE a.userid=:userid)',
            ['level'=>CONTEXT_SYSTEM,'userid'=>$userid]);
        $contexts->add_from_sql('SELECT c.id FROM {context} c WHERE c.contextlevel=:level AND
            (EXISTS (SELECT g.id FROM {local_ustar_library_grant} g WHERE g.userid=:guser OR g.grantedby=:actor OR g.revokerid=:revoker)
             OR EXISTS (SELECT a.id FROM {local_ustar_library_attempt} a WHERE a.userid=:auser))',
            ['level'=>CONTEXT_SYSTEM,'guser'=>$userid,'actor'=>$userid,'revoker'=>$userid,'auser'=>$userid]);
        $contexts->add_from_sql('SELECT c.id FROM {context} c WHERE c.contextlevel=:level AND
            (EXISTS (SELECT o.id FROM {'.reward_shop::ORDER.'} o WHERE o.userid=:owner OR o.resolvedby=:manager)
             OR EXISTS (SELECT a.id FROM {'.reward_shop::OFFER.'} a WHERE a.usermodified=:author))',
            ['level'=>CONTEXT_SYSTEM,'owner'=>$userid,'manager'=>$userid,'author'=>$userid]);
        foreach (self::OWNED_FIELDS as $table => $fields) {
            $column = $fields[0];
            $contexts->add_from_sql("SELECT id FROM {context} WHERE contextlevel = :level AND
                EXISTS (SELECT id FROM {{$table}} WHERE $column = :userid)", ['level' => CONTEXT_SYSTEM, 'userid' => $userid]);
        }
        global $DB;
        [$insql, $events] = $DB->get_in_or_equal(self::PROFILE_EVENTS, SQL_PARAMS_NAMED, 'event');
        $contexts->add_from_sql("SELECT id FROM {context} WHERE contextlevel = :level AND (
            EXISTS (SELECT id FROM {local_ustar_pos_profile_users} WHERE userid = :user)
            OR EXISTS (SELECT id FROM {local_ustar_pos_profiles} WHERE usermodified = :editor)
            OR EXISTS (SELECT id FROM {local_ustar_hr_actions} WHERE action $insql AND (actorid = :actor OR targetuserid = :target)))",
            $events + ['level' => CONTEXT_SYSTEM, 'user' => $userid, 'editor' => $userid, 'actor' => $userid, 'target' => $userid]);
        return $contexts;
    }

    public static function get_users_in_context(userlist $userlist): void {
        if ($userlist->get_context()->contextlevel===CONTEXT_USER) {
            $userlist->add_from_sql('userid','SELECT DISTINCT userid FROM {files} WHERE contextid=:ctx AND component=:component AND filearea=:area',
                ['ctx'=>$userlist->get_context()->id,'component'=>'local_ustar','area'=>'connectbotdraft']);
            return;
        }
        if ($userlist->get_context()->contextlevel !== CONTEXT_SYSTEM) { return; }
        workplace::users($userlist);
        global $DB;
        $userlist->add_from_sql('userid', 'SELECT DISTINCT userid FROM {user_preferences} WHERE ' . $DB->sql_like('name', ':prefix'),
            ['prefix' => $DB->sql_like_escape(\local_ustar\webpush::PREFIX) . '%']);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_ustar_pos_profile_users}', []);
        $userlist->add_from_sql('usermodified', 'SELECT usermodified FROM {local_ustar_pos_profiles} WHERE usermodified > 0', []);
        [$insql, $events] = $DB->get_in_or_equal(self::PROFILE_EVENTS, SQL_PARAMS_NAMED, 'event');
        foreach (['actorid', 'targetuserid'] as $field) {
            $userlist->add_from_sql($field, "SELECT $field FROM {local_ustar_hr_actions} WHERE action $insql AND $field > 0", $events);
        }

        foreach (['local_ustar_conn_links', 'local_ustar_conn_challenges',
                'local_ustar_conn_launches', 'local_ustar_conn_sessions', 'local_ustar_conn_signups', 'local_ustar_conn_acktokens',
                'local_ustar_conn_dialogs','local_ustar_conn_actions','local_ustar_conn_updates','local_ustar_route_access'] as $table) {
            $userlist->add_from_sql('userid', 'SELECT DISTINCT userid FROM {' . $table . '} WHERE userid > 0', []);
        }
        foreach (self::OWNED_FIELDS as $table => $fields) {
            $column = $fields[0];
            $userlist->add_from_sql($column, "SELECT DISTINCT $column FROM {{$table}} WHERE $column > 0", []);
        }
        $userlist->add_from_sql('issuedby', 'SELECT DISTINCT issuedby FROM {local_ustar_conn_challenges} WHERE issuedby > 0', []);
        foreach (['local_ustar_library_grant','local_ustar_library_attempt'] as $table) {
            $userlist->add_from_sql('userid','SELECT DISTINCT userid FROM {'.$table.'} WHERE userid>0',[]);
        }
        foreach (['grantedby','revokerid'] as $field) {
            $userlist->add_from_sql($field,'SELECT DISTINCT '.$field.' FROM {local_ustar_library_grant} WHERE '.$field.'>0',[]);
        }
        foreach ([reward_shop::ORDER=>['userid','resolvedby'], reward_shop::OFFER=>['usermodified']] as $table=>$fields) {
            foreach ($fields as $field) {
                $userlist->add_from_sql($field, 'SELECT DISTINCT '.$field.' FROM {'.$table.'} WHERE '.$field.'>0', []);
            }
        }
        $userlist->add_from_sql('userid', 'SELECT userid FROM {user_preferences} WHERE name = :name',
            ['name' => \local_ustar\connect\notification_preferences::NAME]);
        $userlist->add_from_sql('userid', 'SELECT DISTINCT n.userid FROM {local_ustar_notify_delivery} d
            JOIN {local_ustar_notifications} n ON n.id = d.notificationid WHERE d.connectversion = 1', []);
    }

    public static function export_user_preferences(int $userid): void {
        global $DB;
        workplace::export_preference($userid);
        $pushdevices = \local_ustar\webpush::device_count($userid);
        if ($pushdevices > 0) {
            writer::export_user_preference('local_ustar', 'webpush_devices', $pushdevices,
                get_string('privacy:metadata:webpush', 'local_ustar'));
        }
        $raw = $DB->get_field('user_preferences', 'value', ['userid' => $userid,
            'name' => \local_ustar\connect\notification_preferences::NAME]);
        if ($raw !== false) {
            writer::export_user_preference('local_ustar', 'connect_notifications', $raw,
                get_string('privacy:metadata:connect:preferences', 'local_ustar'));
        }
    }

    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid=(int)$contextlist->get_user()->id;
        $usercontext=\context_user::instance($userid);
        if(in_array($usercontext->id,$contextlist->get_contextids())) {
            $ids=$DB->get_fieldset_sql('SELECT DISTINCT itemid FROM {files} WHERE contextid=:ctx AND component=:component AND filearea=:area',
                ['ctx'=>$usercontext->id,'component'=>'local_ustar','area'=>'connectbotdraft']);
            foreach($ids as $itemid){writer::with_context($usercontext)->export_area_files(['Connect','Drafts',(string)$itemid],'local_ustar','connectbotdraft',(int)$itemid);}
        }
        if (!in_array(\context_system::instance()->id, $contextlist->get_contextids())) { return; }
        $userid = (int)$contextlist->get_user()->id;
        workplace::export($userid);
        [$insql, $events] = $DB->get_in_or_equal(self::PROFILE_EVENTS, SQL_PARAMS_NAMED, 'event');
        $profilelog = $DB->get_records_select('local_ustar_hr_actions', "action $insql AND (actorid = :actor OR targetuserid = :target)",
            $events + ['actor' => $userid, 'target' => $userid], 'id', 'id,action,detailsjson,timecreated');
        writer::with_context(\context_system::instance())->export_data(['Personal development models'], (object)[
            'assignment' => $DB->get_record('local_ustar_pos_profile_users', ['userid' => $userid]) ?: null,
            'edited_models' => array_values($DB->get_records('local_ustar_pos_profiles', ['usermodified' => $userid])),
            'actions' => array_values($profilelog),
        ]);

        foreach (self::OWNED_FIELDS as $table => $fields) {
            $rows = $DB->get_records($table, [$fields[0] => $userid], '', 'id,' . implode(',', $fields));
            if ($rows) {
                if ($table === 'local_ustar_contributions') {
                    foreach ($rows as $row) {
                        writer::with_context(\context_system::instance())->export_area_files(
                            ['USCOIN', (string)$row->id], 'local_ustar', 'initiative', (int)$row->id);
                    }
                }
                $section = str_starts_with($table,'local_ustar_form') ? 'Forms' :
                    ($table === 'local_ustar_contributions' ? 'USCOIN' : 'Briefing');
                writer::with_context(\context_system::instance())->export_data([$section, $table], (object)['rows' => array_values($rows)]);
            }
        }
        writer::with_context(\context_system::instance())->export_data(['Route review access'], (object)[
            'windows'=>array_values($DB->get_records('local_ustar_route_access',['userid'=>$userid]))]);
        // The data subject's grants are distinct from their actions as an issuer/revoker.
        // Do not export another recipient's identity, validity terms or free-text comment.
        $accessactions = [];
        foreach ($DB->get_records_select('local_ustar_library_grant',
                'userid<>:owner AND (grantedby=:actor OR revokerid=:revoker)',
                ['owner'=>$userid,'actor'=>$userid,'revoker'=>$userid], 'id',
                'id,offerid,grantedby,revokerid') as $grant) {
            $accessactions[] = ['id'=>(int)$grant->id, 'offerid'=>(int)$grant->offerid,
                'granted'=>(int)$grant->grantedby === $userid, 'revoked'=>(int)$grant->revokerid === $userid];
        }
        writer::with_context(\context_system::instance())->export_data(['Library'],(object)[
            'access'=>array_values($DB->get_records('local_ustar_library_grant',['userid'=>$userid])),
            'access_actions'=>$accessactions,
            'checks'=>array_values($DB->get_records('local_ustar_library_attempt',['userid'=>$userid]))]);
        writer::with_context(\context_system::instance())->export_data(['Reward shop'], (object)[
            'orders'=>array_values($DB->get_records(reward_shop::ORDER, ['userid'=>$userid], 'id',
                'id,offerid,title,price,status,ledgerid,timecreated,resolvedat,reason')),
            'decisions'=>array_values($DB->get_records(reward_shop::ORDER, ['resolvedby'=>$userid], 'id',
                'id,status,resolvedat,reason')),
            'offers'=>array_values($DB->get_records(reward_shop::OFFER, ['usermodified'=>$userid], 'id',
                'id,title,price,status,timemodified')),
        ]);
        $links = $DB->get_records('local_ustar_conn_links', ['userid' => $userid], 'id',
            'id,provider,tenant,subject,state,revision,botinvited,timecreated,timemodified');
        $challenges = $DB->get_records('local_ustar_conn_challenges', ['userid' => $userid], 'id',
            'id,provider,tenant,subject,expectedsubject,timecreated,expiresat,confirmedlinkid,confirmedrevision');
        $issued = $DB->get_records('local_ustar_conn_challenges', ['issuedby' => $userid], 'id', 'id,timecreated,expiresat');
        $launches = $DB->get_records('local_ustar_conn_launches', ['userid' => $userid], 'id',
            'id,provider,tenant,subject,timecreated,expiresat,consumedat');
        $sessions = $DB->get_records('local_ustar_conn_sessions', ['userid' => $userid], 'id',
            'id,provider,tenant,subject,scope,authdate,actorready,lastseenat,timecreated,expiresat,revokedat');
        $signups = $DB->get_records('local_ustar_conn_signups', ['userid' => $userid], 'id',
            'id,requestid,timecreated,expiresat');
        $deliveries = $DB->get_records_sql('SELECT d.id,d.status,d.attempts,d.providerref,d.lasterror,
                d.timecreated,d.timemodified,d.nextattempt FROM {local_ustar_notify_delivery} d
            JOIN {local_ustar_notifications} n ON n.id = d.notificationid WHERE d.connectversion = 1 AND n.userid = :uid', ['uid' => $userid]);
        $actions = $DB->get_records('local_ustar_conn_acktokens', ['userid' => $userid], 'id',
            'id,notificationid,deliveryid,attempt,provider,tenant,subject,linkid,linkrevision,timecreated,expires');
        // Token/session hashes are security internals, not login credentials to export.
        writer::with_context(\context_system::instance())->export_data(['Connect'], (object)[
            'links' => array_values($links), 'confirmations' => array_values($challenges),
            'issued_invitations' => array_values($issued),
            'launches' => array_values($launches), 'entries' => array_values($sessions),
            'registrations' => array_values($signups),
            'notification_deliveries' => array_values($deliveries),
            'notification_actions' => array_values($actions),
            'bot_dialogs'=>self::bot_export($userid),
        ]);
    }

    public static function delete_data_for_all_users_in_context(\context $context): void {
        if($context->contextlevel===CONTEXT_USER){get_file_storage()->delete_area_files($context->id,'local_ustar','connectbotdraft');}
        if ($context->contextlevel === CONTEXT_SYSTEM) { self::erase(null); }
    }

    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        $ctx=\context_user::instance((int)$contextlist->get_user()->id);
        if(in_array($ctx->id,$contextlist->get_contextids())){get_file_storage()->delete_area_files($ctx->id,'local_ustar','connectbotdraft');}
        if (in_array(\context_system::instance()->id, $contextlist->get_contextids())) {
            self::erase([(int)$contextlist->get_user()->id]);
        }
    }

    public static function delete_data_for_users(approved_userlist $userlist): void {
        if($userlist->get_context()->contextlevel===CONTEXT_USER && in_array((int)$userlist->get_context()->instanceid,$userlist->get_userids())) {
            get_file_storage()->delete_area_files($userlist->get_context()->id,'local_ustar','connectbotdraft');
        }
        if ($userlist->get_context()->contextlevel === CONTEXT_SYSTEM) {
            self::erase(array_map('intval', $userlist->get_userids()));
        }
    }

    private static function erase_library(?array $userids): void {
        global $DB;
        if ($userids===null) {
            $DB->delete_records('local_ustar_library_grant');$DB->delete_records('local_ustar_library_attempt');
            foreach (['local_ustar_library_offer','local_ustar_library_assessment'] as $table) { $DB->set_field($table,'usermodified',0); }
            $DB->delete_records_select('local_ustar_workflow_events','entitytype=:offer OR entitytype=:assessment',
                ['offer'=>'library_offer','assessment'=>'library_assessment']);return;
        }
        foreach ($userids as $userid) {
            $grants=$DB->get_records('local_ustar_library_grant',['userid'=>$userid]);
            // Audit JSON contains target identities; erase those event records along with their access history.
            $grantids=array_map('intval',array_keys($grants));
            foreach ($DB->get_records('local_ustar_workflow_events',['entitytype'=>'library_offer']) as $event) {
                $details=json_decode((string)$event->detailsjson,true);
                if ((int)($details['userid']??0)===$userid || in_array((int)($details['grantid']??0),$grantids,true)) {
                    $DB->delete_records('local_ustar_workflow_events',['id'=>$event->id]);
                }
            }
            $DB->delete_records('local_ustar_library_grant',['userid'=>$userid]);
            $DB->delete_records('local_ustar_library_attempt',['userid'=>$userid]);
            foreach (['grantedby','revokerid'] as $field) { $DB->set_field('local_ustar_library_grant',$field,0,[$field=>$userid]); }
            foreach (['local_ustar_library_offer','local_ustar_library_assessment'] as $table) { $DB->set_field($table,'usermodified',0,['usermodified'=>$userid]); }
            $DB->delete_records_select('local_ustar_workflow_events','(entitytype=:offer OR entitytype=:assessment) AND actorid=:actor',
                ['offer'=>'library_offer','assessment'=>'library_assessment','actor'=>$userid]);
        }
    }

    private static function erase_position_profiles(?array $userids): void {
        global $DB;
        [$insql, $events] = $DB->get_in_or_equal(self::PROFILE_EVENTS, SQL_PARAMS_NAMED, 'event');
        if ($userids === null) {
            $DB->delete_records('local_ustar_pos_profile_users');
            $DB->set_field('local_ustar_pos_profiles', 'usermodified', 0);
            $DB->delete_records_select('local_ustar_hr_actions', "action $insql", $events);
            return;
        }
        foreach ($userids as $userid) {
            $DB->delete_records('local_ustar_pos_profile_users', ['userid' => $userid]);
            $DB->set_field('local_ustar_pos_profiles', 'usermodified', 0, ['usermodified' => $userid]);
            $DB->delete_records_select('local_ustar_hr_actions', "action $insql AND (actorid = :actor OR targetuserid = :target)",
                $events + ['actor' => $userid, 'target' => $userid]);
        }
    }

    private static function erase_briefing(?array $userids): void {
        global $DB;
        if ($userids === null) {
            $DB->delete_records('local_ustar_meeting_members');
            $DB->delete_records('local_ustar_meetings');
            $DB->delete_records('local_ustar_meeting_series');
            get_file_storage()->delete_area_files(\context_system::instance()->id,'local_ustar','initiative');
            $DB->delete_records('local_ustar_form_users');
            $DB->delete_records('local_ustar_forms');
            $DB->delete_records('local_ustar_contributions');
            $DB->delete_records('local_ustar_brief_reports');
            $DB->delete_records('local_ustar_brief_minutes');
            return;
        }
        [$sql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'briefuserid');
        foreach ($DB->get_fieldset_select('local_ustar_contributions','id',"userid $sql",$params) as $itemid) {
            get_file_storage()->delete_area_files(\context_system::instance()->id,'local_ustar','initiative',$itemid);
        }
        // Keep published questions for other respondents, remove creator attribution.
        $DB->set_field_select('local_ustar_forms','userid',0,"userid $sql AND status <> 'draft'",$params);
        $DB->delete_records_select('local_ustar_meeting_members', "meetingid IN
            (SELECT id FROM {local_ustar_meetings} WHERE ownerid $sql)", $params);
        $DB->delete_records_select('local_ustar_meeting_series', "ownerid $sql", $params);
        foreach ($DB->get_records('local_ustar_meeting_series', [], '', 'id,definitionjson') as $series) {
            $data = json_decode($series->definitionjson, true, 512, JSON_THROW_ON_ERROR);
            $remaining = array_values(array_diff($data['participants'], $userids));
            if ($remaining !== $data['participants']) {
                $data['participants'] = $remaining;
                foreach ($userids as $uid) { unset($data['responses'][$uid]); }
                $DB->set_field('local_ustar_meeting_series','definitionjson',json_encode($data,JSON_THROW_ON_ERROR),['id'=>$series->id]);
            }
        }
        foreach (self::OWNED_FIELDS as $table => $fields) {
            $DB->delete_records_select($table, $fields[0] . ' ' . $sql, $params);
        }
    }

    /** Privacy lifecycle is a deliberate erase, never a transfer to another userid. */
    private static function erase(?array $userids): void {
        global $DB;
        if ($userids === []) { return; }
        $factory = \core\lock\lock_config::get_lock_factory('local_ustar');
        $lock = $factory->get_lock('connect-identity', 10);
        if (!$lock) { throw new \moodle_exception('identity_busy', 'local_ustar'); }
        $shoplock = null;
        try {
            $shoplock = $factory->get_lock(reward_shop::LOCK, 10);
            if (!$shoplock) { throw new \moodle_exception('rewardshop_busy', 'local_ustar'); }
            $transaction = $DB->start_delegated_transaction();
            try {
                reward_shop::erase_in_transaction($userids);
                self::erase_library($userids);
                self::erase_briefing($userids);
                self::erase_position_profiles($userids);
                workplace::erase($userids);
                \local_ustar\webpush::erase($userids);
                self::erase_bot($userids);
                if ($userids === null) {
                    $DB->delete_records('local_ustar_workflow_events',['entitytype'=>'route_review_access']);
                    $DB->delete_records('local_ustar_route_access');
                } else {
                    [$accesssql,$accessparams] = $DB->get_in_or_equal($userids,SQL_PARAMS_NAMED,'reviewuser');
                    $DB->delete_records_select('local_ustar_workflow_events','entitytype=:accesskind AND entityid IN
                        (SELECT id FROM {local_ustar_route_access} WHERE userid '.$accesssql.')',
                        $accessparams+['accesskind'=>'route_review_access']);
                    $DB->delete_records_select('local_ustar_route_access','userid '.$accesssql,$accessparams);
                }

                if ($userids === null) {
                    $DB->delete_records('local_ustar_conn_acktokens');
                    $DB->delete_records('local_ustar_notify_delivery', ['connectversion' => 1]);
                    $DB->delete_records('user_preferences', ['name' => \local_ustar\connect\notification_preferences::NAME]);
                    $DB->set_field('local_ustar_conn_proofs', 'challengeid', 0);
                    foreach (['local_ustar_conn_signups', 'local_ustar_conn_sessions', 'local_ustar_conn_launches',
                            'local_ustar_conn_challenges', 'local_ustar_conn_links'] as $table) {
                        $DB->delete_records($table);
                    }
                } else {
                    [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
                    $DB->delete_records_select('local_ustar_conn_acktokens', 'userid ' . $insql, $params);
                    $DB->delete_records_select('local_ustar_notify_delivery', 'connectversion = 1 AND notificationid IN
                        (SELECT id FROM {local_ustar_notifications} WHERE userid ' . $insql . ')', $params);
                    $DB->delete_records_select('user_preferences', 'name = :prefname AND userid ' . $insql,
                        $params + ['prefname' => \local_ustar\connect\notification_preferences::NAME]);
                    // Detach identity now; keep the opaque replay guard until
                    // its original expiry so erasure cannot resurrect a proof.
                    $DB->set_field_select('local_ustar_conn_proofs', 'challengeid', 0, 'challengeid IN
                        (SELECT id FROM {local_ustar_conn_challenges} WHERE userid ' . $insql . ')', $params);
                    $DB->delete_records_select('local_ustar_conn_challenges', 'userid ' . $insql, $params);
                    $DB->set_field_select('local_ustar_conn_challenges', 'expiresat', 0, 'issuedby ' . $insql
                        . ' AND confirmedlinkid = 0', $params);
                    $DB->set_field_select('local_ustar_conn_challenges', 'issuedby', 0, 'issuedby ' . $insql, $params);
                    $DB->delete_records_select('local_ustar_conn_signups', 'userid ' . $insql, $params);
                    // Also erase pre-link temporary entries for this verified identity.
                    foreach (['local_ustar_conn_sessions', 'local_ustar_conn_launches'] as $table) {
                        $DB->delete_records_select($table, 'identityhash IN
                            (SELECT identityhash FROM {local_ustar_conn_links} WHERE userid ' . $insql . ')', $params);
                        $DB->delete_records_select($table, 'userid ' . $insql, $params);
                    }
                    $DB->delete_records_select('local_ustar_conn_links', 'userid ' . $insql, $params);
                }
                $transaction->allow_commit();
            } catch (\Throwable $error) {
                $transaction->rollback($error);
            }
        } finally {
            $shoplock?->release();
            $lock->release();
        }
    }

    private static function bot_dialogs(int $userid): array {
        global $DB;
        return $DB->get_records_sql('SELECT d.* FROM {local_ustar_conn_dialogs} d WHERE d.userid=:owner OR d.identityhash IN
            (SELECT identityhash FROM {local_ustar_conn_links} WHERE userid=:linked)', ['owner'=>$userid,'linked'=>$userid]);
    }
    private static function bot_export(int $userid): array {
        global $DB;
        $dialogs=self::bot_dialogs($userid);$out=[];
        foreach($dialogs as $d) {
            $actions=$DB->get_records('local_ustar_conn_actions',['dialogid'=>$d->id],'id','id,intent,payload,summary,status,expiresat,timecreated');
            $item=['phase'=>$d->phase,'draft'=>json_decode($d->payload,true),'expires'=>$d->expiresat,'actions'=>array_values($actions)];
            // Action/file handles are execution internals, never portable credentials in an export.
            $clean=preg_replace('/(?:cb4|bf4)_[A-Za-z0-9_-]{43}/','[redacted-action]',json_encode($item,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            $out[]=json_decode($clean,true,64,JSON_THROW_ON_ERROR);
        }
        return $out;
    }
    private static function erase_bot(?array $userids): void {
        global $DB;
        if($userids===null) {
            foreach(['local_ustar_conn_actions','local_ustar_conn_updates','local_ustar_conn_dialogs'] as $table){$DB->delete_records($table);}
            return;
        }
        foreach($userids as $userid) {
            $dialogs=self::bot_dialogs((int)$userid);
            foreach($dialogs as $d) {
                $DB->delete_records('local_ustar_conn_actions',['dialogid'=>$d->id]);
                $DB->delete_records('local_ustar_conn_updates',['identityhash'=>$d->identityhash]);
                $DB->delete_records('local_ustar_conn_dialogs',['id'=>$d->id]);
            }
            $DB->delete_records('local_ustar_conn_actions',['userid'=>$userid]);
            $DB->delete_records('local_ustar_conn_updates',['userid'=>$userid]);
        }
    }
}
