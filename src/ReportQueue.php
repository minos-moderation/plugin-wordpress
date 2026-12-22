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
 * - {@see RELAYED_PREFIX}`<key>`: when a text last left the forum under that key, until a
 *   withdrawal of everything is confirmed. While it is there the key must not be replaced.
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
     * so the same decision queued twice stays one report (shared rule R5).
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
        $this->wp->storeOption(self::REPORT_PREFIX . $commentId . '_' . $revision . '_' . $decision, $report + [
            'comment'  => $commentId,
            'created'  => $this->wp->now(),
            'retry_at' => $this->wp->now(),
            'attempts' => 0,
            'code'     => '',
            'started'  => 0,
            'text_out' => false,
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
        $row = $this->wp->freshOption($name, null);
        return is_array($row) ? $row : null;
    }

    /**
     * Writes one row.
     *
     * @param string              $name The option's name.
     * @param array<string,mixed> $row  The row.
     * @return void
     * @throws \RuntimeException When it is not stored.
     */
    public function save(string $name, array $row): void
    {
        $this->wp->storeOption($name, $row);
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
        $name = self::withdrawalName($scope, $item, $key);
        $before = $this->row($name);
        $open = $before !== null && ($before['open'] ?? false) === true;
        $this->save($name, [
            'scope'      => $scope,
            'item'       => $scope === self::ONE ? $item : '',
            'key'        => $key,
            'open'       => true,
            'created'    => $this->wp->now(),
            'retry_at'   => $this->wp->now(),
            'attempts'   => 0,
            'http'       => $open ? ($before['http'] ?? null) : null,
            'code'       => $open ? (string)($before['code'] ?? '') : '',
            // The first time the gateway said it does not know the key ({@see keyIsLocked}).
            'refused_at' => $open ? (int)($before['refused_at'] ?? 0) : 0,
            'closed_at'  => 0,
        ]);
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
                $this->save($name, ['text' => ''] + $report);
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
     * Whether a report's request may still be under way in another process.
     *
     * @param array<string,mixed> $report The report.
     * @return bool The answer.
     */
    public function inFlight(array $report): bool
    {
        return (int)($report['started'] ?? 0) > $this->wp->now() - self::STALE_S;
    }

    /**
     * Asks again for a withdrawal that was confirmed while a report with a text it covers was
     * on its way: the text may have arrived after it (shared rule R6).
     *
     * @param string $item  The report's item id.
     * @param string $key   The fingerprint of the key it went under.
     * @param int    $since When the report's request started.
     * @return void
     */
    public function reopenWithdrawnSince(string $item, string $key, int $since): void
    {
        foreach ([self::ALL, self::ONE] as $scope) {
            $row = $this->row(self::withdrawalName($scope, $item, $key));
            if ($row !== null && ($row['open'] ?? false) !== true && (int)($row['created'] ?? 0) >= $since) {
                $this->withdraw($scope, $item, $key);
            }
        }
    }

    /**
     * Records that a text leaves the forum under a key, before it does.
     *
     * @param string $key The key's fingerprint.
     * @return void
     * @throws \RuntimeException When it is not stored; then the text must not leave.
     */
    public function markRelayed(string $key): void
    {
        $this->wp->storeOption(self::RELAYED_PREFIX . self::short($key), ['key' => $key, 'at' => $this->wp->now()]);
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
                $relayed[$row['key']] = (int)($row['at'] ?? 0);
            }
        }
        return $relayed;
    }

    /**
     * Forgets that texts left under a key, when none left after a moment: they were
     * withdrawn, or can never be.
     *
     * @param string $key  The key's fingerprint.
     * @param int    $upTo Unix seconds.
     * @return bool Whether no text is left to withdraw under the key.
     */
    public function forgetRelayed(string $key, int $upTo): bool
    {
        $row = $this->row(self::RELAYED_PREFIX . self::short($key));
        if ($row !== null && (int)($row['at'] ?? 0) > $upTo) {
            return false;
        }
        $this->wp->deleteOption(self::RELAYED_PREFIX . self::short($key));
        return true;
    }

    /**
     * Whether a key must not be replaced: texts left under it and no withdrawal of them was
     * confirmed, and only this key can withdraw them (shared rule R7). A key the gateway
     * itself said it does not know (`401 brak_klucza` to the withdrawal) is not locked: it
     * can withdraw nothing any more, unless a text left under it after that answer.
     *
     * @param string $key The key's fingerprint.
     * @return bool The answer.
     */
    public function keyIsLocked(string $key): bool
    {
        $row = $this->row(self::RELAYED_PREFIX . self::short($key));
        if ($key === '' || $row === null) {
            return false;
        }
        $withdrawal = $this->row(self::withdrawalName(self::ALL, '', $key));
        return !($withdrawal !== null && self::isHopeless($withdrawal)
            && (int)($row['at'] ?? 0) <= (int)$withdrawal['refused_at']);
    }

    /**
     * Whether an open withdrawal can never be confirmed: the gateway does not know its key.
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
     * The rows of one kind, oldest first.
     *
     * @param string $prefix One of {@see PREFIXES}.
     * @return array<string,array<string,mixed>> Option name → row.
     */
    private function rows(string $prefix): array
    {
        $rows = [];
        foreach ($this->wp->optionNames($prefix) as $name) {
            $row = $this->row($name);
            if ($row !== null) {
                $rows[$name] = $row;
            }
        }
        return $rows;
    }
}
