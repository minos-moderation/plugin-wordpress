<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * Sees a moderator decide against a verdict the plugin holds, and queues the report (shared
 * rules R1, R2, R3, R5); {@see ReportSender} sends it.
 *
 * What a status change means: approved is `bezpieczne`; spam, trash, taken off the page
 * (approved to unapproved) or deleted for good while it was approved or held is
 * `zablokowane`; a comment that goes back to the queue from spam or trash is no decision yet.
 *
 * Reported: `bezpieczne` on a comment the gateway blocked, and `zablokowane` on one it let
 * through (`bezpieczne` or `ocenzurowane`), unless only the beginning of the comment was
 * assessed (rule S4a: that is no verdict on the comment).
 *
 * Whose: the signed-in user's, who may moderate comments and did not write the comment. Never
 * the plugin's own change, WP-Cron's, a visitor's, or a post's author who may only edit the
 * comments under their own posts. A comment that goes because its post is deleted is no
 * decision about the comment.
 *
 * Once per decision: the label is remembered on the comment ({@see Meta::MODERATOR_LABEL}),
 * so the same one again reports nothing (spam moved to trash), and a reversal is a new
 * decision.
 */
final class Decisions
{
    private const SAFE = 'bezpieczne';
    private const CENSORED = 'ocenzurowane';
    private const BLOCKED = 'zablokowane';

    /** @var Platform */
    private $wp;

    /** @var Settings */
    private $settings;

    /** @var Outcome */
    private $outcome;

    /** @var ReportQueue */
    private $queue;

    /** @var Log */
    private $log;

    /** @var array<int,bool> The posts being deleted in this request. */
    private $deletedPosts = [];

    /**
     * @param Platform    $wp       The WordPress adapter.
     * @param Settings    $settings The settings.
     * @param Outcome     $outcome  Tells the plugin's own changes from a person's.
     * @param ReportQueue $queue    Where a report waits.
     * @param Log         $log      The administrator's log.
     */
    public function __construct(Platform $wp, Settings $settings, Outcome $outcome, ReportQueue $queue, Log $log)
    {
        $this->wp = $wp;
        $this->settings = $settings;
        $this->outcome = $outcome;
        $this->queue = $queue;
        $this->log = $log;
    }

    /**
     * `transition_comment_status` action.
     *
     * @param mixed $newStatus The new status.
     * @param mixed $oldStatus The old status.
     * @param mixed $comment   The `WP_Comment`.
     * @return void
     */
    public function onStatusChange($newStatus, $oldStatus, $comment): void
    {
        if ($newStatus === 'approved') {
            $this->decided($comment, self::SAFE);
        } elseif ($newStatus === 'spam' || $newStatus === 'trash'
            || ($newStatus === 'unapproved' && $oldStatus === 'approved')) {
            $this->decided($comment, self::BLOCKED);
        }
    }

    /**
     * `delete_comment` action, while the comment and its meta are still there: a comment
     * deleted for good without the trash. One already in spam or trash was decided then.
     *
     * @param int|string $commentId The comment.
     * @return void
     */
    public function onDelete($commentId): void
    {
        try {
            $comment = $this->wp->comment((int)$commentId);
        } catch (\Throwable $e) {
            return;
        }
        if ($comment !== null && in_array((string)$comment->comment_approved, ['0', '1'], true)
            && !isset($this->deletedPosts[(int)$comment->comment_post_ID])) {
            $this->decided($comment, self::BLOCKED);
        }
    }

    /**
     * `before_delete_post` and `delete_attachment` actions: the comments that go with it are
     * no decisions.
     *
     * @param int|string $postId The post.
     * @return void
     */
    public function onPostDeletion($postId): void
    {
        $this->deletedPosts[(int)$postId] = true;
    }

    /**
     * A comment was given a label: queues the report when a moderator gave it against the
     * verdict. In the moderator's request, so nothing escapes; a failure is recorded by step
     * and comment id.
     *
     * @param mixed  $comment The `WP_Comment`.
     * @param string $label   What the decision means.
     * @return void
     */
    private function decided($comment, string $label): void
    {
        if ($this->outcome->writing() || !is_object($comment) || !isset($comment->comment_ID)) {
            return;
        }
        $id = (int)$comment->comment_ID;
        try {
            if ($this->settings->all()['enabled'] && $this->byAModerator($comment)) {
                $this->report($id, $comment, $label);
            }
        } catch (\Throwable $e) {
            $this->log->failure(Log::STEP_REPORT, $id);
        }
    }

    /**
     * Whether the person of this request is a moderator who did not write the comment.
     *
     * @param object $comment The `WP_Comment`.
     * @return bool The answer.
     */
    private function byAModerator(object $comment): bool
    {
        $user = $this->wp->currentUserId();
        return $user > 0 && !$this->wp->doingCron() && $user !== (int)($comment->user_id ?? 0)
            && $this->wp->currentUserCan('moderate_comments');
    }

    /**
     * Queues the report, then remembers the label. In that order: a report that is lost is
     * the worse error, and the same decision queued again is the same row.
     *
     * @param int    $id      The comment.
     * @param object $comment The `WP_Comment`.
     * @param string $label   What the decision means.
     * @return void
     */
    private function report(int $id, object $comment, string $label): void
    {
        $given = $this->wp->meta($id, Meta::STATUS);
        if (!in_array($given, [self::SAFE, self::CENSORED, self::BLOCKED], true)
            || $this->wp->meta($id, Meta::MODERATOR_LABEL) === $label) {
            return;
        }
        if ($label === self::SAFE ? $given === self::BLOCKED
            : $given !== self::BLOCKED && $this->wp->meta($id, Meta::CUT) !== '1') {
            $categories = array_filter(explode(',', $this->wp->meta($id, Meta::CATEGORIES)));
            sort($categories, SORT_STRING);
            $revision = (int)$this->wp->meta($id, Meta::REVISION);
            $decision = (int)$this->wp->meta($id, Meta::REPORTED) + 1;
            $profile = $this->wp->meta($id, Meta::SENT_PROFILE);
            $this->queue->add($id, $revision, $decision, [
                'item'     => Submission::itemId($id, $revision),
                'wersja'   => $this->wp->meta($id, Meta::VERSION),
                'from'     => $given,
                'category' => (string)($categories[0] ?? ''),
                'to'       => $label,
                // A comment sent before the plugin kept its profile: the one set now.
                'profile'  => $profile !== '' ? $profile : (string)$this->settings->all()['profile'],
                'text'     => $this->settings->consentNow() ? $this->assessedText($id, $comment) : '',
            ]);
            $this->wp->setMeta($id, Meta::REPORTED, $decision);
        }
        $this->wp->setMeta($id, Meta::MODERATOR_LABEL, $label);
    }

    /**
     * The text that was assessed (shared rule A1), if the forum still has it: the comment as
     * it is, or the original of one published masked. An edited comment has it no more.
     *
     * @param int    $id      The comment.
     * @param object $comment The `WP_Comment`.
     * @return string The text, or '' for none.
     */
    private function assessedText(int $id, object $comment): string
    {
        $sent = $this->wp->meta($id, Meta::SENT_HASH);
        foreach ([(string)$comment->comment_content, $this->wp->meta($id, Meta::ORIGINAL)] as $content) {
            $text = Text::cut(Text::plain($content));
            if ($text !== '' && $sent !== '' && hash_equals($sent, hash('sha256', $text))) {
                return $text;
            }
        }
        return '';
    }
}
