<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * Keeps what the plugin stores about a comment for 30 days after it was settled (shared
 * rule A8): then every `_minos_*` key of the comment goes, the kept original of a
 * masked comment, the masked text a moderator was shown, the verdict and its categories
 * among them. The comment itself stays as it is.
 *
 * The mark that the comment's text was handed to the review ({@see Meta::RELAYED}) has an end
 * of its own, {@see DAYS} days after the handover: a report may go up to that long after the
 * comment was settled, and a moderator may withdraw the text until then. It goes whatever
 * became of the report, of the consent, of the key and of a withdrawal, which names the key and
 * the item itself. A mark without a date, or with one more than a day ahead (the clock was
 * wrong), gets the moment of the first run that finds it, so it goes {@see DAYS} days after
 * that; a value that names no text goes at once.
 *
 * Hourly (WP-Cron), at most {@see BATCH} comments and as many marks a run, also while moderation
 * is switched off: it removes the plugin's own data and changes no comment. Every row a run
 * reads it removes or dates, so the next run reads others. A comment waiting for a
 * new revision's verdict has no {@see Meta::DECIDED_AT}, so only that mark goes from it.
 */
final class Retention
{
    /** The WP-Cron action. */
    public const HOOK = 'minos_moderation_cleanup';

    /** How long the data of a settled comment is kept. */
    public const DAYS = 30;

    /** The most comments, and the most marks, one run handles. */
    public const BATCH = 200;

    /** @var Platform */
    private $wp;

    /** @var Log */
    private $log;

    /**
     * @param Platform $wp  The WordPress adapter.
     * @param Log      $log The administrator's log.
     */
    public function __construct(Platform $wp, Log $log)
    {
        $this->wp = $wp;
        $this->log = $log;
    }

    /**
     * Makes sure the hourly run is scheduled.
     *
     * @return void
     */
    public function ensureScheduled(): void
    {
        $this->wp->ensureRecurring(self::HOOK, 'hourly');
    }

    /**
     * One run: the data of comments settled more than {@see DAYS} days ago goes, and so do the
     * marks of texts handed over more than {@see DAYS} days ago.
     *
     * @return void
     */
    public function run(): void
    {
        $now = $this->wp->now();
        $cutoff = $now - self::DAYS * 86400;
        foreach ($this->wp->commentIdsDecidedBefore($cutoff, self::BATCH) as $id) {
            try {
                foreach (Meta::ALL as $key) {
                    if ($key !== Meta::RELAYED) {
                        $this->wp->deleteMeta($id, $key);
                    }
                }
            } catch (\Throwable $e) {
                // One comment's failure stops no other; the next run tries it again.
                $this->log->failure(Log::STEP_RETENTION, $id);
            }
        }
        try {
            $marks = $this->wp->relayedMarks($cutoff, $now + 86400, self::BATCH);
        } catch (\Throwable $e) {
            $this->log->failure(Log::STEP_RETENTION, 0);
            return;
        }
        foreach ($marks as ['id' => $id, 'mark' => $mark]) {
            try {
                $this->endOrDate($id, $mark, $now, $cutoff);
            } catch (\Throwable $e) {
                $this->log->failure(Log::STEP_RETENTION, $id);
            }
        }
    }

    /**
     * Removes a mark past its end, or one that names no text, and dates any other one it was
     * given. Only over the value that was read: a text may be handed over again meanwhile, or
     * withdrawn.
     *
     * @param int    $id     The comment.
     * @param string $mark   Its {@see Meta::RELAYED}.
     * @param int    $now    The moment of the run.
     * @param int    $cutoff The moment {@see DAYS} days before it.
     * @return void
     * @throws \RuntimeException When the database refused.
     */
    private function endOrDate(int $id, string $mark, int $now, int $cutoff): void
    {
        $at = RelayedMark::handedOverAt($mark);
        $text = RelayedMark::relayed($mark);
        if ($text === null || ($at !== null && $at < $cutoff)) {
            $this->wp->removeMeta($id, Meta::RELAYED, $mark);
        } else {
            $this->wp->replaceMeta($id, Meta::RELAYED, RelayedMark::of($now, $text['key'], $text['item']), $mark);
        }
    }
}
