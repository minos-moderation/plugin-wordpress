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
    /**
     * Seconds the withdrawals of a deactivation or a removal may take together, one request a
     * site of at most {@see ReportSender::TIMEOUT_S}: on one site that one request, on a
     * network as many as fit. The administrator is told about the sites that were not reached.
     */
    public const TOTAL_S = 30;

    /** How many sites the e-mail names. */
    private const SITES_NAMED = 50;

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
     * once in each site. One the gateway does not confirm stays queued and goes out when the
     * plugin is activated again, or is tried once more when it is deleted; when texts may be
     * left at the review, that is logged and the administrator gets an e-mail, since no admin
     * page of the plugin will say it. A forum that never relayed a text and has the consent off
     * sends nothing. It never stops the deactivation.
     *
     * First of all each site records that it is leaving ({@see Settings::leaving}): WordPress
     * keeps the plugin active meanwhile, and a run that starts or goes on while the gateway is
     * asked would send a text after its withdrawal.
     *
     * @param string $scope {@see Platform::THIS_SITE}, or {@see Platform::NETWORK} when it is
     *     deactivated for the whole network.
     * @return void
     */
    public function beforeDeactivation(string $scope = Platform::THIS_SITE): void
    {
        $this->leaveIn($scope);
        $this->tell($this->withdrawIn($scope, false), $scope, __('Wtyczka Minos została dezaktywowana, ale brama nie potwierdziła wycofania zgody na przekazywanie tekstów komentarzy do sprawdzenia przez człowieka. Teksty przekazane wcześniej ze zgłoszeniami błędnych werdyktów mogą nadal być u recenzentów. Wycofanie czeka i zostanie ponowione dopiero po ponownej aktywacji wtyczki. Aktywuj ją i poczekaj, aż z Ustawienia → Minos zniknie informacja o czekającym wycofaniu, albo poproś operatora usługi Minos o wycofanie wszystkich zgłoszeń Twojego klucza, zanim klucz zostanie unieważniony.', 'minos-moderation'));
    }

    /**
     * Before the plugin's data goes (shared rule R7): every site withdraws everything while its
     * key is still stored, all within {@see TOTAL_S} seconds; also a site that has the consent
     * off and no record of a relayed text, because a restored backup may have lost the record.
     * It never stops the removal: when the gateway did not confirm, the administrator is told by
     * e-mail and in the server's error log, the two ways left once the plugin and its log are
     * gone.
     *
     * First of all each site records that it is leaving, as in {@see beforeDeactivation}:
     * WordPress deletes a plugin that is still active in single sites of a network.
     *
     * @return void
     */
    public function beforeUninstall(): void
    {
        $this->leaveIn(Platform::EVERY_SITE);
        $left = $this->withdrawIn(Platform::EVERY_SITE, true);
        if ($left !== []) {
            $this->wp->serverLog(sprintf('Minos: the plugin was deleted, and the gateway did not confirm the withdrawal of the texts relayed to human review (sites: %d).', count($left)));
        }
        $this->tell($left, Platform::EVERY_SITE, __('Wtyczka Minos została usunięta, ale brama nie potwierdziła wycofania zgody na przekazywanie tekstów komentarzy do sprawdzenia przez człowieka. Jeśli wcześniej przekazano jakieś teksty ze zgłoszeniami błędnych werdyktów, mogą one pozostać u recenzentów do końca ich okresu przechowywania. Ta wiadomość przychodzi także wtedy, gdy zgoda była wyłączona, bo zapis o przekazanych tekstach mógł zniknąć po odtworzeniu bazy z kopii zapasowej. Usunięta wtyczka nie ponowi wycofania: poproś operatora usługi Minos o wycofanie wszystkich zgłoszeń Twojego klucza, zanim klucz zostanie unieważniony.', 'minos-moderation'));
    }

    /**
     * Records in each site that the plugin is leaving it ({@see Settings::leaving}), before the
     * gateway is asked for any of them. A site that fails stops no other.
     *
     * @param string $scope A scope of {@see Platform::eachSite}.
     * @return void
     */
    private function leaveIn(string $scope): void
    {
        try {
            $this->wp->eachSite($scope, function (): void {
                try {
                    $this->settings->setLeaving(true);
                } catch (\Throwable $e) {
                    $this->log->failure(Log::STEP_WITHDRAWAL, 0);
                }
            });
        } catch (\Throwable $e) {
            $this->log->failure(Log::STEP_WITHDRAWAL, 0);
        }
    }

    /**
     * Withdraws everything in each site, now, within {@see TOTAL_S} seconds. A site whose turn
     * comes too late, or fails, stops no other: its withdrawal is queued like any other, and it
     * is among those answered.
     *
     * @param string $scope  A scope of {@see Platform::eachSite}.
     * @param bool   $always Also in the sites that neither have the consent on nor a record of a
     *     relayed text ({@see mayHaveRelayed}): in the time the others leave.
     * @return array<int,string> The addresses of the sites whose texts may be left at the review.
     */
    private function withdrawIn(string $scope, bool $always): array
    {
        $until = $this->wp->now() + self::TOTAL_S;
        $left = [];
        $later = [];
        $withdraw = function () use ($until, $always, &$left): void {
            try {
                if ($this->withdrawNow($until, $always)) {
                    return;
                }
            } catch (\Throwable $e) {
                $this->log->failure(Log::STEP_WITHDRAWAL, 0);
            }
            $left[] = $this->wp->siteUrl();
            $this->log->record(0, null, Log::WITHDRAWAL_UNCONFIRMED);
        };
        $first = function (int $site) use ($withdraw, $always, &$later): void {
            if ($always && !$this->mayHaveRelayed()) {
                $later[$site] = true;
                return;
            }
            $withdraw();
        };
        $second = static function (int $site) use ($withdraw, &$later): void {
            if (isset($later[$site])) {
                $withdraw();
            }
        };
        $unread = false;
        foreach ($always ? [$first, $second] : [$first] as $step) {
            try {
                $this->wp->eachSite($scope, $step);
            } catch (\Throwable $e) {
                $unread = true;
            }
        }
        if ($unread) {
            // Which sites are left is not known, so the administrator has to hear of it.
            $left[] = __('pozostałe witryny (nie udało się ich odczytać)', 'minos-moderation');
        }
        return $left;
    }

    /**
     * Whether the current site has the consent on or a record of a text that left it.
     *
     * @return bool The answer; true when the database did not give one.
     */
    private function mayHaveRelayed(): bool
    {
        try {
            $this->settings->refresh();
            return $this->settings->consent() || $this->queue->relayed() !== [];
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Withdraws everything in the current site and asks the gateway once.
     *
     * @param int  $until  The moment the request must end by, in unix seconds.
     * @param bool $always Whenever a key is set, and only the gateway's confirmation counts;
     *     otherwise a site that {@see mayHaveRelayed} nothing sends nothing.
     * @return bool Whether no text is left at the review.
     * @throws \RuntimeException When the withdrawal is not stored.
     */
    private function withdrawNow(int $until, bool $always): bool
    {
        $this->settings->refresh();
        if ($always || $this->mayHaveRelayed()) {
            $this->withdrawEverything();
        }
        $key = $this->settings->fingerprint();
        $this->sender->sendWithdrawals($until);
        return $this->queue->relayed() === [] && !($always && $this->queue->isWithdrawing($key));
    }

    /**
     * Tells the administrator, by e-mail, which sites' texts may be left at the review.
     *
     * @param array<int,string> $left  The sites' addresses; none: nothing to tell.
     * @param string            $scope The scope that was gone through.
     * @param string            $text  What happened, and what to do.
     * @return void
     */
    private function tell(array $left, string $scope, string $text): void
    {
        if ($left === []) {
            return;
        }
        $network = $scope !== Platform::THIS_SITE && $this->wp->isMultisite();
        if ($network) {
            $text .= "\n\n" . sprintf(__('Dotyczy witryn (%d):', 'minos-moderation'), count($left)) . "\n"
                . implode("\n", array_slice($left, 0, self::SITES_NAMED)) . (count($left) > self::SITES_NAMED ? "\n…" : '');
        }
        try {
            $this->wp->mailAdministrator(__('Minos: nie potwierdzono wycofania zgody', 'minos-moderation'), $text, $network);
        } catch (\Throwable $e) {
            // Another plugin's mail hook: the log has it, and the deactivation or removal goes on.
            $this->wp->serverLog('Minos: the e-mail about an unconfirmed withdrawal was not sent.');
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
