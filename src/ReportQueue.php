<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * What waits to be told to the gateway: reports of wrong verdicts and withdrawals of the
 * consent (shared rules R1-R7).
 *
 * Every row is an option of its own, never autoloaded: a comment's meta would go with a
 * comment that is deleted for good, and one option for the whole queue would lose a row when
 * two requests write it at once. Three kinds, told apart by their names:
 *
 * - {@see REPORT_PREFIX}`<comment>_<revision>_<n>`: the n-th reported decision about a
 *   comment, until the gateway answers for good or {@see Retention::DAYS} days pass. It holds
 *   the assessed text only when the consent was on at the decision, and nothing about the
 *   commenter or the moderator but the comment's number.
 * - {@see WITHDRAWAL_PREFIX}`<key>` (everything) or `<key>_<item>` (one report): open until the
 *   gateway's `200`. A key withdraws only what it relayed, so each names its key, by a
 *   SHA-256 fingerprint, never the key.
 * - {@see RELAYED_PREFIX}`<key>`: that a text left the forum under that key, or may have,
 *   until a withdrawal of everything is confirmed. While it is there the key must not be
 *   replaced.
 *
 * Other processes work on the same rows: a run of WP-Cron may take minutes, while an
 * administrator withdraws the consent or the next run starts. So a row is read past every
 * cache, and written in one conditional statement, only while it still reads as it was read
 * ({@see change}): no write brings back a text or a row another process deleted, and of two
 * runs one gets a report ({@see claimReport}).
 */
final class ReportQueue
{
    /** The options' names, by kind; `uninstall.php` deletes every option that starts so. */
    public const REPORT_PREFIX = 'minos_moderation_report_';
    public const WITHDRAWAL_PREFIX = 'minos_moderation_withdrawal_';
    public const RELAYED_PREFIX = 'minos_moderation_relayed_';

    /** Every prefix above. */
    public const PREFIXES = [self::REPORT_PREFIX, self::WITHDRAWAL_PREFIX, self::RELAYED_PREFIX];

    /** A withdrawal of every report of the key (`wszystkie: true`), or of one (`id`). */
    public const ALL = 'wszystkie';
    public const ONE = 'id';

    /**
     * Seconds after which a report marked as being sent is one whose request died with its
     * process: far beyond {@see ReportSender::TIMEOUT_S}, the longest a request lives.
     */
    public const STALE_S = 120;

    /** How often {@see change} reads a row again that others keep changing under it. */
    private const TRIES = 10;

    /** The gateway's code for a key it does not know: such a key can withdraw nothing. */
    public const UNKNOWN_KEY = 'brak_klucza';

    /** @var Platform */
    private $wp;

    /**
     * @param Platform $wp The WordPress adapter.
     */
    public function __construct(Platform $wp)
    {
        $this->wp = $wp;
    }

    /**
     * Queues the report of one moderator's decision. The name carries the decision's number,
     * so the same decision queued twice stays one report, the first (shared rule R5).
     *
     * @param int                 $commentId The comment.
     * @param int                 $revision  The revision the verdict was for.
     * @param int                 $decision  Which reported decision about the comment this is.
     * @param array<string,mixed> $report    `item`, `wersja`, `from`, `category`, `to`,
     *     `profile` and `text` ('' for none).
     * @return void
     * @throws \RuntimeException When it is not stored.
     */
    public function add(int $commentId, int $revision, int $decision, array $report): void
    {
        $this->wp->insertOption(self::REPORT_PREFIX . $commentId . '_' . $revision . '_' . $decision, $report + [
            'comment'  => $commentId,
            'created'  => $this->wp->now(),
            'retry_at' => $this->wp->now(),
            'attempts' => 0,
            'code'     => '',
            'started'  => 0,
            'text_out' => false,
            'claim'    => '',
            'rev'      => self::token(),
        ]);
    }

