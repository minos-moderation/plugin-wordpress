<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * The comment meta the plugin keeps, and the values of its status.
 *
 * Every key is listed in {@see ALL}, which `uninstall.php` removes; `MetaKeysTest` proves
 * that no `_minos_*` key used in `src/` is missing from it. None of them holds anything
 * about the commenter: only what the plugin did with the comment and why.
 */
final class Meta
{
    /** Where the comment stands: {@see PENDING} or the verdict (`bezpieczne`…`nieocenione`). */
    public const STATUS = '_minos_status';

    /**
     * `1` while the comment waits for its verdict ({@see STATUS} is {@see PENDING}), and gone
     * once it is settled: the sweep finds waiting comments by this key alone, never by a
     * meta value, so its query does not grow with every comment ever assessed.
     */
    public const WAITING = '_minos_waiting';

    /** When the plugin held the comment for assessment, or for its current revision (unix seconds). */
    public const HELD_AT = '_minos_held_at';

    /**
     * Which text of the comment the gateway assesses: absent or 0 for the first, `n` for the
     * text after the n-th edit that needed a new assessment. The item id is `wp:<id>` for
     * revision 0 and `wp:<id>.<n>` after it; a verdict for any other revision changes nothing.
     */
    public const REVISION = '_minos_revision';

    /** When the gateway accepted it with `202` (unix seconds). */
    public const SUBMITTED_AT = '_minos_submitted_at';

    /**
     * What was decided before the plugin held it: `1` publish, `0` hold, by WordPress itself or
     * by the person who created it over the REST API with a hold ({@see Submission}).
     */
    public const WP_APPROVED = '_minos_wp_approved';

    /** When the next submission attempt is due (unix seconds), after a `429`/`503`. */
    public const RETRY_AT = '_minos_retry_at';

    /** How many submission attempts failed in a way worth retrying. */
    public const ATTEMPTS = '_minos_attempts';

    /** The original content of a comment the plugin published in its masked form. */
    public const ORIGINAL = '_minos_original';

    /**
     * The gateway's masked text (`ocenzurowany`) of a comment the plugin held instead of
     * publishing it masked, shown to the moderator in the "Minos" column.
     */
    public const MASKED = '_minos_masked';

    /**
     * `1` when the gateway flagged the comment for support (`wsparcie`); never any other
     * value, so the key alone marks the cue ({@see Platform::supportFlagsSince}).
     */
    public const SUPPORT = '_minos_wsparcie';

    /**
     * `1` when the support cue came with a verdict the plugin no longer applied: a person
     * had decided on the comment, or its text had changed since it was sent (shared rule A7: the cue is a signal whatever happened, and the
     * comment's status stays as it was). Shown with the cue in the "Minos" column.
     */
    public const SUPPORT_AFTER_DECISION = '_minos_wsparcie_po_decyzji';

    /** The gateway's category labels, comma separated. */
    public const CATEGORIES = '_minos_categories';

    /** The gateway's error code (or `http_<status>`) that refused the comment. */
    public const ERROR = '_minos_error';

    /** How many characters of the plain text were sent for assessment. */
    public const SENT_CHARS = '_minos_sent_chars';

    /**
     * SHA-256 of the text that was sent: a verdict applies only while the comment still
     * reads as that text. Absent while the current revision has not been sent yet.
     */
    public const SENT_HASH = '_minos_sent_hash';

    /**
     * `1` when the plain text was longer than the gateway assesses: only its first 3000
     * characters were sent, so no verdict covers the whole comment.
     */
    public const CUT = '_minos_cut';

    /**
     * `1` while a comment stands published by the plugin's own fail-open decision, so a
     * verdict that arrives later may still be applied to it; also while the plugin's own
     * approval on a verdict is unfinished (another plugin's hook threw after WordPress
     * approved it). A person's status change after that publication removes it: a person's
     * decision stands. An edit sends the comment again, held.
     */
    public const AUTO_PUBLISHED = '_minos_auto_published';

