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
 * the item itself. A mark without a date gets one the first time a run finds it, so it goes
 * {@see DAYS} days after that.
 *
 * Hourly (WP-Cron), at most {@see BATCH} comments a run of each kind, also while moderation is
 * switched off: it removes the plugin's own data and changes no comment. Whatever a run handles
 * no longer matches its query, so the next one goes on from there. A comment waiting for a
 * new revision's verdict has no {@see Meta::DECIDED_AT}, so only that mark goes from it.
 */
final class Retention
{
    /** The WP-Cron action. */
    public const HOOK = 'minos_moderation_cleanup';

    /** How long the data of a settled comment is kept. */
    public const DAYS = 30;

    /** The most comments of each kind one run handles. */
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
        $this->each($this->wp->commentIdsBefore(Meta::DECIDED_AT, $cutoff, self::BATCH), function (int $id): void {
            foreach (Meta::ALL as $key) {
                if ($key !== Meta::RELAYED) {
                    $this->wp->deleteMeta($id, $key);
                }
            }
        });
        $undated = $this->wp->commentIdsRelayedWithoutADate(self::BATCH);
        $ended = $this->wp->commentIdsBefore(Meta::RELAYED, $cutoff, self::BATCH);
        $this->each(array_unique(array_merge($undated, $ended)), function (int $id) use ($now, $cutoff): void {
            $mark = $this->wp->meta($id, Meta::RELAYED);
            $at = RelayedMark::handedOverAt($mark);
            // Only over the mark that was read: a text may be handed over again meanwhile.
            if ($at === null && $mark !== '') {
                $this->wp->setMeta($id, Meta::RELAYED, RelayedMark::dated($now, $mark), $mark);
            } elseif ($at !== null && $at < $cutoff) {
                $this->wp->deleteMeta($id, Meta::RELAYED, $mark);
            }
        });
    }

    /**
     * Does a step for each comment. One comment's failure stops no other; the next run tries it
     * again.
     *
     * @param array<int,int>     $ids  The comments.
     * @param callable(int):void $step What to do.
     * @return void
     */
    private function each(array $ids, callable $step): void
    {
        foreach ($ids as $id) {
            try {
                $step($id);
            } catch (\Throwable $e) {
                $this->log->failure(Log::STEP_RETENTION, $id);
            }
        }
    }
}
