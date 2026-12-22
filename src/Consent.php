<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * Takes the forum's consent to hand a comment's text to human review back (shared rules R6,
 * R7): when the administrator switches it off, before the plugin is deactivated or deleted,
 * and for one comment when a moderator asks. Each is queued in {@see ReportQueue}, which
 * keeps it until the gateway confirms; {@see ReportSender} sends it.
 */
final class Consent
{
    /** @var Platform */
    private $wp;

    /** @var Settings */
    private $settings;

    /** @var ReportQueue */
    private $queue;

    /** @var ReportSender */
    private $sender;

    /** @var Log */
    private $log;

    /**
     * @param Platform     $wp       The WordPress adapter.
     * @param Settings     $settings The settings.
     * @param ReportQueue  $queue    Where a withdrawal waits.
     * @param ReportSender $sender   What sends it.
     * @param Log          $log      The administrator's log.
     */
    public function __construct(Platform $wp, Settings $settings, ReportQueue $queue, ReportSender $sender, Log $log)
    {
        $this->wp = $wp;
        $this->settings = $settings;
        $this->queue = $queue;
        $this->sender = $sender;
        $this->log = $log;
    }

    /**
     * `pre_update_option_{settings}` filter: the withdrawal is stored before the consent is
     * switched off. When it cannot be, the consent stays on, so the administrator sees it and
     * saves again; a consent switched off with no withdrawal would be a lost one.
     *
     * @param mixed $new The settings to store.
     * @param mixed $old The settings before.
     * @return mixed The settings to store.
     */
    public function beforeSettingsSaved($new, $old)
    {
        if (!self::switchedOff($old, $new)) {
            return $new;
        }
        try {
            $this->withdrawEverything();
        } catch (\Throwable $e) {
            $this->log->failure(Log::STEP_WITHDRAWAL, 0);
            if (function_exists('add_settings_error')) {
                add_settings_error(Settings::OPTION, 'minos_report_consent', __('Nie udało się zapisać wycofania zgody na przekazywanie tekstu, więc zgoda pozostaje włączona. Wyłącz ją ponownie.', 'minos-moderation'));
            }
            return is_array($new) ? ['report_consent' => true] + $new : $old;
        }
        return $new;
    }

    /**
     * `update_option_{settings}` action: the consent is off now. Asked for once more, because
     * a report may have read the consent as still on between the two writes.
     *
     * @param mixed $old The settings before.
     * @param mixed $new The settings now.
     * @return void
     */
    public function onSettingsSaved($old, $new): void
    {
        if (!self::switchedOff($old, $new)) {
            return;
        }
        try {
            $this->withdrawEverything();
        } catch (\Throwable $e) {
            // The one stored before the switch stands.
            $this->log->failure(Log::STEP_WITHDRAWAL, 0);
        }
    }

    /**
     * Withdraws one comment's text from the review: a moderator asked.
     *
     * @param int $commentId The comment.
     * @return bool Whether there was a text to withdraw, and the withdrawal is queued.
     * @throws \RuntimeException When it is not stored.
     */
    public function withdrawOne(int $commentId): bool
    {
        $relayed = explode(' ', $this->wp->meta($commentId, Meta::RELAYED), 2);
        if (count($relayed) !== 2) {
            return false;
        }
        [$key, $item] = $relayed;
        $this->queue->withdraw(ReportQueue::ONE, $item, $key);
        $this->wp->deleteMeta($commentId, Meta::RELAYED);
        return true;
    }

    /**
     * Before the plugin is deactivated: WP-Cron stops with it, so the withdrawal is tried now,
     * once. One the gateway does not confirm stays queued and goes out when the plugin is
     * activated again, or is tried once more when it is deleted. A forum that never relayed a
     * text and has the consent off sends nothing.
     *
     * @return void
     */
    public function beforeDeactivation(): void
    {
        try {
            if ($this->settings->consent() || $this->queue->relayed() !== []) {
                $this->withdrawEverything();
            }
            $this->sender->sendWithdrawals(false);
        } catch (\Throwable $e) {
            // Deactivating the plugin never fails on this.
            $this->log->failure(Log::STEP_WITHDRAWAL, 0);
        }
    }

    /**
     * Before the plugin's data goes (shared rule R7): everything is withdrawn, in one request
     * of at most {@see ReportSender::TIMEOUT_S} seconds, while the key is still stored. It
     * never stops the removal: when texts may be left at the review, the administrator is
     * told by e-mail, the one way left once the plugin is gone.
     *
     * @return void
     */
    public function beforeUninstall(): void
    {
        try {
            // One row under the current key, so one request, whatever else waited.
            $this->withdrawEverything();
            $this->sender->sendWithdrawals(true);
        } catch (\Throwable $e) {
            // The removal goes on.
        }
        try {
            if ($this->queue->relayed() !== []) {
                $this->wp->mailAdministrator(__('Minos: nie potwierdzono wycofania zgody', 'minos-moderation'),
                    __('Wtyczka Minos została usunięta, ale brama nie potwierdziła wycofania zgody na przekazywanie tekstów komentarzy do sprawdzenia przez człowieka. Teksty przekazane wcześniej ze zgłoszeniami błędnych werdyktów mogą pozostać u recenzentów do końca ich okresu przechowywania. Usunięta wtyczka nie ponowi wycofania: poproś operatora usługi Minos o wycofanie wszystkich zgłoszeń Twojego klucza, zanim klucz zostanie unieważniony.', 'minos-moderation'));
            }
        } catch (\Throwable $e) {
            // The removal goes on.
        }
    }

    /**
     * Queues the withdrawal of everything under the current key and under every key a text
     * left under. Every waiting report loses its text.
     *
     * @return void
     * @throws \RuntimeException When one is not stored.
     */
    private function withdrawEverything(): void
    {
        $keys = array_keys($this->queue->relayed());
        $keys[] = $this->settings->fingerprint();
        foreach (array_unique(array_filter($keys)) as $key) {
            $this->queue->withdraw(ReportQueue::ALL, '', (string)$key);
        }
        $this->queue->dropTexts(null);
    }

    /**
     * Whether a change of the settings takes the consent back.
     *
     * @param mixed $old The settings before.
     * @param mixed $new The settings after.
     * @return bool The answer.
     */
    private static function switchedOff($old, $new): bool
    {
        return Settings::normalise(is_array($old) ? $old : [])['report_consent']
            && !Settings::normalise(is_array($new) ? $new : [])['report_consent'];
    }
}