    /**
     * Every report still to be sent, oldest first.
     *
     * @return array<string,array<string,mixed>> Option name → report.
     */
    public function reports(): array
    {
        return $this->rows(self::REPORT_PREFIX);
    }

    /**
     * Every withdrawal kept, the confirmed ones included, oldest first.
     *
     * @return array<string,array<string,mixed>> Option name → withdrawal.
     */
    public function withdrawals(): array
    {
        return $this->rows(self::WITHDRAWAL_PREFIX);
    }

    /**
     * One row as it is stored now, whatever this request read before: another request may
     * have changed it while this one waited for the gateway.
     *
     * @param string $name The option's name.
     * @return array<string,mixed>|null The row, or null when it is gone.
     */
    public function row(string $name): ?array
    {
        $row = $this->wp->storedOption($name);
        return is_array($row) ? $row : null;
    }

    /**
     * Changes one row, as it is now, in one conditional write: when another process changed it
     * between the read and the write, the row is read and the change made again. A row that is
     * gone stays gone.
     *
     * @param string                                                    $name The option's name.
     * @param callable(array<string,mixed>):(array<string,mixed>|null) $step The row → the new
     *     row, or null to leave it.
     * @return array<string,mixed>|null The row written, or null when nothing was.
     * @throws \RuntimeException When it is not stored.
     */
    public function change(string $name, callable $step): ?array
    {
        for ($try = 0; $try < self::TRIES; $try++) {
            $row = $this->row($name);
            $new = $row === null ? null : $step($row);
            if ($new === null) {
                return null;
            }
            // Every version of a row has a token of its own, so an old one never passes for it.
            $new = ['rev' => self::token()] + $new;
            if ($this->wp->swapOption($name, $row, $new)) {
                return $new;
            }
        }
        throw new \RuntimeException('The option ' . $name . ' was not stored: others kept changing it.');
    }

    /**
     * {@see change}, which also creates the row when there is none.
     *
     * @param string                                             $name The option's name.
     * @param callable(array<string,mixed>):array<string,mixed> $step The row (empty for none)
     *     → the new row.
     * @return void
     * @throws \RuntimeException When it is not stored.
     */
    private function put(string $name, callable $step): void
    {
        for ($try = 0; $try < self::TRIES; $try++) {
            if ($this->change($name, $step) !== null
                || $this->wp->insertOption($name, ['rev' => self::token()] + $step([]))) {
                return;
            }
        }
        throw new \RuntimeException('The option ' . $name . ' was not stored: others kept changing it.');
    }

    /**
     * Takes a report to send it: due, on its way in no other process, still there. Of two runs
     * that ask at once, one gets it (shared rule R5). From here a withdrawal waits for it when
     * it holds a text ({@see textInFlight}).
     *
     * @param string $name The option's name.
     * @return array<string,mixed>|null The report as it is stored now, or null when it is not
     *     this run's to send.
     * @throws \RuntimeException When it is not stored.
     */
    public function claimReport(string $name): ?array
    {
        return $this->change($name, function (array $row): ?array {
            if ((int)($row['retry_at'] ?? 0) > $this->wp->now() || $this->inFlight($row)) {
                return null;
            }
            return ['started' => $this->wp->now(), 'claim' => self::token(), 'attempts' => (int)($row['attempts'] ?? 0) + 1,
                'text_out' => (string)($row['text'] ?? '') !== ''] + $row;
        });
    }

    /**
     * Takes a withdrawal to send it, as {@see claimReport} takes a report.
     *
     * @param string $name The option's name.
     * @return array<string,mixed>|null The withdrawal, or null when it is not this run's to send.
     * @throws \RuntimeException When it is not stored.
     */
    public function claimWithdrawal(string $name): ?array
    {
        return $this->change($name, function (array $row): ?array {
            if (($row['open'] ?? false) !== true || (int)($row['retry_at'] ?? 0) > $this->wp->now()
                || $this->inFlight($row)) {
                return null;
            }
            return ['started' => $this->wp->now()] + $row;
        });
    }

