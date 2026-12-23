<?php

declare(strict_types=1);

namespace Minos\WordPress;

use Minos\Client\WebhookPayload;
use Minos\WordPress\Admin\CommentsScreen;

defined('ABSPATH') || exit;

/**
 * Applies what the gateway decided, or the failure mode when it decided nothing.
 *
 * The plugin never guesses a verdict. Seven rules sit on top of the administrator's
 * settings:
 * - it publishes only a comment WordPress itself would have published: a comment that the
 *   site's own rules held (manual approval, moderation keys, too many links) stays held
 *   whatever the verdict, so Minos adds a check and never removes one;
 * - it changes only a comment that is still held, or one it published itself under
 *   fail-open and nobody touched since: when a person approved, spammed or trashed it, the
 *   verdict is recorded and the person's decision stays. A verdict that comes after the
 *   failure mode held the comment applies as if it had come in time (shared rule A6), unless
 *   a person changed its status since;
 * - a verdict applies only to the text that was sent: the receiver sends a comment that no
 *   longer reads as that text again, as its next revision;
 * - a comment longer than the gateway assesses (3000 characters) was assessed on its
 *   beginning only, so no verdict publishes it: `bezpieczne` gets the failure mode and
 *   `ocenzurowane` is held;
 * - the masked text it publishes is escaped as text and replaces the original only when
 *   it fits what was sent ({@see Text::maskFits}: the same length, only characters turned
 *   into `█`), the comment is plain text and still reads exactly as what was sent, and
 *   WordPress itself would publish the comment; it counts only once WordPress has stored
 *   exactly it. Otherwise the comment is held, never published with its original, and the
 *   masked text waits for the moderator in {@see Meta::MASKED};
 * - the moderator's "awaiting moderation" e-mail, held back while a comment waited, goes
 *   out from WP-Cron when the outcome holds it;
 * - a comment with `wsparcie` is never marked as spam nor taken off the page by the plugin
 *   (shared rule A7): `zablokowane` holds it whatever the "blocked" setting says, and a
 *   late verdict leaves a published one published. It stays held, or published, until a
 *   person decides, with the support cue in the "Minos" column, in the comments screen's
 *   notice and in the moderator's e-mail. The cue is a signal whatever happened to the
 *   comment: one that comes with a verdict the plugin no longer applies (a person decided,
 *   the text changed) is recorded all the same
 *   ({@see supportAfterDecision}), and the comment's status stays.
 *
 * The final status is written after the action, never before: when another plugin's hook
 * throws in the middle of one, the comment still waits, so the sweep, the retry or the
 * gateway's next delivery of the verdict does the step again.
 */
final class Outcome
{
    /** The WP-Cron action that sends the moderator's e-mail WordPress held back. */
    public const HOOK_NOTIFY = 'minos_moderation_notify';

    /** What a verdict asks of the comment ({@see action}). */
    private const PUBLISH = 'publish';
    private const PUBLISH_MASKED = 'publish_masked';
    private const HOLD = 'hold';
    private const BLOCK = 'block';
    private const FAILURE_MODE = 'failure_mode';

    /** @var Platform */
    private $wp;

    /** @var Settings */
    private $settings;

    /** @var Log */
    private $log;

    /**
     * True while the plugin itself changes a comment (its content or its status), so the
     * `edit_comment` or `transition_comment_status` it fires is not taken for a person's.
     *
     * @var bool
     */
    private $writing = false;

    /**
     * The comments whose moderator's e-mail had the comment's author taken off its
     * recipients in this request ({@see filterModerationRecipients}): only their e-mail
     * carries the support cue ({@see filterModerationText}).
     *
     * @var array<int,bool>
     */
    private $authorNotRecipient = [];

    /**
     * The comments the plugin put back on hold in this request because their text changed
     * ({@see holdAgain}), until their status changes again.
     *
     * @var array<int,bool>
     */
    private $heldAgain = [];

    /**
     * @param Platform $wp       The WordPress adapter.
     * @param Settings $settings The settings.
     * @param Log      $log      The administrator's log.
     */
    public function __construct(Platform $wp, Settings $settings, Log $log)
    {
        $this->wp = $wp;
        $this->settings = $settings;
        $this->log = $log;
    }

