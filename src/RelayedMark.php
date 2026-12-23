<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * The value of {@see Meta::RELAYED}: when the comment's text was handed over with a report
 * (unix seconds), the fingerprint of the key it went under and the report's item id, separated
 * by spaces; never the text or the key.
 *
 * All in one value, so the mark and its end are written, restored and removed together. The
 * moment goes first, so the database finds the marks past their end by comparing the value as a
 * number ({@see Platform::relayedMarks}). A mark that does not start with one (written
 * before the mark carried it) still names what to withdraw, and {@see Retention} dates it.
 */
final class RelayedMark
{
    /**
     * What a dated mark starts with, for the database and for PHP. A fingerprint is 64
     * characters long, so one of digits only is no date.
     */
    public const DATED = '^[0-9]{1,12} ';

    /** Seconds within which a mark's moment may stand past the clock ({@see after}). */
    private const NEAR_S = 3600;

    /**
     * The mark of a text that leaves now.
     *
     * @param int    $at   The moment, in unix seconds.
     * @param string $key  The fingerprint of the key it goes under.
     * @param string $item The report's item id.
     * @return string The value to store.
     */
    public static function of(int $at, string $key, string $item): string
    {
        return $at . ' ' . $key . ' ' . $item;
    }

    /**
     * The mark of a text that leaves now, told apart from the comment's mark before it: another
     * run may have handed the same comment's text over within this second, and each run takes
     * back only its own mark. So it is dated a second after that one, when need be.
     *
     * @param string $before The comment's mark, or '' for none.
     * @param int    $now    The moment, in unix seconds.
     * @param string $key    The fingerprint of the key it goes under.
     * @param string $item   The report's item id.
     * @return string The value to store.
     */
    public static function after(string $before, int $now, string $key, string $item): string
    {
        $last = self::handedOverAt($before);
        return self::of($last !== null && $last >= $now && $last < $now + self::NEAR_S ? $last + 1 : $now, $key, $item);
    }

    /**
     * What a withdrawal of the text has to name.
     *
     * @param string $mark The value, dated or not.
     * @return array{key:string,item:string}|null Null when the value names no text.
     */
    public static function relayed(string $mark): ?array
    {
        if (preg_match('/^(?:[0-9]{1,12} )?([0-9a-f]{64}) (\S+)$/D', $mark, $match) !== 1) {
            return null;
        }
        return ['key' => $match[1], 'item' => $match[2]];
    }

    /**
     * When the text was handed over.
     *
     * @param string $mark The value.
     * @return int|null Unix seconds, or null for a mark without a date.
     */
    public static function handedOverAt(string $mark): ?int
    {
        return preg_match('/' . self::DATED . '/', $mark) === 1 ? (int)$mark : null;
    }
}