    /**
     * Forgets one row, only as it was read: one asked for again meanwhile stays.
     *
     * @param string              $name The option's name.
     * @param array<string,mixed> $row  The row as {@see row} or {@see change} answered it.
     * @return bool Whether it is gone by this call.
     * @throws \RuntimeException When the database refused.
     */
    public function removeUnchanged(string $name, array $row): bool
    {
        return $this->wp->deleteOptionIf($name, $row);
    }

    /**
     * Forgets one row.
     *
     * @param string $name The option's name.
     * @return void
     */
    public function remove(string $name): void
    {
        $this->wp->deleteOption($name);
    }

    /**
     * Queues a withdrawal, then deletes the text of every waiting report it covers (shared
     * rule R6). One already open for the same thing is asked for again from now; one of
     * everything takes the place of the key's withdrawals of single reports.
     *
     * @param string $scope {@see ALL} or {@see ONE}.
     * @param string $item  The item id the report used, for {@see ONE}.
     * @param string $key   The fingerprint of the key the texts went under.
     * @return void
     * @throws \RuntimeException When the withdrawal is not stored; then no text was deleted.
     */
    public function withdraw(string $scope, string $item, string $key): void
    {
        $this->put(self::withdrawalName($scope, $item, $key), function (array $before) use ($scope, $item, $key): array {
            $open = ($before['open'] ?? false) === true;
            return [
                'scope'      => $scope,
                'item'       => $scope === self::ONE ? $item : '',
                'key'        => $key,
                'open'       => true,
                // Which request to withdraw this is: an answer to an earlier one ends that one.
                'asked'      => self::token(),
                'created'    => $this->wp->now(),
                // Due at any moment: the run that has to send it, maybe the last one, may read
                // a clock that is behind this process's.
                'retry_at'   => 0,
                'started'    => 0,
                'attempts'   => 0,
                'http'       => $open ? ($before['http'] ?? null) : null,
                'code'       => $open ? (string)($before['code'] ?? '') : '',
                // The first time the gateway said it does not know the key ({@see keyIsLocked}).
                'refused_at' => $open ? (int)($before['refused_at'] ?? 0) : 0,
                // When the plugin found another key in this one's place; 0 while it is set.
                'replaced_at' => $open ? (int)($before['replaced_at'] ?? 0) : 0,
                'closed_at'  => 0,
            ];
        });
        if ($scope === self::ALL) {
            foreach ($this->withdrawals() as $other => $row) {
                if (($row['scope'] ?? '') === self::ONE && ($row['key'] ?? '') === $key) {
                    $this->remove($other);
                }
            }
        }
        $this->dropTexts($scope === self::ONE ? $item : null);
    }

    /**
     * Deletes the text waiting reports hold. The reports stay: without it they carry labels.
     *
     * @param string|null $item Only of the reports with this item id, or null for all.
     * @return void
     * @throws \RuntimeException When one is not stored.
     */
    public function dropTexts(?string $item): void
    {
        foreach ($this->reports() as $name => $report) {
            if ((string)($report['text'] ?? '') !== '' && ($item === null || ($report['item'] ?? '') === $item)) {
                $this->change($name, static function (array $row): array {
                    return ['text' => ''] + $row;
                });
            }
        }
    }