    /**
     * Whether a delivered verdict may still change a comment: it is for the comment's
     * current revision, and the comment waits for its verdict, or stands as the failure mode
     * left it when no verdict came in time (published, shared rule A3, or held, A6) with
     * nobody touching it since. Anything else is a repeated delivery, a late one with nothing
     * left to do, or a verdict for a text the comment no longer has.
     *
     * @param int $id       The comment.
     * @param int $revision The revision the verdict is for (0 for `wp:<id>`).
     * @return bool The answer.
     */
    public function awaitsVerdict(int $id, int $revision): bool
    {
        return $revision === (int)$this->wp->meta($id, Meta::REVISION)
            && ($this->wp->meta($id, Meta::STATUS) === Meta::PENDING
                || $this->wp->meta($id, Meta::AUTO_PUBLISHED) === '1'
                || $this->wp->meta($id, Meta::AUTO_HELD) === '1');
    }

    /**
     * Whether the comment still reads as the text that was sent: its plain text, cut as it
     * was for sending, has the hash recorded when it was sent. A verdict is about that text
     * only; for an edited comment it says nothing.
     *
     * @param int $id The comment.
     * @return bool The answer; false for a comment that is gone or was never sent.
     */
    public function readsAsSent(int $id): bool
    {
        $comment = $this->wp->comment($id);
        $sent = $this->wp->meta($id, Meta::SENT_HASH);
        if ($comment === null || $sent === '') {
            return false;
        }
        // The content as it is; or, while the content is still the mask of a kept
        // original, that original: an earlier delivery of this verdict may have written the
        // mask before another plugin's hook failed. Both are tried, because a later
        // revision may have sent the mask itself, and only the content then matches.
        $content = (string)$comment->comment_content;
        $original = $this->wp->meta($id, Meta::ORIGINAL);
        return hash_equals($sent, self::sentHash($content))
            || ($original !== '' && Text::isMaskOf($original, $content)
                && hash_equals($sent, self::sentHash($original)));
    }

    /**
     * The hash the submission records for a content: of its plain text, cut to what the
     * gateway assesses.
     *
     * @param string $content The stored comment content.
     * @return string SHA-256, hex.
     */
    public static function sentHash(string $content): string
    {
        return hash('sha256', Text::cut(Text::plain($content)));
    }

    /**
     * Whether the plugin is changing a comment right now ({@see writing}).
     *
     * @return bool The answer.
     */
    public function writing(): bool
    {
        return $this->writing;
    }

    /**
     * Applies a verdict the gateway delivered.
     *
     * @param int                 $id      A comment {@see awaitsVerdict} accepts.
     * @param array<string,mixed> $payload A payload read by `WebhookPayload::parse`.
     * @return void
     */
    public function verdict(int $id, array $payload): void
    {
        $late = $this->wp->meta($id, Meta::AUTO_PUBLISHED) === '1';
        $lateHeld = $this->wp->meta($id, Meta::AUTO_HELD) === '1';
        if ($lateHeld && $payload['status'] !== WebhookPayload::ASSESSED) {
            // The failure mode was applied already (and `parse` gives no cue without a verdict).
            return;
        }
        // A cue recorded before (with the verdict on an earlier text) still counts: a
        // comment that carries it is never marked as spam nor taken off the page.
        $support = $payload['wsparcie'] === true || $this->wp->meta($id, Meta::SUPPORT) === '1';
        if ($payload['wsparcie'] === true) {
            $this->wp->setMeta($id, Meta::SUPPORT, '1');
        }
        $categories = array_values(array_filter($payload['kategorie'], static function ($label): bool {
            return is_string($label) && preg_match('/^[a-z0-9_]{1,64}$/', $label) === 1;
        }));
        // What a report of a wrong verdict names (shared rule R2): this verdict's, never an
        // earlier one's.
        foreach ([Meta::CATEGORIES => implode(',', $categories), Meta::VERSION => (string)$payload['wersja']] as $key => $value) {
            if ($value !== '') {
                $this->wp->setMeta($id, $key, $value);
            } else {
                $this->wp->deleteMeta($id, $key);
            }
        }

        if ($payload['status'] !== WebhookPayload::ASSESSED) {
            // A late `nieocenione` changes nothing: the failure mode was applied already.
            if (!$late) {
                $this->withoutVerdict($id, null);
            }
            return;
        }
        $qualification = (string)$payload['kwalifikacja'];
        $action = $this->action($id, $qualification, $support);
        $masked = is_string($payload['ocenzurowany']) ? $payload['ocenzurowany'] : null;
        if ($late) {
            $this->applyLate($id, $qualification, $action, $masked, $support);
            return;
        }
        // A comment a person decided on keeps that decision: only the verdict is recorded,
        // and its support cue noted as one that came after the decision. One the failure mode
        // held gets its verdict as if it had come in time (shared rule A6), but no second
        // failure mode.
        if ($this->isHeld($id)) {
            if (!$lateHeld || $action !== self::FAILURE_MODE) {
                $this->act($id, $action, $masked);
            }
        } elseif ($payload['wsparcie'] === true) {
            $this->wp->setMeta($id, Meta::SUPPORT_AFTER_DECISION, '1');
        }
        $this->settle($id, $qualification);
    }

