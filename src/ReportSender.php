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
 * know the key (`401 brak_klucza`) is forgotten once it is {@see Retention::DAYS} days old,
 * because no key can ever send it.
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

    /** What one request ended with. */
    private const DONE = 'done';
    private const WAIT = 'wait';
    private const REFUSED = 'refused';

    /** @var Platform */
    private $wp;

    /** @var Settings */
    private $settings;

    /** @var ReportQueue */
    private $queue;

    /** @var Log */
    private $log;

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
        $this->sendWithdrawals(false);
        if ($this->settings->isActive()) {
            $this->sendReports();
        }
    }

    /**
     * Forgets what is {@see Retention::DAYS} days old (shared rule A8), also while switched
     * off, and any text a report still holds while the consent is off. A row that fails is
     * left to the next run and stops no other (F6).
     *
     * @return void
     */
    private function forgetOld(): void
    {
        $cutoff = $this->wp->now() - Retention::DAYS * 86400;
        $this->each($this->queue->reports(), function (string $name, array $report) use ($cutoff): void {
            if ((int)($report['created'] ?? 0) < $cutoff) {
                $this->queue->remove($name);
            }
        });
        $this->each($this->queue->withdrawals(), function (string $name, array $row) use ($cutoff): void {
            if (($row['open'] ?? false) !== true) {
                if ((int)($row['closed_at'] ?? 0) < $cutoff) {
                    $this->queue->remove($name);
                }
            } elseif (ReportQueue::isHopeless($row) && (int)$row['created'] < $cutoff) {
                $this->log->record(0, 401, Log::WITHDRAWAL_DROPPED);
                $this->queue->remove($name);
                if (($row['scope'] ?? '') === ReportQueue::ALL) {
                    $this->queue->forgetRelayed((string)$row['key'], (int)$row['refused_at']);
                }
            }
        });
        try {
            if (!$this->settings->consentNow()) {
                $this->queue->dropTexts(null);
            }
        } catch (\Throwable $e) {
            $this->log->failure(Log::STEP_RETENTION, 0);
        }
    }

    /**
     * Does a step for every row, each on its own.
     *
     * @param array<string,array<string,mixed>>             $rows Option name → row.
     * @param callable(string,array<string,mixed>):void $step What to do.
     * @return void
     */
    private function each(array $rows, callable $step): void
    {
        foreach ($rows as $name => $row) {
            try {
                $step($name, $row);
            } catch (\Throwable $e) {
                $this->log->failure(Log::STEP_RETENTION, (int)($row['comment'] ?? 0));
            }
        }
    }

    /**
     * Sends the withdrawals that are due under the current key.
     *
     * @param bool $lastChance Send every open one, due or not, even while a report with a
     *     text is on its way: the plugin is being deleted, and there is no later run.
     * @return void
     */
    public function sendWithdrawals(bool $lastChance): void
    {
        $key = $this->settings->fingerprint();
        if ($key === '') {
            return;
        }
        $sent = 0;
        try {
            if (!$lastChance && $this->queue->textInFlight()) {
                return;
            }
            $withdrawals = $this->queue->withdrawals();
        } catch (\Throwable $e) {
            $this->log->failure(Log::STEP_WITHDRAWAL, 0);
            return;
        }
        foreach ($withdrawals as $name => $row) {
            if ($sent >= self::BATCH) {
                return;
            }
            if (($row['open'] ?? false) !== true || ($row['key'] ?? '') !== $key
                || (!$lastChance && (int)($row['retry_at'] ?? 0) > $this->wp->now())) {
                continue;
            }
            $sent++;
            try {
                if ($this->sendWithdrawal($name, $row) === self::WAIT) {
                    return;
                }
            } catch (\Throwable $e) {
                // Kept as it was: the next run sends it again.
                $this->log->failure(Log::STEP_WITHDRAWAL, 0);
            }
        }
    }

    /**
     * Sends one withdrawal and records the answer.
     *
     * @param string              $name Its option.
     * @param array<string,mixed> $row  The withdrawal.
     * @return string {@see DONE}, {@see WAIT} or {@see REFUSED}.
     */
    private function sendWithdrawal(string $name, array $row): string
    {
        $started = $this->wp->now();
        $all = ($row['scope'] ?? '') === ReportQueue::ALL;
        $answer = $this->post(self::WITHDRAWAL_PATH, $all ? ['wszystkie' => true] : ['id' => (string)$row['item']],
            Log::STEP_WITHDRAWAL, 0);
        $now = $this->queue->row($name);
        if ($now === null || (int)($now['created'] ?? 0) !== (int)($row['created'] ?? 0)) {
            // Asked for again meanwhile: this answer says nothing about that one.
            return self::DONE;
        }
        // Only the gateway's own confirmation ends it: a page served in its place does not.
        if ($answer['status'] === 200 && ($answer['data']['wycofano'] ?? null) === true) {
            $this->queue->save($name, ['open' => false, 'closed_at' => $this->wp->now(), 'code' => ''] + $now);
            if ($all && $this->queue->forgetRelayed((string)$now['key'], $started)) {
                $this->wp->deleteMetaEverywhere(Meta::RELAYED);
            }
            return self::DONE;
        }
        $wait = self::retryable($answer['status']) || $answer['status'] === 200;
        $attempts = (int)($now['attempts'] ?? 0) + 1;
        if ($answer['code'] !== ($now['code'] ?? '')) {
            // Once for each new reason: an hourly repeat would push everything else out.
            $this->log->record(0, $answer['status'], $answer['code']);
        }
        $pause = $wait ? $answer['wait'] ?? Submission::backoff($attempts) : Submission::MAX_BACKOFF_S;
        $refusedAt = (int)($now['refused_at'] ?? 0);
        if ($refusedAt === 0 && $answer['status'] === 401 && $answer['code'] === ReportQueue::UNKNOWN_KEY) {
            $refusedAt = $this->wp->now();
        }
        $this->queue->save($name, ['attempts' => $attempts, 'retry_at' => $this->wp->now() + $pause,
            'http' => $answer['status'], 'code' => $answer['code'], 'refused_at' => $refusedAt] + $now);
        return $wait ? self::WAIT : self::REFUSED;
    }

    /**
     * Sends the reports that are due, until one answer asks to wait.
     *
     * @return void
     */
    private function sendReports(): void
    {
        $sent = 0;
        try {
            $reports = $this->queue->reports();
        } catch (\Throwable $e) {
            $this->log->failure(Log::STEP_REPORT, 0);
            return;
        }
        foreach ($reports as $name => $report) {
            if ($sent >= self::BATCH) {
                return;
            }
            if ((int)($report['retry_at'] ?? 0) > $this->wp->now() || $this->queue->inFlight($report)) {
                continue;
            }
            $sent++;
            try {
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
     * The order guards the consent. The report is recorded as on its way with a text first,
     * so a withdrawal queued from then on waits for it; only then are the consent and the
     * report's text read, from the database: a consent withdrawn before that moment is seen
     * here, one withdrawn after it is sent after this request.
     *
     * @param string              $name   Its option.
     * @param array<string,mixed> $report The report.
     * @return string {@see DONE}, {@see WAIT} or {@see REFUSED}.
     */
    private function sendReport(string $name, array $report): string
    {
        $commentId = (int)$report['comment'];
        $item = (string)$report['item'];
        $key = $this->settings->fingerprint();
        $started = $this->wp->now();
        $attempts = (int)$report['attempts'] + 1;
        $this->queue->save($name, ['started' => $started, 'attempts' => $attempts,
            'text_out' => (string)$report['text'] !== ''] + $report);
        $text = '';
        if ((string)$report['text'] !== '') {
            $now = $this->queue->row($name);
            if ($now === null) {
                return self::DONE;
            }
            $text = $this->settings->consentNow() ? (string)$now['text'] : '';
            if ($text === '') {
                $this->queue->save($name, ['text' => '', 'text_out' => false] + $now);
            } else {
                $this->queue->markRelayed($key);
                if ($this->wp->comment($commentId) !== null) {
                    $this->wp->setMeta($commentId, Meta::RELAYED, $key . ' ' . $item);
                }
            }
        }
        $answer = $this->post(self::REPORT_PATH, self::body($report, $text), Log::STEP_REPORT, $commentId);
        if ($text !== '') {
            $this->queue->reopenWithdrawnSince($item, $key, $started);
        }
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
        // Read again: a withdrawal may have deleted the text meanwhile.
        $now = $this->queue->row($name);
        if ($now !== null) {
            $this->queue->save($name, ['started' => 0, 'text_out' => false, 'code' => $answer['code'],
                'retry_at' => $this->wp->now() + ($answer['wait'] ?? Submission::backoff($attempts))] + $now);
        }
        return self::WAIT;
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
     * @param array<string,mixed> $body      The body.
     * @param string              $step      The step to record an exception under.
     * @param int                 $commentId The comment, or 0.
     * @return array{status:int|null,data:array<string,mixed>,code:string,wait:int|null} The
     *     status, the decoded body, the refusal's code (or `http_<status>`, or
     *     {@see Log::NO_ANSWER}) and its `ponow_za_s`, at most a day.
     */
    private function post(string $path, array $body, string $step, int $commentId): array
    {
        try {
            $answer = $this->wp->post(
                $this->settings->all()['gateway_url'] . $path,
                ['Content-Type' => 'application/json', 'X-Gateway-Key' => $this->settings->apiKey()],
                (string)json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                self::TIMEOUT_S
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
            'wait'   => $error['ponow_za_s'],
        ];
    }
}