    /**
     * Whether a report that carries its text is on its way to the gateway: a withdrawal
     * waits for it, so that the text cannot arrive after the withdrawal (shared rule R6).
     *
     * @return bool The answer.
     */
    public function textInFlight(): bool
    {
        foreach ($this->reports() as $report) {
            if (($report['text_out'] ?? false) === true && $this->inFlight($report)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a row's request may still be under way in another process.
     *
     * @param array<string,mixed> $report The report or withdrawal.
     * @return bool The answer.
     */
    public function inFlight(array $report): bool
    {
        return (int)($report['started'] ?? 0) > $this->wp->now() - self::STALE_S;
    }

    /**
     * Asks again for a withdrawal that was sent while a report with a text it covers was on its
     * way: the text may have arrived after it (shared rule R6). One confirmed is opened again;
     * one whose answer has not come yet gets a new number, so that answer does not end it.
     *
     * @param string $item  The report's item id.
     * @param string $key   The fingerprint of the key it went under.
     * @param int    $since When the report's request started.
     * @return void
     */
    public function askAgainSince(string $item, string $key, int $since): void
    {
        foreach ([self::ALL, self::ONE] as $scope) {
            $row = $this->row(self::withdrawalName($scope, $item, $key));
            if ($row !== null && (int)($row['created'] ?? 0) >= $since
                && (($row['open'] ?? false) !== true || $this->inFlight($row))) {
                $this->withdraw($scope, $item, $key);
            }
        }
    }

    /**
     * Records that a report's text leaves the forum under a key, before it does. Until
     * {@see settleRelayed} says otherwise it counts as relayed: the process may die, and an
     * answer may never come.
     *
     * @param string $key    The key's fingerprint.
     * @param string $report The report's option name.
     * @return void
     * @throws \RuntimeException When it is not stored; then the text must not leave.
     */
    public function markRelayed(string $key, string $report): void
    {
        $this->put(self::RELAYED_PREFIX . self::short($key), function (array $row) use ($key, $report): array {
            $out = (array)($row['out'] ?? []);
            // An earlier try whose process died may have brought its text to the review.
            $at = max((int)($row['at'] ?? 0), (int)($out[$report] ?? 0));
            return ['key' => $key, 'at' => $at, 'out' => [$report => $this->wp->now()] + $out];
        });
    }

    /**
     * Records what became of a text {@see markRelayed} announced. One the gateway itself says
     * did not reach the review leaves no trace, so a key that relayed nothing is not locked by
     * it (shared rule R7).
     *
     * @param string $key     The key's fingerprint.
     * @param string $report  The report's option name.
     * @param bool   $relayed Whether the text is at the review, or may be.
     * @return void
     * @throws \RuntimeException When it is not stored; then the text counts as relayed.
     */
    public function settleRelayed(string $key, string $report, bool $relayed): void
    {
        $name = self::RELAYED_PREFIX . self::short($key);
        $row = $this->change($name, static function (array $row) use ($report, $relayed): array {
            $out = (array)($row['out'] ?? []);
            $at = (int)($row['at'] ?? 0);
            $at = $relayed ? max($at, (int)($out[$report] ?? 0)) : $at;
            unset($out[$report]);
            return ['at' => $at, 'out' => $out] + $row;
        });
        if ($row !== null && self::lastLeft($row) === 0) {
            $this->removeUnchanged($name, $row);
        }
    }

    /**
     * Every key a text left under, with no withdrawal of everything confirmed since.
     *
     * @return array<string,int> The key's fingerprint → when a text last left (unix seconds).
     */
    public function relayed(): array
    {
        $relayed = [];
        foreach ($this->rows(self::RELAYED_PREFIX) as $row) {
            if (is_string($row['key'] ?? null)) {
                $relayed[$row['key']] = self::lastLeft($row);
            }
        }
        return $relayed;
    }

    /**
     * What is recorded about the texts that left under a key, to be handed to
     * {@see forgetRelayed} later.
     *
     * @param string $key The key's fingerprint.
     * @return array<string,mixed>|null The record, or null for none.
     */
    public function relayedUnder(string $key): ?array
    {
        return $this->row(self::RELAYED_PREFIX . self::short($key));
    }

    /**
     * Forgets the texts that had left under a key at a moment: they were withdrawn, or can
     * never be. When another left since, the record stays.
     *
     * @param string                   $key  The key's fingerprint.
     * @param array<string,mixed>|null $seen What {@see relayedUnder} answered at that moment.
     * @return void
     * @throws \RuntimeException When the database refused.
     */
    public function forgetRelayed(string $key, ?array $seen): void
    {
        if ($seen !== null) {
            $this->removeUnchanged(self::RELAYED_PREFIX . self::short($key), $seen);
        }
    }

    /**
     * When a text last left the forum, by a record of {@see relayedUnder}.
     *
     * @param array<string,mixed> $row The record.
     * @return int Unix seconds, or 0 when none did.
     */
    public static function lastLeft(array $row): int
    {
        return max(array_map('intval', array_merge([(int)($row['at'] ?? 0)], array_values((array)($row['out'] ?? [])))));
    }

    /**
     * Whether a key must not be replaced: texts left under it and no withdrawal of them was
     * confirmed, and only this key can withdraw them (shared rules R6, R7). From the first time
     * the gateway itself said that it does not know the key (`401 brak_klucza` to the
     * withdrawal) it is not locked, whatever came after: a forum with a revoked key must be
     * able to enter a new one. A text that left under it later locks it again.
     *
     * @param string $key The key's fingerprint.
     * @return bool The answer.
     */
    public function keyIsLocked(string $key): bool
    {
        $row = $key === '' ? null : $this->relayedUnder($key);
        if ($row === null) {
            return false;
        }
        $withdrawal = $this->row(self::withdrawalName(self::ALL, '', $key));
        return !($withdrawal !== null && ($withdrawal['open'] ?? false) === true
            && (int)($withdrawal['refused_at'] ?? 0) > 0 && self::lastLeft($row) <= (int)$withdrawal['refused_at']);
    }

    /**
     * Whether the withdrawal of everything under a key waits for the gateway's confirmation.
     *
     * @param string $key The key's fingerprint, or '' for no key.
     * @return bool The answer.
     */
    public function isWithdrawing(string $key): bool
    {
        $withdrawal = $key === '' ? null : $this->row(self::withdrawalName(self::ALL, '', $key));
        return $withdrawal !== null && ($withdrawal['open'] ?? false) === true;
    }

    /**
     * Whether the last answer to an open withdrawal was that the gateway does not know its key.
     *
     * @param array<string,mixed> $withdrawal The withdrawal.
     * @return bool The answer.
     */
    public static function isHopeless(array $withdrawal): bool
    {
        return ($withdrawal['open'] ?? false) === true && ($withdrawal['http'] ?? null) === 401
            && ($withdrawal['code'] ?? '') === self::UNKNOWN_KEY && (int)($withdrawal['refused_at'] ?? 0) > 0;
    }

    /**
     * The option of a withdrawal: one for each key and thing withdrawn.
     *
     * @param string $scope {@see ALL} or {@see ONE}.
     * @param string $item  The item id, for {@see ONE}.
     * @param string $key   The key's fingerprint.
     * @return string The name.
     */
    private static function withdrawalName(string $scope, string $item, string $key): string
    {
        return self::WITHDRAWAL_PREFIX . self::short($key)
            . ($scope === self::ONE ? '_' . substr(hash('sha256', $item), 0, 16) : '');
    }

    /**
     * The part of a fingerprint an option's name carries.
     *
     * @param string $key The key's fingerprint.
     * @return string Its first half.
     */
    private static function short(string $key): string
    {
        return substr($key, 0, 32);
    }

    /**
     * A value no other row or version of a row has, told apart by any collation.
     *
     * @return string Hexadecimal.
     */
    private static function token(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * The rows of one kind, oldest first.
     *
     * @param string $prefix One of {@see PREFIXES}.
     * @return array<string,array<string,mixed>> Option name → row.
     */
    private function rows(string $prefix): array
    {
        $rows = array_filter($this->wp->storedOptions($prefix), 'is_array');
        return $rows;
    }
}