    /**
     * Shared rule A7 for a verdict the plugin no longer applies: its `wsparcie` is still a
     * signal for the moderators. A person decided on the comment (approved, held, spammed,
     * trashed or edited it) or its text changed since it was sent: the cue is recorded ({@see Meta::SUPPORT}, so the
     * "Minos" column and the comments screen's notice show it), with the note that it came
     * after the decision ({@see Meta::SUPPORT_AFTER_DECISION}), and a comment that is held
     * and no longer waits for a verdict gets the moderator's e-mail, which names the cue.
     * Nothing else of the verdict applies: the status, the content and the categories stay.
     *
     * Once only: a comment that already carries the cue (a repeated delivery) gets nothing
     * more. The cue goes last, so a hook that throws before it leaves the step to the
     * gateway's next delivery. A comment the plugin never sent, and a verdict for a revision
     * the comment has not reached, get nothing.
     *
     * @param int $id       The comment.
     * @param int $revision The revision the verdict is for (0 for `wp:<id>`).
     * @return void
     */
    public function supportAfterDecision(int $id, int $revision): void
    {
        if ($this->wp->meta($id, Meta::SUPPORT) === '1' || $this->wp->meta($id, Meta::STATUS) === ''
            || $revision > (int)$this->wp->meta($id, Meta::REVISION)) {
            return;
        }
        $comment = $this->wp->comment($id);
        if ($comment === null) {
            return;
        }
        $this->wp->setMeta($id, Meta::SUPPORT_AFTER_DECISION, '1');
        // A waiting comment's e-mail follows its own verdict (filterNotifyModerator).
        if ((string)$comment->comment_approved === '0' && $this->wp->meta($id, Meta::STATUS) !== Meta::PENDING) {
            $this->scheduleNotification($id);
        }
        $this->wp->setMeta($id, Meta::SUPPORT, '1');
    }

    /**
     * Does what a verdict asks of a held comment.
     *
     * @param int         $id     The comment.
     * @param string      $action What {@see action} asked.
     * @param string|null $masked The gateway's `ocenzurowany`.
     * @return void
     */
    private function act(int $id, string $action, ?string $masked): void
    {
        switch ($action) {
            case self::PUBLISH:
                $this->publish($id);
                break;
            case self::PUBLISH_MASKED:
                if (!$this->publishMasked($id, $masked)) {
                    $this->keepMask($id, $masked);
                    $this->hold($id);
                }
                break;
            case self::BLOCK:
                if ($this->settings->all()['blocked_mode'] === Settings::BLOCKED_SPAM
                    && $this->setStatus($id, 'spam')) {
                    break;
                }
                $this->hold($id);
                break;
            case self::FAILURE_MODE:
                $this->failureMode($id);
                break;
            default:
                $this->keepMask($id, $masked);
                $this->hold($id);
        }
    }

    /**
     * Applies the failure mode to a comment without a verdict: `nieocenione`, no answer in
     * time, or a refusal that retrying will not fix.
     *
     * @param int         $id    The comment.
     * @param string|null $error The error that refused it (a gateway code or `http_<status>`).
     * @return void
     */
    public function withoutVerdict(int $id, ?string $error): void
    {
        if ($error !== null) {
            $this->wp->setMeta($id, Meta::ERROR, $error);
        }
        if ($this->isHeld($id)) {
            $this->failureMode($id);
        }
        $this->settle($id, Meta::UNASSESSED);
    }

