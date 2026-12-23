<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * Sends what waits in {@see ReportQueue}, every five minutes from WP-Cron: withdrawals of the
 * consent first, whatever the switch (shared rules F3, R6), then reports of wrong verdicts
 * while moderation is switched on.
 *
 * What an answer to a report means (shared rule R4):
 * - `200` is final, whatever `przekazanie` says; `odrzucone` tells the administrator that the
 *   consented text was lost;
 * - `429`, `408`, any `5xx` (the key store's `503`s too: the key stays, F11), another `2xx` or
 *   no answer: the same report again, after `ponow_za_s`, else after a minute, doubling up to
 *   an hour, until it is {@see Retention::DAYS} days old; the run stops there. The pause of
 *   the assessments ({@see Log::pause}) is neither kept nor started: reports have a pool of
 *   their own at the gateway;
 * - anything else is a configuration error: logged by its code, told to the administrator,
 *   never sent again.
 *
 * A withdrawal is kept until the gateway confirms it: the same retries, and an hourly one
 * after a refusal, which the administrator is told about. It goes out only under the key it is
 * for. One narrow end without a `200`: a withdrawal the gateway refused because it does not
 * know the key (`401 brak_klucza`) is forgotten {@see Retention::DAYS} days after the first
 * such refusal, because no key can ever send it.
 *
 * A run may take minutes, so nothing it read at its start counts: right before each request
 * its row is taken in one conditional write ({@see ReportQueue::claimReport}), and the switch,
 * the key and the consent are read again. The age of a request on its way counts from that
 * moment, not from the start of the run.
 */
final class ReportSender
{
    /** The WP-Cron action. */
    public const HOOK = 'minos_moderation_reports';

    /** The gateway's routes. */
    public const REPORT_PATH = '/api/v1/b2b/zgloszenia';
    public const WITHDRAWAL_PATH = '/api/v1/b2b/zgloszenia/wycofanie';

    /** Seconds one request may take, connection included. */
    public const TIMEOUT_S = 10;

    /** The most requests one run sends of each kind. */
    public const BATCH = 20;

    /** `przekazanie`: the review refused the text for good. */
    private const TEXT_REFUSED = 'odrzucone';

    /** Every `przekazanie` that says the text is not at the review (the contract's table). */
    private const NOT_RELAYED = [self::TEXT_REFUSED, 'wylaczone', 'bez_tresci'];

    /** What one request ended with. */
    private const DONE = 'done';
    private const WAIT = 'wait';
    private const REFUSED = 'refused';

    /** No request went: the row is another run's, not due, or gone. */
    private const SKIPPED = 'skipped';

    /** @var Platform */
    private $wp;

    /** @var Settings */
    private $settings;

    /** @var ReportQueue */
    private $queue;

    /** @var Log */
    private $log;

    /** @var bool Whether this run sent a report with its text. */
    private $textSent = false;

    /**
     * @param Platform    $wp       The WordPress adapter.
     * @param Settings    $settings The settings.
     * @param ReportQueue $queue    What waits.
     * @param Log         $log      The administrator's log.
     */
    public function __construct(Platform $wp, Settings $settings, ReportQueue $queue, Log $log)
    {
        $this->wp = $wp;
        $this->settings = $settings;
        $this->queue = $queue;
        $this->log = $log;
    }

    /**
     * Makes sure the run is scheduled.
     *
     * @return void
     */
    public function ensureScheduled(): void
    {
        $this->wp->ensureRecurring(self::HOOK, Sweeper::SCHEDULE);
    }

    /**
     * {@see HOOK} action: one run.
     *
     * @return void
     */
    public function run(): void
    {
        $this->forgetOld();
        $this->withdrawWithoutConsent();
        $this->sendWithdrawals();
        $this->textSent = false;
        $this->sendReports();
        if ($this->textSent) {
            // One asked for while a text was on its way waited for it, and maybe nothing else
            // will send it: the plugin may have been deactivated meanwhile.
            $this->sendWithdrawals();
        }
    }

    /**
     * Forgets what is {@see Retention::DAYS} days old (shared rule A8), also while switched
     * off. A row that fails is left to the next run and stops no other (F6).
     *
     * @return void
     */
    private function forgetOld(): void
    {
        $cutoff = $this->wp->now() - Retention::DAYS * 86400;
        $this->settings->refresh();
        $current = $this->settings->fingerprint();
        $this->each([$this->queue, 'reports'], function (string $name, array $report) use ($cutoff): void {
            if ((int)($report['created'] ?? 0) < $cutoff && !$this->queue->inFlight($report)) {
                $this->queue->remove($name);
            }
        });
        $this->each([$this->queue, 'withdrawals'], function (string $name, array $row) use ($cutoff, $current): void {
            if (($row['open'] ?? false) !== true) {
                if ((int)($row['closed_at'] ?? 0) < $cutoff) {
                    $this->queue->removeUnchanged($name, $row);
                }
            } elseif (($row['key'] ?? '') !== $current && $this->queue->relayedUnder((string)$row['key']) === null) {
                // No text is left under a key that is no longer set: nothing to withdraw, and
                // nothing that could ever send it.
                $this->queue->removeUnchanged($name, $row);
            } elseif (ReportQueue::isHopeless($row) && (int)$row['refused_at'] < $cutoff) {
                $seen = $this->queue->relayedUnder((string)$row['key']);
                if (!$this->queue->removeUnchanged($name, $row)) {
                    return;
                }
                $this->log->record(0, 401, Log::WITHDRAWAL_DROPPED);
                if (($row['scope'] ?? '') === ReportQueue::ALL && $seen !== null
                    && ReportQueue::lastLeft($seen) <= (int)$row['refused_at']) {
                    $this->queue->forgetRelayed((string)$row['key'], $seen);
                }
            }
        });
    }

    /**
     * While the consent is off, every key a text left under has a withdrawal of everything on
     * its way, and no report holds a text: also when the consent went off without the settings
     * form, whose hook queues it ({@see Consent}) - a restored backup, an import, a change made
     * while the plugin was deactivated (shared rule R6).
     *
     * @return void
     */
    private function withdrawWithoutConsent(): void
    {
        try {
            if ($this->settings->consentNow()) {
                return;
            }
            $asked = [];
            foreach ($this->queue->withdrawals() as $row) {
                if (($row['open'] ?? false) === true && ($row['scope'] ?? '') === ReportQueue::ALL) {
                    $asked[(string)$row['key']] = true;
                }
            }
            foreach (array_keys(array_diff_key($this->queue->relayed(), $asked)) as $key) {
                $this->queue->withdraw(ReportQueue::ALL, '', (string)$key);
            }
            $this->queue->dropTexts(null);
        } catch (\Throwable $e) {
            $this->log->failure(Log::STEP_WITHDRAWAL, 0);
        }
    }

    /**
     * Does a step for every row, each on its own.
     *
     * @param callable():array<string,array<string,mixed>>  $rows Reads them: name → row.
     * @param callable(string,array<string,mixed>):void     $step What to do.
     * @return void
     */
    private function each(callable $rows, callable $step): void
    {
        try {
            $rows = $rows();
        } catch (\Throwable $e) {
            $this->log->failure(Log::STEP_RETENTION, 0);
            return;
        }
        foreach ($rows as $name => $row) {
            try {
                $step($name, $row);
            } catch (\Throwable $e) {
                $this->log->failure(Log::STEP_RETENTION, (int)($row['comment'] ?? 0));
            }
        }
    }

    /**
     * Sends the withdrawals that are due under the current key: of everything first, so that
     * neither the number of single ones nor a refusal of one keeps it waiting.
     *
     * @param int|null $until The plugin is being deactivated or deleted, and there may be no
     *     later run: one request, even while a report with a text is on its way, that ends by
     *     this moment (unix seconds). A confirmation does not cover that text, so
     *     the withdrawal then stays open. Null for a run of WP-Cron.
     * @return void
     */
    public function sendWithdrawals(?int $until = null): void
    {
        $open = [ReportQueue::ALL => [], ReportQueue::ONE => []];
        try {
            foreach ($this->queue->withdrawals() as $name => $row) {
                if (($row['open'] ?? false) === true) {
                    $open[($row['scope'] ?? '') === ReportQueue::ALL ? ReportQueue::ALL : ReportQueue::ONE][] = $name;
                }
            }
        } catch (\Throwable $e) {
            $this->log->failure(Log::STEP_WITHDRAWAL, 0);
            return;
        }
        $sent = 0;
        foreach (array_merge($open[ReportQueue::ALL], $open[ReportQueue::ONE]) as $name) {
            if ($sent >= ($until === null ? self::BATCH : 1)) {
                return;
            }
            try {
                $end = $this->sendWithdrawal($name, $until);
            } catch (\Throwable $e) {
                // Kept: a later run sends it again.
                $this->log->failure(Log::STEP_WITHDRAWAL, 0);
                $end = self::DONE;
            }
            if ($end === self::WAIT) {
                return;
            }
            $sent += $end === self::SKIPPED ? 0 : 1;
        }
    }

    /**
     * Sends one withdrawal and records the answer.
     *
     * @param string   $name  Its option.
     * @param int|null $until As {@see sendWithdrawals}.
     * @return string {@see DONE}, {@see WAIT}, {@see REFUSED} or {@see SKIPPED}.
     */
    private function sendWithdrawal(string $name, ?int $until): string
    {
        $this->settings->refresh();
        $apiKey = $this->settings->apiKey();
        $key = Settings::fingerprintOf($apiKey);
        $timeout = $until === null ? self::TIMEOUT_S : min(self::TIMEOUT_S, $until - $this->wp->now());
        if ($timeout < 1) {
            return self::WAIT;
        }
        // In this order: a text that starts on its way after the second line is not in `$seen`,
        // so the confirmation does not make the plugin forget it.
        $seen = $this->queue->relayedUnder($key);
        $textOut = $this->queue->textInFlight();
        if ($textOut && $until === null) {
            return self::WAIT;
        }
        $row = $this->queue->row($name);
        if ($row === null || ($row['key'] ?? '') !== $key) {
            return self::SKIPPED;
        }
        $row = $this->queue->claimWithdrawal($name);
        if ($row === null) {
            return self::SKIPPED;
        }
        $all = ($row['scope'] ?? '') === ReportQueue::ALL;
        $answer = $this->post(self::WITHDRAWAL_PATH, $apiKey, $all ? ['wszystkie' => true] : ['id' => (string)$row['item']],
            $timeout, Log::STEP_WITHDRAWAL, 0);
        // Only the gateway's own confirmation ends it: a page served in its place does not.
        $confirmed = $answer['status'] === 200 && ($answer['data']['wycofano'] ?? null) === true;
        if ($confirmed && ($textOut || $this->queue->textInFlight())) {
            // A text on its way may reach the review after this: asked for again once it has.
            $this->answered($name, $row, ['retry_at' => $this->wp->now()]);
            return self::WAIT;
        }
        if ($confirmed) {
            $closed = $this->answered($name, $row, ['open' => false, 'closed_at' => $this->wp->now(), 'code' => '']);
            if ($all && $closed) {
                $this->queue->forgetRelayed($key, $seen);
                if ($this->queue->relayed() === []) {
                    $this->wp->deleteMetaEverywhere(Meta::RELAYED);
                }
            }
            return self::DONE;
        }
        $wait = self::retryable($answer['status']) || $answer['status'] === 200;
        if ($answer['code'] !== ($row['code'] ?? '')) {
            // Once for each new reason: an hourly repeat would push everything else out.
            $this->log->record(0, $answer['status'], $answer['code']);
        }
        $attempts = (int)($row['attempts'] ?? 0) + 1;
        $pause = $wait ? $answer['wait'] ?? Submission::backoff($attempts) : Submission::MAX_BACKOFF_S;
        $refusedAt = (int)($row['refused_at'] ?? 0);
        if ($refusedAt === 0 && $answer['status'] === 401 && $answer['code'] === ReportQueue::UNKNOWN_KEY) {
            $refusedAt = $this->wp->now();
        }
        $this->answered($name, $row, ['attempts' => $attempts, 'retry_at' => $this->wp->now() + $pause,
            'http' => $answer['status'], 'code' => $answer['code'], 'refused_at' => $refusedAt]);
        return $wait ? self::WAIT : self::REFUSED;
    }

    /**
     * Records the answer to a withdrawal, unless it was asked for again meanwhile: the answer
     * says nothing about that one.
     *
     * @param string              $name   Its option.
     * @param array<string,mixed> $row    The withdrawal as it was sent.
     * @param array<string,mixed> $change The fields to change.
     * @return bool Whether it was the same one.
     * @throws \RuntimeException When it is not stored.
     */
    private function answered(string $name, array $row, array $change): bool
    {
        return $this->queue->change($name, static function (array $now) use ($row, $change): ?array {
            return ($now['asked'] ?? '') === ($row['asked'] ?? '') ? $change + ['started' => 0] + $now : null;
        }) !== null;
    }

    /**
     * Sends the reports that are due, until one answer asks to wait, moderation is switched
     * off or the plugin is being deactivated.
     *
     * @return void
     */
    private function sendReports(): void
    {
        $sent = 0;
        try {
            $names = array_keys($this->queue->reports());
        } catch (\Throwable $e) {
            $this->log->failure(Log::STEP_REPORT, 0);
            return;
        }
        foreach ($names as $name) {
            if ($sent >= self::BATCH) {
                return;
            }
            $report = null;
            try {
                // An administrator may have switched it off, or changed the key, meanwhile.
                $this->settings->refresh();
                if (!$this->settings->isActive() || $this->settings->leaving()) {
                    return;
                }
                $report = $this->queue->claimReport($name);
                if ($report === null) {
                    continue; // not due, taken by another run, or gone
                }
                $sent++;
                if ($this->sendReport($name, $report) === self::WAIT) {
                    return;
                }
            } catch (\Throwable $e) {
                // Shared rule F6: the others go on, and this one is sent again.
                $this->log->failure(Log::STEP_REPORT, (int)($report['comment'] ?? 0));
            }
        }
    }

    /**
     * Sends one report and records the answer.
     *
     * The order guards the consent. The report is taken and marked as on its way with its text
     * first, so a withdrawal queued from then on waits for it; only then are the consent and
     * the report's text read, from the database: a consent withdrawn before that moment is seen
     * here, one withdrawn after it is sent after this request. The key works the same way: once
     * the text is recorded under it the settings form keeps it, and one replaced just before is
     * seen here, so a text never leaves under a key that can no longer withdraw it.
     *
     * @param string              $name   Its option.
     * @param array<string,mixed> $report The report, taken by this run.
     * @return string {@see DONE}, {@see WAIT} or {@see REFUSED}.
     */
    private function sendReport(string $name, array $report): string
    {
        $commentId = (int)$report['comment'];
        $item = (string)$report['item'];
        $apiKey = $this->settings->apiKey();
        $key = Settings::fingerprintOf($apiKey);
        $text = '';
        $relayedBefore = '';
        if ($report['text_out'] === true) {
            $consent = $this->settings->consentNow();
            $now = $this->queue->row($name);
            if ($now === null) {
                return self::DONE; // forgotten meanwhile, and so not to be sent
            }
            $text = $consent ? (string)$now['text'] : '';
            if ($text === '') {
                $this->finished($name, $report, ['text' => '', 'text_out' => false]);
            } else {
                $this->queue->markRelayed($key, $name);
                $this->settings->refresh();
                if ($this->settings->apiKey() !== $apiKey) {
                    $this->queue->settleRelayed($key, $name, false);
                    $this->finished($name, $report, ['started' => 0, 'text_out' => false]);
                    return self::WAIT; // the next run sends it under the new key
                }
                $this->textSent = true;
                $relayedBefore = $this->wp->meta($commentId, Meta::RELAYED);
                if ($this->wp->comment($commentId) !== null) {
                    $this->wp->setMeta($commentId, Meta::RELAYED, $key . ' ' . $item);
                }
            }
        }
        $answer = $this->post(self::REPORT_PATH, $apiKey, self::body($report, $text), self::TIMEOUT_S,
            Log::STEP_REPORT, $commentId);
        $end = $this->recordAnswer($name, $report, $answer);
        if ($text !== '') {
            try {
                $this->recordText($name, $report, $answer, $key, $relayedBefore);
            } catch (\Throwable $e) {
                // The text counts as relayed, as it did when it left.
                $this->log->failure(Log::STEP_WITHDRAWAL, $commentId);
            }
        }
        return $end;
    }

    /**
     * Records what an answer means for the report itself (shared rule R4).
     *
     * @param string              $name   Its option.
     * @param array<string,mixed> $report The report as it was taken.
     * @param array<string,mixed> $answer What {@see post} answered.
     * @return string {@see DONE}, {@see WAIT} or {@see REFUSED}.
     */
    private function recordAnswer(string $name, array $report, array $answer): string
    {
        $commentId = (int)$report['comment'];
        if ($answer['status'] === 200) {
            $this->queue->remove($name);
            $this->log->clearReportError();
            if (($answer['data']['przekazanie'] ?? null) === self::TEXT_REFUSED) {
                $this->log->record($commentId, 200, self::TEXT_REFUSED);
                $this->log->textLost();
            }
            return self::DONE;
        }
        if (!self::retryable($answer['status'])) {
            $this->queue->remove($name);
            $this->log->record($commentId, $answer['status'], $answer['code']);
            $this->log->reportError($answer['status'], $answer['code']);
            return self::REFUSED;
        }
        if ($answer['code'] !== $report['code']) {
            $this->log->record($commentId, $answer['status'], $answer['code']);
        }
        $this->finished($name, $report, ['started' => 0, 'text_out' => false, 'code' => $answer['code'],
            'retry_at' => $this->wp->now() + ($answer['wait'] ?? Submission::backoff((int)$report['attempts']))]);
        return self::WAIT;
    }

    /**
     * Records whether a text that was sent is at the review. It is unless the gateway itself
     * says otherwise: it checks a report before it relays the text, so its own `4xx` relayed
     * nothing, while no answer, a `5xx` or a proxy's page may hide that it did.
     *
     * @param string              $name          The report's option.
     * @param array<string,mixed> $report        The report.
     * @param array<string,mixed> $answer        What {@see post} answered.
     * @param string              $key           The fingerprint of the key it went under.
     * @param string              $relayedBefore The comment's {@see Meta::RELAYED} before.
     * @return void
     * @throws \RuntimeException When it is not stored; then the text counts as relayed.
     */
    private function recordText(string $name, array $report, array $answer, string $key, string $relayedBefore): void
    {
        $commentId = (int)$report['comment'];
        $refused = $answer['own'] && $answer['status'] >= 400 && $answer['status'] < 500;
        $dropped = $answer['status'] === 200 && in_array($answer['data']['przekazanie'] ?? null, self::NOT_RELAYED, true);
        if (!$refused && !$dropped) {
            $this->queue->settleRelayed($key, $name, true);
            $this->queue->reopenWithdrawnSince((string)$report['item'], $key, (int)$report['started']);
            return;
        }
        $this->queue->settleRelayed($key, $name, false);
        if ($relayedBefore === '') {
            $this->wp->deleteMeta($commentId, Meta::RELAYED);
        } elseif ($this->wp->comment($commentId) !== null) {
            $this->wp->setMeta($commentId, Meta::RELAYED, $relayedBefore);
        }
    }

    /**
     * Changes a report this run took: as it is stored now (a withdrawal may have deleted its
     * text meanwhile), and only while no later run took it over.
     *
     * @param string              $name   Its option.
     * @param array<string,mixed> $report The report as it was taken.
     * @param array<string,mixed> $change The fields to change.
     * @return void
     * @throws \RuntimeException When it is not stored.
     */
    private function finished(string $name, array $report, array $change): void
    {
        $this->queue->change($name, static function (array $now) use ($report, $change): ?array {
            return ($now['claim'] ?? '') === $report['claim'] ? $change + $now : null;
        });
    }

    /**
     * The request of a report (the contract's `POST /api/v1/b2b/zgloszenia`; shared rule R2).
     *
     * @param array<string,mixed> $report The report.
     * @param string              $text   The consented text, or '' for none.
     * @return array<string,mixed> The body.
     */
    private static function body(array $report, string $text): array
    {
        $body = [
            'id'       => (string)$report['item'],
            'wersja'   => (string)$report['wersja'] !== '' ? (string)$report['wersja'] : null,
            'zwrocona' => ['kwalifikacja' => (string)$report['from'],
                'kategoria' => (string)$report['category'] !== '' ? (string)$report['category'] : null],
            'poprawna' => ['kwalifikacja' => (string)$report['to'], 'kategoria' => null],
            'profil'   => (string)$report['profile'],
        ];
        return $text === '' ? $body : $body + ['zgoda' => true, 'tekst' => $text];
    }

    /**
     * Whether an answer leaves the same request worth sending again.
     *
     * @param int|null $status The HTTP status, or null for no answer.
     * @return bool The answer.
     */
    private static function retryable(?int $status): bool
    {
        return $status === null || $status === 408 || $status === 429 || $status >= 500
            || ($status > 200 && $status < 300);
    }

    /**
     * One request. An exception on the way (another plugin's HTTP hook) is no answer: the
     * request may have left.
     *
     * @param string              $path      The route.
     * @param string              $apiKey    The key.
     * @param array<string,mixed> $body      The body.
     * @param int                 $timeoutS  Seconds it may take.
     * @param string              $step      The step to record an exception under.
     * @param int                 $commentId The comment, or 0.
     * @return array{status:int|null,data:array<string,mixed>,code:string,own:bool,wait:int|null}
     *     The status, the decoded body, the refusal's code (or `http_<status>`, or
     *     {@see Log::NO_ANSWER}), whether that code is the gateway's own, and its `ponow_za_s`,
     *     at most a day.
     */
    private function post(string $path, string $apiKey, array $body, int $timeoutS, string $step, int $commentId): array
    {
        try {
            $answer = $this->wp->post(
                $this->settings->all()['gateway_url'] . $path,
                ['Content-Type' => 'application/json', 'X-Gateway-Key' => $apiKey],
                (string)json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $timeoutS
            );
        } catch (\Throwable $e) {
            $this->log->failure($step, $commentId);
            $answer = ['status' => null, 'body' => ''];
        }
        $data = json_decode($answer['body'], true);
        $error = Submission::error($answer['body']);
        return [
            'status' => $answer['status'],
            'data'   => is_array($data) ? $data : [],
            'code'   => $error['kod'] ?? ($answer['status'] === null ? Log::NO_ANSWER : 'http_' . $answer['status']),
            'own'    => $error['kod'] !== null,
            'wait'   => $error['ponow_za_s'],
        ];
    }
}
