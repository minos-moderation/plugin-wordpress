<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * The one adapter between the moderation logic and WordPress.
 *
 * Every WordPress function the submission, the receiver, the verdicts and the sweeper call
 * goes through here, so the list of platform touch points is this file, and the tests run
 * the real logic against hand-written stubs of these functions (`tests/stubs/`). The hook
 * wiring (`Plugin`) and the admin screens (`Admin\`) are WordPress glue and call it
 * directly. Every function used here was checked against the WordPress 6.0 and 7.1 sources,
 * and runs on a real WordPress 6.0 and the latest in the integration suite (`tests/Integration/`).
 */
class Platform
{
    /**
     * Whose sites {@see eachSite} goes through: the current one; every one of the current
     * network (the plugin is deactivated network-wide); every one of the installation (its
     * files are deleted, which no network keeps).
     */
    public const THIS_SITE = 'site';
    public const NETWORK = 'network';
    public const EVERY_SITE = 'every';

    /** How many sites {@see eachSite} reads at once. */
    private const SITES_PAGE = 100;

    /** @var callable():int */
    private $clock;

    /**
     * @param callable():int|null $clock The clock, in unix seconds; `time()` by default. Tests
     *     pass a fixed one.
     */
    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock ?? 'time';
    }

    /**
     * The current time.
     *
     * @return int Unix seconds.
     */
    public function now(): int
    {
        return (int)call_user_func($this->clock);
    }

    /**
     * Reads an option.
     *
     * @param string $name    The option.
     * @param mixed  $default What a missing option reads as.
     * @return mixed The value.
     */
    public function option(string $name, $default = false)
    {
        return get_option($name, $default);
    }

    /**
     * Writes an option.
     *
     * @param string $name     The option.
     * @param mixed  $value    The value.
     * @param bool   $autoload Whether WordPress loads it on every request (only when created).
     * @return void
     */
    public function saveOption(string $name, $value, bool $autoload = false): void
    {
        update_option($name, $value, $autoload);
    }

    /**
     * Reads an option as the database holds it now, past every cache and every filter:
     * another process may have changed or deleted it a moment ago.
     *
     * @param string $name The option.
     * @return mixed The value, or null when there is no such option.
     * @throws \RuntimeException When the database did not answer: that is not a missing option.
     */
    public function storedOption(string $name)
    {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name));
        if ($value === null && (string)$wpdb->last_error !== '') {
            throw new \RuntimeException('The option ' . $name . ' was not read.');
        }
        return $value === null ? null : maybe_unserialize($value);
    }

    /**
     * {@see storedOption} of every option whose name starts so, in the order they were created.
     *
     * @param string $prefix The start of the names.
     * @return array<string,mixed> Name → value.
     * @throws \RuntimeException When the database did not answer.
     */
    public function storedOptions(string $prefix): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id",
            $wpdb->esc_like($prefix) . '%'
        ), ARRAY_A);
        if ((string)$wpdb->last_error !== '') {
            throw new \RuntimeException('The options ' . $prefix . '… were not read.');
        }
        $options = [];
        foreach ((array)$rows as $row) {
            $options[(string)$row['option_name']] = maybe_unserialize($row['option_value']);
        }
        return $options;
    }

    /**
     * Creates an option, never autoloaded, unless there is one: of two processes that try at
     * once, one does (`option_name` is a unique key; core's own update lock does the same).
     *
     * @param string $name  The option.
     * @param mixed  $value The value.
     * @return bool Whether this call created it.
     * @throws \RuntimeException When the database refused.
     */
    public function insertOption(string $name, $value): bool
    {
        global $wpdb;
        $rows = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name, maybe_serialize($value)
        ));
        return $this->written($name, $rows);
    }

    /**
     * Replaces an option's value in one conditional `UPDATE`: only while it still holds the
     * value the caller read. It never creates one.
     *
     * The database compares text by the column's collation, which may ignore case, so the two
     * values must differ in more than that ({@see ReportQueue::change} gives each a token).
     *
     * @param string $name The option.
     * @param mixed  $old  The value {@see storedOption} answered.
     * @param mixed  $new  The new one.
     * @return bool Whether this call replaced it.
     * @throws \RuntimeException When the database refused.
     */
    public function swapOption(string $name, $old, $new): bool
    {
        global $wpdb;
        return $this->written($name, $wpdb->update($wpdb->options, ['option_value' => maybe_serialize($new)],
            ['option_name' => $name, 'option_value' => maybe_serialize($old)]));
    }

    /**
     * Deletes an option, in one statement, only while it still holds the value the caller read.
     *
     * @param string $name The option.
     * @param mixed  $old  The value {@see storedOption} answered.
     * @return bool Whether this call deleted it.
     * @throws \RuntimeException When the database refused.
     */
    public function deleteOptionIf(string $name, $old): bool
    {
        global $wpdb;
        return $this->written($name, $wpdb->delete($wpdb->options,
            ['option_name' => $name, 'option_value' => maybe_serialize($old)]));
    }

    /**
     * What a write of its own to the options table did; WordPress's copy of it goes.
     *
     * @param string    $name The option.
     * @param int|false $rows What `$wpdb` answered: how many rows changed, or a refusal.
     * @return bool Whether a row changed.
     * @throws \RuntimeException When the database refused.
     */
    private function written(string $name, $rows): bool
    {
        $this->forgetCachedOptions([$name]);
        if ($rows === false) {
            throw new \RuntimeException('The option ' . $name . ' was not written.');
        }
        return $rows > 0;
    }

    /**
     * Makes the next {@see option} of these names read the database. WordPress keeps the
     * options a request read before, so a long WP-Cron run would not see what another request
     * changed since. The filters another plugin puts on an option still apply.
     *
     * @param array<int,string> $names      The options.
     * @param bool              $autoloaded Whether one of them may be loaded on every request:
     *     those are cached together.
     * @return void
     */
    public function forgetCachedOptions(array $names, bool $autoloaded = false): void
    {
        foreach (array_merge($autoloaded ? ['alloptions'] : [], ['notoptions'], $names) as $key) {
            wp_cache_delete($key, 'options');
        }
    }

    /**
     * Creates an option unless it exists; used to create the secrets non-autoloaded.
     *
     * @param string $name  The option.
     * @param mixed  $value The value.
     * @return void
     */
    public function addOption(string $name, $value): void
    {
        add_option($name, $value, '', false);
    }

    /**
     * Deletes an option.
     *
     * @param string $name The option.
     * @return void
     */
    public function deleteOption(string $name): void
    {
        delete_option($name);
    }

    /**
     * A comment.
     *
     * @param int $id The comment id.
     * @return object|null The `WP_Comment`, or null when there is none.
     */
    public function comment(int $id): ?object
    {
        $comment = get_comment($id);
        return is_object($comment) ? $comment : null;
    }

    /**
     * One comment meta value.
     *
     * @param int    $id  The comment id.
     * @param string $key The meta key.
     * @return string The value, or '' when it is not set.
     */
    public function meta(int $id, string $key): string
    {
        $value = get_comment_meta($id, $key, true);
        return is_scalar($value) ? (string)$value : '';
    }

    /**
     * Sets a comment meta value, or throws. WordPress unslashes what it is given, hence the
     * slash: without it a backslash in a stored original would be lost.
     *
     * `update_comment_meta` answers `false` both when the database refused the write (wpdb
     * answers `false`, no exception) and when the stored value already was this one, so a
     * `false` is read back: only a value that is not stored is a failure. A failure throws,
     * so the step that wrote it fails like any other ({@see Outcome::failed}): the webhook
     * answers `500` instead of `200` for a verdict it did not record (shared rule F10), and
     * the sweep or the retry repeats its step.
     *
     * @param int        $id    The comment id.
     * @param string     $key   The meta key.
     * @param string|int $value The value.
     * @return void
     * @throws \RuntimeException When the value is not stored. Its message names the key only.
     */
    public function setMeta(int $id, string $key, $value): void
    {
        $value = (string)$value;
        if (update_comment_meta($id, $key, wp_slash($value)) !== false || $this->meta($id, $key) === $value) {
            return;
        }
        throw new \RuntimeException('The comment meta ' . $key . ' was not stored.');
    }

    /**
     * Removes a comment meta value.
     *
     * @param int    $id  The comment id.
     * @param string $key The meta key.
     * @return void
     */
    public function deleteMeta(int $id, string $key): void
    {
        delete_comment_meta($id, $key);
    }

    /**
     * Writes a comment meta value over the one the caller read, in one conditional `UPDATE`. A
     * value another process changed or removed meanwhile stays so: unlike
     * `update_comment_meta` with a previous value, it never adds a row.
     *
     * @param int    $id    The comment id.
     * @param string $key   The meta key.
     * @param string $value The new value.
     * @param string $old   The value as the database holds it.
     * @return bool Whether this call replaced it.
     * @throws \RuntimeException When the database refused.
     */
    public function replaceMeta(int $id, string $key, string $value, string $old): bool
    {
        global $wpdb;
        return $this->metaWritten($id, $key, $wpdb->update($wpdb->commentmeta, ['meta_value' => $value],
            ['comment_id' => $id, 'meta_key' => $key, 'meta_value' => $old]));
    }

    /**
     * Removes a comment meta value in one statement, only while it is the one the caller read.
     *
     * @param int    $id  The comment id.
     * @param string $key The meta key.
     * @param string $old The value as the database holds it.
     * @return bool Whether this call removed it.
     * @throws \RuntimeException When the database refused.
     */
    public function removeMeta(int $id, string $key, string $old): bool
    {
        global $wpdb;
        return $this->metaWritten($id, $key, $wpdb->delete($wpdb->commentmeta,
            ['comment_id' => $id, 'meta_key' => $key, 'meta_value' => $old]));
    }

    /**
     * What a write of its own to the comment meta did; WordPress's copy of it goes.
     *
     * @param int       $id   The comment id.
     * @param string    $key  The meta key.
     * @param int|false $rows What `$wpdb` answered: how many rows changed, or a refusal.
     * @return bool Whether a row changed.
     * @throws \RuntimeException When the database refused. Its message names the key only.
     */
    private function metaWritten(int $id, string $key, $rows): bool
    {
        wp_cache_delete($id, 'comment_meta');
        if ($rows === false) {
            throw new \RuntimeException('The comment meta ' . $key . ' was not written.');
        }
        return $rows > 0;
    }

    /**
     * Makes the next {@see comment} and {@see meta} of a comment read the database: another
     * process may have changed or deleted it since this one read it.
     *
     * @param int $id The comment id.
     * @return void
     */
    public function forgetCachedComment(int $id): void
    {
        wp_cache_delete($id, 'comment');
        wp_cache_delete($id, 'comment_meta');
    }

    /**
     * The marks {@see Retention} has something to do with, oldest first: handed over before a
     * moment, dated after another, or without a date ({@see RelayedMark}). Read from the meta
     * table itself, as it holds them: whatever the value is, for each row of a comment, and also
     * when the comment is gone. The database reads the digits a value starts with as its number.
     *
     * @param int $before Unix seconds: a mark from before it has ended.
     * @param int $after  Unix seconds: a mark from after it has no date a clock could have given.
     * @param int $limit  The most to return.
     * @return array<int,array{id:int,mark:string}> The comments' ids and the values.
     * @throws \RuntimeException When the database did not answer.
     */
    public function relayedMarks(int $before, int $after, int $limit): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT comment_id, meta_value FROM {$wpdb->commentmeta} WHERE meta_key = %s
                AND (meta_value NOT REGEXP %s OR CAST(meta_value AS SIGNED) < %d OR CAST(meta_value AS SIGNED) > %d)
                ORDER BY meta_id LIMIT %d",
            Meta::RELAYED, RelayedMark::DATED, $before, $after, $limit
        ), ARRAY_A);
        if ((string)$wpdb->last_error !== '') {
            throw new \RuntimeException('The comment meta ' . Meta::RELAYED . ' was not read.');
        }
        return array_map(static function (array $row): array {
            return ['id' => (int)$row['comment_id'], 'mark' => (string)$row['meta_value']];
        }, (array)$rows);
    }

    /**
     * Removes a meta key from every comment (uninstall).
     *
     * @param string $key The meta key.
     * @return void
     */
    public function deleteMetaEverywhere(string $key): void
    {
        delete_metadata('comment', 0, $key, '', true);
    }

    /**
     * Changes a comment's status. Approving also mails the post's author: core hooks
     * `wp_new_comment_notify_postauthor` onto `wp_set_comment_status` for `approve`.
     *
     * @param int    $id     The comment id.
     * @param string $status `approve`, `hold` or `spam`.
     * @return bool Whether the status was written (false also when it was already that).
     */
    public function setStatus(int $id, string $status): bool
    {
        $result = wp_set_comment_status($id, $status);
        return $result === true;
    }

    /**
     * Replaces a comment's content. WordPress unslashes what it is given, hence the slash.
     *
     * WordPress may refuse (wpdb refuses a value longer than the column, a
     * `wp_update_comment_data` filter may return an error) or store something else (the
     * content filters run on the way in), so the caller re-reads the comment before it
     * relies on the new content.
     *
     * @param int    $id   The comment id.
     * @param string $html The new content, already safe as HTML.
     * @return bool Whether WordPress reported the update as done.
     */
    public function replaceContent(int $id, string $html): bool
    {
        $result = wp_update_comment(['comment_ID' => $id, 'comment_content' => wp_slash($html)]);
        return $result !== false && !is_wp_error($result);
    }

    /**
     * Whether a user holds a capability.
     *
     * @param int    $userId     The user id.
     * @param string $capability The capability.
     * @return bool The answer.
     */
    public function userCan(int $userId, string $capability): bool
    {
        return (bool)user_can($userId, $capability);
    }

    /**
     * A user's current e-mail address.
     *
     * Used only to keep the moderator's e-mail about a support cue from its commenter; it
     * never leaves the site.
     *
     * @param int $userId The user id.
     * @return string The address, or '' for no such user.
     */
    public function userEmail(int $userId): string
    {
        $user = get_userdata($userId);
        return is_object($user) && isset($user->user_email) && is_string($user->user_email) ? $user->user_email : '';
    }

    /**
     * Whether the current user holds a capability.
     *
     * @param string $capability The capability.
     * @return bool The answer.
     */
    public function currentUserCan(string $capability): bool
    {
        return (bool)current_user_can($capability);
    }

    /**
     * The signed-in user of this request.
     *
     * @return int The user id, or 0 for nobody.
     */
    public function currentUserId(): int
    {
        return (int)get_current_user_id();
    }

    /**
     * Whether this request is a WP-Cron run. It may carry a person's cookies
     * (`ALTERNATE_WP_CRON`), but what it does is nobody's decision.
     *
     * @return bool The answer.
     */
    public function doingCron(): bool
    {
        return (bool)wp_doing_cron();
    }

    /**
     * How many approved comments a commenter has, the one being assessed excluded (it is held).
     *
     * The e-mail address is used only for this local query and never leaves the site.
     *
     * @param int    $userId The commenter's user id, or 0.
     * @param string $email  The commenter's e-mail address, for a guest.
     * @return int The count, at most 1 (it answers "any?").
     */
    public function approvedCommentsBy(int $userId, string $email): int
    {
        $args = ['status' => 'approve', 'count' => true];
        if ($userId > 0) {
            $args['user_id'] = $userId;
        } elseif ($email !== '') {
            $args['author_email'] = $email;
        } else {
            return 0;
        }
        return min(1, (int)get_comments($args));
    }

    /**
     * Comments waiting for their verdict, oldest first: by the meta key alone
     * ({@see Meta::WAITING}), which WordPress indexes, never by a meta value.
     *
     * @param int $limit The most to return.
     * @return array<int,int> Comment ids.
     */
    public function pendingCommentIds(int $limit): array
    {
        $ids = get_comments([
            'status'   => 'any',
            'meta_key' => Meta::WAITING,
            'fields'   => 'ids',
            'number'   => $limit,
            'orderby'  => 'comment_ID',
            'order'    => 'ASC',
        ]);
        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /**
     * Comments with a retry on the way, oldest first: by the meta key alone
     * ({@see Meta::RETRY_AT}, set from a failed or held attempt until the gateway's `202`
     * or the comment is settled), never by a meta value. Comments that only wait for their
     * verdict do not have it, so they never crowd the due retries out of the window.
     *
     * @param int $limit The most to return.
     * @return array<int,int> Comment ids.
     */
    public function retryCommentIds(int $limit): array
    {
        $ids = get_comments([
            'status'   => 'any',
            'meta_key' => Meta::RETRY_AT,
            'fields'   => 'ids',
            'number'   => $limit,
            'orderby'  => 'comment_ID',
            'order'    => 'ASC',
        ]);
        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /**
     * Comments settled before a moment ({@see Meta::DECIDED_AT}), oldest first: a query by
     * value, run hourly by {@see Retention} over the comments settled in the last 30 days and
     * those it has not cleaned yet.
     *
     * @param int $before Unix seconds.
     * @param int $limit  The most to return.
     * @return array<int,int> Comment ids.
     */
    public function commentIdsDecidedBefore(int $before, int $limit): array
    {
        $ids = get_comments([
            'status'       => 'any',
            'meta_key'     => Meta::DECIDED_AT,
            'meta_value'   => $before,
            'meta_compare' => '<',
            'meta_type'    => 'NUMERIC',
            'fields'       => 'ids',
            'number'       => $limit,
            'orderby'      => 'comment_ID',
            'order'        => 'ASC',
        ]);
        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /**
     * What the plugin recorded about the comments settled since a moment, the newest
     * first: the outcome and three moments, never the comment's content. A query by value
     * over {@see Meta::DECIDED_AT}, which only settled comments of the last 30 days carry
     * ({@see Retention}); it runs when the settings page is shown, and primes the meta of
     * the comments it finds in one query instead of one a comment.
     *
     * @param int $since Unix seconds.
     * @param int $limit The most comments to read.
     * @return array<int,array{status:string,submitted_at:int,decided_at:int,timed_out:bool}>
     */
    public function settledSince(int $since, int $limit): array
    {
        $comments = get_comments([
            'status'                    => 'any',
            'meta_key'                  => Meta::DECIDED_AT,
            'meta_value'                => $since,
            'meta_compare'              => '>=',
            'meta_type'                 => 'NUMERIC',
            'number'                    => $limit,
            'orderby'                   => 'comment_ID',
            'order'                     => 'DESC',
            'update_comment_meta_cache' => true,
        ]);
        $rows = [];
        foreach (is_array($comments) ? $comments : [] as $comment) {
            $id = is_object($comment) ? (int)($comment->comment_ID ?? 0) : 0;
            if ($id <= 0) {
                continue;
            }
            $rows[] = [
                'status'       => $this->meta($id, Meta::STATUS),
                'submitted_at' => (int)$this->meta($id, Meta::SUBMITTED_AT),
                'decided_at'   => (int)$this->meta($id, Meta::DECIDED_AT),
                'timed_out'    => $this->meta($id, Meta::TIMED_OUT) === '1',
            ];
        }
        return $rows;
    }

    /**
     * Every comment with a meta key, whatever its value: for a one-off upgrade only.
     *
     * @param string $key The meta key.
     * @return array<int,int> Comment ids.
     */
    public function commentIdsWithMetaKey(string $key): array
    {
        $ids = get_comments([
            'status'   => 'any',
            'meta_key' => $key,
            'fields'   => 'ids',
            'orderby'  => 'comment_ID',
            'order'    => 'ASC',
        ]);
        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /**
     * Every comment with a meta value: a query by value, for a one-off upgrade only.
     *
     * @param string $key   The meta key.
     * @param string $value The value.
     * @return array<int,int> Comment ids.
     */
    public function commentIdsWithMeta(string $key, string $value): array
    {
        $ids = get_comments([
            'status'     => 'any',
            'meta_key'   => $key,
            'meta_value' => $value,
            'fields'     => 'ids',
            'orderby'    => 'comment_ID',
            'order'      => 'ASC',
        ]);
        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /**
     * How many comments flagged for support were written since a moment. It runs on every
     * view of the comments screen, so it asks by the meta key alone, which WordPress
     * indexes, never by a meta value: the plugin writes {@see Meta::SUPPORT} only as `1`.
     *
     * @param int $since Unix seconds.
     * @return int The count.
     */
    public function supportFlagsSince(int $since): int
    {
        return (int)get_comments([
            'status'     => 'any',
            'meta_key'   => Meta::SUPPORT,
            'count'      => true,
            'date_query' => [['column' => 'comment_date_gmt', 'after' => gmdate('Y-m-d H:i:s', $since)]],
        ]);
    }

    /**
     * A `POST` to the gateway. Redirects are never followed: the key must not travel to
     * another host.
     *
     * @param string               $url      The URL.
     * @param array<string,string> $headers  The headers.
     * @param string               $body     The body.
     * @param int                  $timeoutS The timeout, connection included.
     * @return array{status:int|null,body:string} `status` is null when no answer came.
     */
    public function post(string $url, array $headers, string $body, int $timeoutS): array
    {
        $response = wp_remote_post($url, [
            'timeout'     => $timeoutS,
            'redirection' => 0,
            'headers'     => $headers,
            'body'        => $body,
        ]);
        if (is_wp_error($response)) {
            return ['status' => null, 'body' => ''];
        }
        $status = wp_remote_retrieve_response_code($response);
        return [
            'status' => is_numeric($status) && (int)$status > 0 ? (int)$status : null,
            'body'   => (string)wp_remote_retrieve_body($response),
        ];
    }

    /**
     * Schedules a one-off WP-Cron event. WordPress refuses it while it holds an event with
     * the same action and arguments due within ten minutes of it, and keeps that one: the
     * sweep sends a retry its event ran too early for.
     *
     * @param int               $at   Unix seconds.
     * @param string            $hook The action.
     * @param array<int,mixed>  $args Its arguments.
     * @return void
     */
    public function scheduleOnce(int $at, string $hook, array $args): void
    {
        wp_schedule_single_event($at, $hook, $args);
    }

    /**
     * Makes sure a recurring WP-Cron event is scheduled.
     *
     * @param string $hook     The action.
     * @param string $interval A schedule name from `cron_schedules`.
     * @return void
     */
    public function ensureRecurring(string $hook, string $interval): void
    {
        if (!wp_next_scheduled($hook)) {
            wp_schedule_event($this->now(), $interval, $hook);
        }
    }

    /**
     * Removes every scheduled event of an action, whatever its arguments.
     *
     * @param string $hook The action.
     * @return void
     */
    public function unscheduleAll(string $hook): void
    {
        wp_unschedule_hook($hook);
    }

    /**
     * Sends the "awaiting moderation" e-mail WordPress held back while the comment waited
     * for its verdict. The function checks the site's setting and that the comment is
     * still held.
     *
     * Only the moderator's e-mail: the post's author is mailed by core when the plugin
     * publishes a comment (`wp_set_comment_status('approve')`), so sending it here too
     * would mail the author twice.
     *
     * @param int $id The comment id.
     * @return void
     */
    public function notifyModerator(int $id): void
    {
        wp_new_comment_notify_moderator($id);
    }

    /**
     * An e-mail to the administration address, for what no admin page can show any more (the
     * plugin is being deactivated or deleted).
     *
     * @param string $subject The subject.
     * @param string $text    The text.
     * @param bool   $network Whether it is about a multisite network's sites: then to the
     *     network's address, else to the site's.
     * @return void
     */
    public function mailAdministrator(string $subject, string $text, bool $network = false): void
    {
        wp_mail((string)($network ? get_site_option('admin_email', '') : get_option('admin_email', '')), $subject, $text);
    }

    /**
     * A line in PHP's own error log, for what must outlive the plugin's log. Never with a
     * comment's text, a key or an exception's message.
     *
     * @param string $line The line.
     * @return void
     */
    public function serverLog(string $line): void
    {
        error_log($line);
    }

    /**
     * Whether this WordPress is a multisite network.
     *
     * @return bool The answer.
     */
    public function isMultisite(): bool
    {
        return (bool)is_multisite();
    }

    /**
     * The address of the current site.
     *
     * @return string The URL.
     */
    public function siteUrl(): string
    {
        return (string)home_url('/');
    }

    /**
     * Does a step in each site it is for, with that site as WordPress's current one; without
     * multisite, once. The sites are read in pages, so a large network's list never has to fit
     * in memory at once.
     *
     * @param string             $scope {@see THIS_SITE}, {@see NETWORK} or {@see EVERY_SITE}.
     * @param callable(int):void $step What to do, given the site's id (0 for {@see THIS_SITE}).
     *     An exception ends the walk, in the site the caller was in.
     * @return void
     */
    public function eachSite(string $scope, callable $step): void
    {
        if ($scope === self::THIS_SITE || !$this->isMultisite()) {
            $step(0);
            return;
        }
        $query = ['fields' => 'ids', 'number' => self::SITES_PAGE, 'orderby' => 'id', 'order' => 'ASC']
            + ($scope === self::NETWORK ? ['network_id' => get_current_network_id()] : []);
        for ($offset = 0; ($ids = (array)get_sites(['offset' => $offset] + $query)) !== []; $offset += self::SITES_PAGE) {
            foreach ($ids as $id) {
                switch_to_blog((int)$id);
                try {
                    $step((int)$id);
                } finally {
                    restore_current_blog();
                }
            }
        }
    }

    /**
     * The public URL of a REST route of this site.
     *
     * @param string $path The route, e.g. `minos/v1/webhook`.
     * @return string The URL.
     */
    public function restUrl(string $path): string
    {
        return (string)rest_url($path);
    }

    /**
     * A REST answer without a body worth reading (the gateway discards it).
     *
     * @param int $status The HTTP status.
     * @return \WP_REST_Response The response.
     */
    public function response(int $status): \WP_REST_Response
    {
        return new \WP_REST_Response(null, $status);
    }
}