    /**
     * Records that a step for one comment failed with an exception (another plugin's hook,
     * say): the step and the comment id in the log and in `_minos_error`, never the
     * exception's message or trace, which may carry the comment's text or the key. The
     * comment keeps waiting, so the step runs again. It never throws itself.
     *
     * @param string $step One of the `Log::STEP_*` names.
     * @param int    $id   The comment.
     * @return void
     */
    public function failed(string $step, int $id): void
    {
        try {
            $this->log->failure($step, $id);
            $this->wp->setMeta($id, Meta::ERROR, Log::failureCode($step));
        } catch (\Throwable $e) {
            // Nothing more can be recorded; the step stays undone and runs again.
        }
    }

    /**
     * {@see failed} for a step several comments shared: one request that carried them all
     * failed on the way. One log entry, under the first comment's id, and the code on each
     * comment; they all keep waiting. It never throws itself.
     *
     * @param string         $step One of the `Log::STEP_*` names.
     * @param array<int,int> $ids  The comments, the first one first.
     * @return void
     */
    public function failedTogether(string $step, array $ids): void
    {
        foreach (array_values($ids) as $index => $id) {
            if ($index === 0) {
                $this->failed($step, $id);
                continue;
            }
            try {
                $this->wp->setMeta($id, Meta::ERROR, Log::failureCode($step));
            } catch (\Throwable $e) {
                // Nothing more can be recorded; the comment still waits.
            }
        }
    }

    /**
     * The failure mode for a comment whose verdict can no longer arrive in time. Such a
     * comment was never assessed, so an edit of it is sent again ({@see Meta::TIMED_OUT}). One
     * it held is marked, so a verdict that still comes is applied ({@see Meta::AUTO_HELD}).
     *
     * @param int         $id    The comment.
     * @param string|null $error The refusal that made the wait hopeless, or null.
     * @return void
     */
    public function timedOut(int $id, ?string $error): void
    {
        $this->wp->setMeta($id, Meta::TIMED_OUT, '1');
        $this->withoutVerdict($id, $error);
        if ($this->isHeld($id)) {
            // Last: a step that fails before it leaves a comment no late verdict changes.
            $this->wp->setMeta($id, Meta::AUTO_HELD, '1');
        }
    }

    /**
     * Ends the wait of a comment whose text changed since it was sent and which a person
     * decided on meanwhile: the verdict is for another text, and the person's decision
     * stands. Nothing but the status changes.
     *
     * @param int $id The comment.
     * @return void
     */
    public function abandon(int $id): void
    {
        $this->settle($id, Meta::UNASSESSED);
    }

    /**
     * `notify_moderator` filter: no "awaiting moderation" e-mail for a comment that is held
     * only until its verdict arrives. The e-mail follows if the outcome holds it.
     *
     * @param mixed      $notify    WordPress's answer so far.
     * @param int|string $commentId The comment.
     * @return mixed False for a comment waiting for its verdict; `$notify` otherwise.
     */
    public function filterNotifyModerator($notify, $commentId)
    {
        if (!$this->settings->all()['enabled']) {
            return $notify;
        }
        return $this->wp->meta((int)$commentId, Meta::STATUS) === Meta::PENDING ? false : $notify;
    }

    /**
     * `comment_moderation_recipients` filter, run last: the moderator's e-mail about a
     * comment with the support cue never goes to the comment's author (shared rule A7: a
     * plugin never messages its author about it). WordPress sends that e-mail to the site's
     * administration address and to the post's author when they may edit the comment, so
     * an author commenting on their own post, or an administrator commenting under the
     * site's address, would get it. Their address (the comment's, and the current one of
     * the commenter's account) leaves the list, compared without case; when nobody is left,
     * nobody is mailed. Without the cue the list is WordPress's.
     *
     * @param mixed      $emails    The recipients so far.
     * @param int|string $commentId The comment.
     * @return mixed The recipients without the comment's author, or `$emails` unchanged.
     */
    public function filterModerationRecipients($emails, $commentId)
    {
        $id = (int)$commentId;
        unset($this->authorNotRecipient[$id]);
        try {
            if (!is_array($emails) || $this->wp->meta($id, Meta::SUPPORT) !== '1') {
                return $emails;
            }
            $comment = $this->wp->comment($id);
            if ($comment === null) {
                return $emails;
            }
            $author = [strtolower(trim((string)$comment->comment_author_email))];
            if ((int)$comment->user_id > 0) {
                $author[] = strtolower(trim($this->wp->userEmail((int)$comment->user_id)));
            }
            $kept = array_values(array_filter($emails, static function ($email) use ($author): bool {
                return !is_string($email) || !in_array(strtolower(trim($email)), $author, true);
            }));
            $this->authorNotRecipient[$id] = true;
            return $kept;
        } catch (\Throwable $e) {
            // Another plugin's hook: the list stays WordPress's, and the text gets no cue.
            return $emails;
        }
    }

