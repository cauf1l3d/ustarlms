<?php
namespace local_ustar;

defined('MOODLE_INTERNAL') || die();

/** A shared card is a reference. Feed text and files are resolved against current access. */
final class chat_feed_links {
    public const TABLE = 'local_ustar_chat_feed_link';
    public const DEFAULT_CHANNELS = 'ustar_feed_channel_defaults';
    public const PLACEHOLDER = 'Публикация из Ленты';

    public static function validate(int $actor, int $conversation, int $post, bool $auto): void {
        global $DB;
        feed_access::readable($post, $actor, false);
        if (!$auto) {
            return;
        }
        if (!chat_channels::identify($conversation) || !chat_channels::may_publish($actor, $conversation)
                || !$DB->record_exists('local_ustar_feed_posts', ['id' => $post, 'actoruserid' => $actor])) {
            throw new chat_access_exception('Автопубликация в этот канал недоступна.');
        }
        foreach (chat_channels::member_ids($conversation) as $member) {
            if (team_access::active_actor($member) && !self::card($post, $member)) {
                throw new chat_input_error('В канале есть участники вне аудитории публикации.');
            }
        }
    }

    public static function card(int $postid, int $actor): ?array {
        try {
            $post = feed_access::readable($postid, $actor, false);
        } catch (\required_capability_exception | \invalid_parameter_exception $error) {
            return null;
        }
        return self::visible_card($post);
    }

    private static function visible_card(\stdClass $post): array {
        return ['title' => self::PLACEHOLDER, 'text' => shorten_text(trim((string)$post->body), 180),
            'url' => (new \moodle_url('/local/ustar/feed.php', ['postid' => (int)$post->id]))->out(false)];
    }

    /** Input is the already authorized message window. */
    public static function cards(int $actor, array $ids): array {
        global $DB;
        if (!$ids) {
            return [];
        }
        $links = $DB->get_records_list(self::TABLE, 'messageid', $ids, '', 'id,messageid,postid');
        if (!$links) {
            return [];
        }
        $fallback = ['title' => 'Публикация недоступна', 'text' => '', 'url' => ''];
        $posts = [];
        try {
            [$in, $params] = $DB->get_in_or_equal(array_values(array_unique(array_column($links, 'postid'))),
                SQL_PARAMS_NAMED, 'sharedpost');
            $own = feed_access::audience_sql($actor, 'p', $params, 'sharedown', false);
            $source = feed_access::audience_sql($actor, 's', $params, 'sharedsource', false);
            $posts = $DB->get_records_sql("SELECT p.id, p.body FROM {local_ustar_feed_posts} p
                LEFT JOIN {local_ustar_feed_posts} s ON s.id = p.sourcepostid
                WHERE p.id $in AND p.status = 'published' AND $own
                  AND (COALESCE(p.sourcepostid, 0) = 0 OR (s.status = 'published' AND $source
                      AND COALESCE(s.sourcepostid, 0) = 0))", $params);
        } catch (\required_capability_exception $error) {
            // Chat access does not imply feed access.
        }
        $out = [];
        foreach ($links as $link) {
            $post = $posts[$link->postid] ?? null;
            $out[(int)$link->messageid] = $post ? self::visible_card($post) : $fallback;
        }
        return $out;
    }

    public static function publish_to_channels(int $actor, int $post, array $channels): array {
        $result = ['sent' => 0, 'failed' => 0];
        foreach (array_slice(array_unique(array_map('intval', $channels)), 0, 10) as $channel) {
            try {
                communication::send($actor, $channel, '', [], '', 0, 0, $post, true);
                $result['sent']++;
            } catch (\required_capability_exception | \invalid_parameter_exception $error) {
                $result['failed']++;
            }
        }
        return $result;
    }
}