    /**
     * `1` while a comment stands held by the failure mode because no verdict came in time, and
     * nobody changed its status since: a verdict that arrives later is still applied to it
     * (shared rule A6). A person's status change removes it, as it does {@see AUTO_PUBLISHED};
     * an edit sends the comment again.
     */
    public const AUTO_HELD = '_minos_auto_held';

    /**
     * When the comment was settled (unix seconds): its verdict, or the failure mode. Thirty
     * days later every `_minos_*` key of the comment goes but {@see RELAYED} ({@see Retention}).
     */
    public const DECIDED_AT = '_minos_decided_at';

    /**
     * `1` when the failure mode applied because no verdict could arrive in time (the receive
     * timeout passed): such a comment was never assessed, so an edit sends it again.
     */
    public const TIMED_OUT = '_minos_timed_out';

    /** The profile the comment was sent on, for the report of a wrong verdict. */
    public const SENT_PROFILE = '_minos_profil';

    /** The verdict's `wersja` (16 hex characters), absent when it carried none. */
    public const VERSION = '_minos_wersja';

    /**
     * What a moderator last decided about a comment with a verdict, as a label of the gateway
     * (`bezpieczne` or `zablokowane`): the same decision again is not reported again
     * ({@see Decisions}).
     */
    public const MODERATOR_LABEL = '_minos_decyzja';

    /** How many of the moderators' decisions about the comment were reported as wrong verdicts. */
    public const REPORTED = '_minos_zgloszenia';

    /**
     * The comment's text left the forum with a report: when, under which key and with which
     * item id ({@see RelayedMark}). A moderator may withdraw it from the review. It goes
     * {@see Retention::DAYS} days after that moment, not with the other keys of the comment.
     */
    public const RELAYED = '_minos_przekazany';

    /** Every key above: what `uninstall.php` deletes. */
    public const ALL = [
        self::STATUS, self::WAITING, self::HELD_AT, self::REVISION, self::SUBMITTED_AT, self::WP_APPROVED, self::RETRY_AT,
        self::ATTEMPTS, self::ORIGINAL, self::MASKED, self::SUPPORT, self::SUPPORT_AFTER_DECISION, self::CATEGORIES,
        self::ERROR, self::SENT_CHARS, self::SENT_HASH, self::CUT, self::AUTO_PUBLISHED, self::AUTO_HELD, self::TIMED_OUT,
        self::DECIDED_AT, self::SENT_PROFILE, self::VERSION, self::MODERATOR_LABEL, self::REPORTED, self::RELAYED,
    ];

    /** {@see STATUS} of a comment waiting for its verdict (a wire-style value, Polish). */
    public const PENDING = 'oczekuje';

    /** {@see STATUS} of a comment that got no verdict (the contract's `nieocenione`). */
    public const UNASSESSED = 'nieocenione';

    /**
     * {@see ERROR} when the masked text could not be written in place of the content
     * (WordPress refused the update, or stored something else): the comment stays held.
     */
    public const ERROR_MASKED_WRITE = 'zapis_zamaskowanej_nieudany';

    /**
     * {@see ERROR} when the plugin was switched on without a usable key or webhook secret,
     * so it sent nothing and the failure mode applied.
     */
    public const ERROR_NOT_CONFIGURED = 'brak_konfiguracji';

    /**
     * {@see ERROR} when the comment has no text to assess (only a link, only an image with
     * or without its alternative text, formatting around nothing): nothing was sent, and the
     * failure mode applied at once (shared rule F7). The plugin's own code, not the gateway's
     * `brak_tekstu`, which answers a request that carried an empty item.
     */
    public const ERROR_NO_TEXT = 'brak_tekstu_do_oceny';

    /**
     * {@see ERROR} when the comment's text could not be read whole ({@see Text::extract}: not
     * valid UTF-8, or a PCRE limit): nothing was sent in its place, and the failure mode
     * applied at once (shared rules F7, S1).
     */
    public const ERROR_UNREADABLE = 'tekst_nieodczytany';
}