    /**
     * `comment_moderation_text` filter: the moderator's "awaiting moderation" e-mail about a
     * comment with the support cue carries the cue and what the moderator can do about it
     * (shared rule A7), and the note when it came after a decision
     * ({@see Meta::SUPPORT_AFTER_DECISION}), but only once {@see filterModerationRecipients}
     * took the comment's author off its recipients in this request: an e-mail whose
     * recipients nobody checked goes out as WordPress wrote it.
     *
     * @param mixed      $message   The e-mail's text so far.
     * @param int|string $commentId The comment.
     * @return mixed The text with the cue appended, or `$message` unchanged.
     */
    public function filterModerationText($message, $commentId)
    {
        $id = (int)$commentId;
        try {
            if (!is_string($message) || !isset($this->authorNotRecipient[$id])
                || $this->wp->meta($id, Meta::SUPPORT) !== '1') {
                return $message;
            }
            $after = $this->wp->meta($id, Meta::SUPPORT_AFTER_DECISION) === '1'
                ? ' ' . CommentsScreen::supportAfterDecisionNote() : '';
            return $message . "\r\n" . __('Sygnał wsparcia:', 'minos-moderation') . ' '
                . CommentsScreen::supportAdvice() . $after . "\r\n";
        } catch (\Throwable $e) {
            // Another plugin's meta hook: the e-mail goes out as WordPress wrote it.
            return $message;
        }
    }

    /**
     * The {@see HOOK_NOTIFY} action: the moderator's e-mail for a comment the outcome held.
     *
     * It runs even while moderation is switched off: it only completes an outcome applied
     * before, with the e-mail WordPress itself would have sent.
     *
     * @param int|string $commentId The comment.
     * @return void
     */
    public function notify($commentId): void
    {
        $id = (int)$commentId;
        try {
            if ($id > 0 && $this->wp->comment($id) !== null) {
                $this->wp->notifyModerator($id);
            }
        } catch (\Throwable $e) {
            // Another plugin's mail hook: the rest of WP-Cron's run must not stop here.
            $this->failed(Log::STEP_NOTIFY, $id);
        }
    }

    /**
     * `transition_comment_status` action: a status change by a person is a decision a later
     * verdict does not overrule. The marks that let one apply after the failure mode go
     * ({@see forgetFailureMode}). When the person put a comment that still waited for its
     * verdict back on hold (one they approved, spammed or trashed before, or one whose
     * publication on its verdict was unfinished because another plugin's hook threw after
     * WordPress approved it), the comment is settled as `nieocenione` there and then
     * ({@see heldByPerson}).
     *
     * @param mixed $newStatus The new status.
     * @param mixed $oldStatus The old status.
     * @param mixed $comment   The `WP_Comment`.
     * @return void
     */
    public function onStatusChange($newStatus, $oldStatus, $comment): void
    {
        if (!is_object($comment) || !isset($comment->comment_ID)) {
            return;
        }
        $id = (int)$comment->comment_ID;
        if ($newStatus !== 'unapproved') {
            // Whoever changed it: the next hold is not the one the edit announces.
            unset($this->heldAgain[$id]);
        }
        if ($this->writing) {
            return;
        }
        if ($newStatus === 'unapproved' && !isset($this->heldAgain[$id])) {
            $this->heldByPerson($id);
        } else {
            $this->forgetFailureMode($id);
        }
    }

    /**
     * A person put a comment on hold, or asked for that while it was held already: no verdict
     * and no timeout changes it any more. One that still waited reads like one nobody touched,
     * and the next delivery would publish it over the person's hold, so it is settled as
     * `nieocenione`.
     *
     * @param int $id The comment.
     * @return void
     */
    public function heldByPerson(int $id): void
    {
        $this->forgetFailureMode($id);
        if ($this->wp->meta($id, Meta::STATUS) !== Meta::PENDING) {
            return;
        }
        try {
            $this->settle($id, Meta::UNASSESSED);
        } catch (\Throwable $e) {
            // In the person's request: nothing escapes. Without its status and its
            // waiting keys the comment no longer awaits a verdict, so neither a
            // redelivery nor the sweep's timeout publishes it over the person's hold.
            $this->failed(Log::STEP_VERDICT, $id);
            foreach ([Meta::STATUS, Meta::WAITING, Meta::RETRY_AT] as $key) {
                try {
                    $this->wp->deleteMeta($id, $key);
                } catch (\Throwable $ignored) {
                    // Nothing more can be done here.
                }
            }
        }
    }

    /**
     * What a verdict asks of the comment, before the comment's current state is known.
     *
     * @param int    $id            The comment.
     * @param string $qualification The gateway's `kwalifikacja`.
     * @param bool   $support       Whether the gateway set `wsparcie`.
     * @return string One of the action constants.
     */
    private function action(int $id, string $qualification, bool $support): string
    {
        // Only the first 3000 characters were assessed: no verdict covers the rest.
        $cut = $this->wp->meta($id, Meta::CUT) === '1';
        switch ($qualification) {
            case 'bezpieczne':
                return $cut ? self::FAILURE_MODE : self::PUBLISH;
            case 'ocenzurowane':
                return !$cut && $this->settings->all()['censored_mode'] === Settings::CENSORED_PUBLISH
                    ? self::PUBLISH_MASKED : self::HOLD;
            case 'zablokowane':
                // Shared rule A7: a comment with `wsparcie` is never marked as spam by the
                // plugin; it waits for a person in the moderation queue.
                return $support ? self::HOLD : self::BLOCK;
            default:
                return self::FAILURE_MODE;
        }
    }

    /**
     * A verdict for a comment the plugin published under fail-open before the verdict came
     * (the receive timeout passed). It is applied: `ocenzurowane` as the setting says,
     * `zablokowane` by holding the comment (not by marking it as spam). A verdict that
     * publishes, or would only apply the failure mode again, leaves the comment published.
     * So does any verdict with `wsparcie` (shared rule A7: never taken off the page by the
     * plugin, it stays published until a person decides); a masked text that fits still
     * replaces the content, and one that does not waits for the moderator in the meta.
     *
     * @param int         $id            The comment.
     * @param string      $qualification The gateway's `kwalifikacja`.
     * @param string      $action        What {@see action} asked.
     * @param string|null $masked        The gateway's `ocenzurowany`.
     * @param bool        $support       Whether the gateway set `wsparcie`.
     * @return void
     */
    private function applyLate(int $id, string $qualification, string $action, ?string $masked, bool $support): void
    {
        $comment = $this->wp->comment($id);
        if ($comment !== null && (string)$comment->comment_approved === '1'
            && $action !== self::PUBLISH && $action !== self::FAILURE_MODE
            && !($action === self::PUBLISH_MASKED && $this->replacesWithMask($id, $masked))) {
            $this->keepMask($id, $masked);
            if (!$support) {
                // Before the hold: when a hook throws after WordPress held the comment, the
                // next delivery finds it held already and skips this step, so the e-mail must
                // be on its way by then. A comment no longer held when it runs gets none.
                $this->scheduleNotification($id);
                $this->setStatus($id, 'hold');
            }
        }
        // After the action: when it fails, the next delivery of the verdict still finds the
        // comment waiting for it.
        $this->wp->deleteMeta($id, Meta::AUTO_PUBLISHED);
        $this->settle($id, $qualification);
    }

    /**
     * The failure mode: fail-open publishes (when WordPress itself would), fail-closed holds.
     *
     * @param int $id A held comment.
     * @return void
     */
    private function failureMode(int $id): void
    {
        if ($this->settings->all()['failure_mode'] !== Settings::FAIL_OPEN) {
            $this->hold($id);
            return;
        }
        if ($this->wp->meta($id, Meta::WP_APPROVED) === '1') {
            // Before the approval, so a hook that fails after it leaves the mark in place;
            // the approval itself is the plugin's own change and does not clear it.
            $this->wp->setMeta($id, Meta::AUTO_PUBLISHED, '1');
            if ($this->setStatus($id, 'approve')) {
                return;
            }
            $this->wp->deleteMeta($id, Meta::AUTO_PUBLISHED);
        }
        $this->hold($id);
    }

    /**
     * Records the final status and ends the waiting: the last step, after the action.
     *
     * @param int    $id     The comment.
     * @param string $status The verdict or {@see Meta::UNASSESSED}.
     * @return void
     */
    private function settle(int $id, string $status): void
    {
        $this->wp->setMeta($id, Meta::STATUS, $status);
        $this->wp->setMeta($id, Meta::DECIDED_AT, $this->wp->now());
        $this->wp->deleteMeta($id, Meta::RETRY_AT);
        $this->wp->deleteMeta($id, Meta::WAITING);
        $this->wp->deleteMeta($id, Meta::AUTO_HELD);
    }

    /**
     * Whether a comment is still held, so the plugin may change it.
     *
     * @param int $id The comment.
     * @return bool The answer.
     */
    private function isHeld(int $id): bool
    {
        $comment = $this->wp->comment($id);
        return $comment !== null && (string)$comment->comment_approved === '0';
    }

    /**
     * Publishes a held comment, unless WordPress itself would have held it. Core mails the
     * post's author on the approval.
     *
     * @param int $id The comment.
     * @return void
     */
    private function publish(int $id): void
    {
        if ($this->wp->meta($id, Meta::WP_APPROVED) === '1') {
            // Marked first as the plugin's own publication: when a hook throws after
            // WordPress approved the comment, the step is unfinished, so an edit meanwhile
            // holds the comment and sends it again (not a person's decision), and the next
            // delivery applies the verdict as a late one. Removed once the approval is done.
            $this->wp->setMeta($id, Meta::AUTO_PUBLISHED, '1');
            $published = $this->setStatus($id, 'approve');
            $this->wp->deleteMeta($id, Meta::AUTO_PUBLISHED);
            if ($published) {
                return;
            }
        }
        $this->hold($id);
    }

    /**
     * Publishes a held comment in its masked form ({@see replacesWithMask}).
     *
     * @param int         $id     The comment.
     * @param string|null $masked The gateway's `ocenzurowany`.
     * @return bool Whether the masked text replaced the content; when not, the caller holds
     *     the comment.
     */
    private function publishMasked(int $id, ?string $masked): bool
    {
        if (!$this->replacesWithMask($id, $masked)) {
            return false;
        }
        $this->publish($id);
        return true;
    }

    /**
     * Puts the masked text in place of the content, when WordPress itself would publish the
     * comment: a comment the site's own rules hold keeps its content, and the masked text
     * waits in the meta for the moderator.
     *
     * @param int         $id     The comment.
     * @param string|null $masked The gateway's `ocenzurowany`.
     * @return bool Whether the masked text is now the comment's content.
     */
    private function replacesWithMask(int $id, ?string $masked): bool
    {
        return $masked !== null && $this->wp->meta($id, Meta::WP_APPROVED) === '1'
            && $this->replaceWithMasked($id, $masked);
    }

    /**
     * Keeps the gateway's masked text of a comment the plugin holds, for the moderator.
     *
     * @param int         $id     The comment.
     * @param string|null $masked The gateway's `ocenzurowany`, or null when there is none.
     * @return void
     */
    private function keepMask(int $id, ?string $masked): void
    {
        if ($masked !== null && $masked !== '') {
            $this->wp->setMeta($id, Meta::MASKED, $masked);
        }
    }

    /**
     * Leaves a comment held for manual moderation, and tells the moderator, once: about one the
     * failure mode held they know already (shared rule A4), unless the verdict brings the
     * support cue, which that e-mail did not have (A7).
     *
     * @param int $id The comment.
     * @return void
     */
    private function hold(int $id): void
    {
        if ($this->wp->meta($id, Meta::AUTO_HELD) !== '1' || $this->wp->meta($id, Meta::SUPPORT) === '1') {
            $this->scheduleNotification($id);
        }
    }

    /**
     * The held-back e-mail goes out from WP-Cron, so the webhook answers fast.
     *
     * @param int $id The comment.
     * @return void
     */
    private function scheduleNotification(int $id): void
    {
        $this->wp->scheduleOnce($this->wp->now(), self::HOOK_NOTIFY, [$id]);
    }

    /**
     * Puts a published comment back on hold, because its new text needs an assessment. An edit
     * announces that change of status once more when it ends (`wp_update_comment`), after the
     * new text began to wait: neither time is it a person's hold ({@see onStatusChange}).
     *
     * @param int $id The comment.
     * @return bool Whether it is held now.
     */
    public function holdAgain(int $id): bool
    {
        $this->heldAgain[$id] = true;
        return $this->setStatus($id, 'hold');
    }

    /**
     * Forgets that the failure mode published or held a comment: a person's status change or
     * edit after it stands, and a late verdict changes nothing.
     *
     * @param int $id The comment.
     * @return void
     */
    public function forgetFailureMode(int $id): void
    {
        foreach ($id > 0 ? [Meta::AUTO_PUBLISHED, Meta::AUTO_HELD] : [] as $key) {
            if ($this->wp->meta($id, $key) === '1') {
                $this->wp->deleteMeta($id, $key);
            }
        }
    }

    /**
     * Puts the masked text in place of the content, keeping the original in comment meta.
     *
     * Only when the comment still reads exactly as the text that was sent: a moderator's
     * edit, or a text longer than what was assessed, is never replaced. Only when that text
     * is the whole content, as plain text ({@see Text::isPlain}): replacing markup with
     * escaped text would drop links and formatting and show attribute text, which is more
     * than the masked characters. Only when the masked text fits the sent one
     * ({@see Text::maskFits}). And only when WordPress then stores exactly the masked text:
     * it may refuse the update (wpdb refuses a value longer than the column) or a filter may
     * change it on the way in. On a failure to store, the original is put back when it was
     * changed, `_minos_original` is removed once the content is the original again, and the
     * failure is recorded (its code only); the caller holds the comment.
     *
     * @param int    $id     The comment.
     * @param string $masked The gateway's `ocenzurowany`.
     * @return bool Whether the masked text is now the comment's content.
     */
    private function replaceWithMasked(int $id, string $masked): bool
    {
        $comment = $this->wp->comment($id);
        if ($comment === null) {
            return false;
        }
        $html = Text::asHtml($masked);
        $content = (string)$comment->comment_content;
        $kept = $this->wp->meta($id, Meta::ORIGINAL);
        // An earlier delivery of this verdict wrote the masked text before another plugin's
        // hook failed: the text to check is then the kept original.
        $written = $kept !== '' && $content === $html;
        $original = $written ? $kept : $content;
        $plain = Text::plain($original);
        if (Text::isCut($plain) || (int)$this->wp->meta($id, Meta::SENT_CHARS) !== mb_strlen($plain, 'UTF-8')
            || !hash_equals($this->wp->meta($id, Meta::SENT_HASH), hash('sha256', $plain))
            || !Text::isPlain($original) || !Text::maskFits($plain, $masked)) {
            return false;
        }
        if ($written) {
            return true;
        }
        $this->wp->setMeta($id, Meta::ORIGINAL, $original);
        if ($this->replaceContent($id, $html) && $this->content($id) === $html) {
            return true;
        }

        if ($this->content($id) !== $original) {
            $this->replaceContent($id, $original);
        }
        // Kept when the original could not be put back: it is then the only copy.
        if ($this->content($id) === $original) {
            $this->wp->deleteMeta($id, Meta::ORIGINAL);
        }
        $this->wp->setMeta($id, Meta::ERROR, Meta::ERROR_MASKED_WRITE);
        $this->log->record($id, null, Meta::ERROR_MASKED_WRITE);
        return false;
    }

    /**
     * Changes a comment's status; the `transition_comment_status` it fires is the plugin's
     * own.
     *
     * @param int    $id     The comment.
     * @param string $status `approve`, `hold` or `spam`.
     * @return bool Whether the status was written.
     */
    private function setStatus(int $id, string $status): bool
    {
        $this->writing = true;
        try {
            return $this->wp->setStatus($id, $status);
        } finally {
            $this->writing = false;
        }
    }

    /**
     * Writes a comment's content; the `edit_comment` it fires is the plugin's own.
     *
     * @param int    $id   The comment.
     * @param string $html The new content, safe as HTML.
     * @return bool Whether WordPress reported the update as done.
     */
    private function replaceContent(int $id, string $html): bool
    {
        $this->writing = true;
        try {
            return $this->wp->replaceContent($id, $html);
        } finally {
            $this->writing = false;
        }
    }

    /**
     * A comment's stored content, read again.
     *
     * @param int $id The comment.
     * @return string|null The content, or null when the comment is gone.
     */
    private function content(int $id): ?string
    {
        $comment = $this->wp->comment($id);
        return $comment === null ? null : (string)$comment->comment_content;
    }
}
