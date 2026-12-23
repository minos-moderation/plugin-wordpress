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
 * number ({@see Platform::commentIdsBefore}). A mark that does not start with one (written
 * before the mark carried it) still names what to withdraw, and {@see Retention} dates it.
 */
final class RelayedMark
{
    /**
     * What a dated mark starts with, for the database and for PHP. A fingerprint is 64
     * characters long, so one of digits only is no date. The space stands in brackets, because
     * `WP_Meta_Query` trims a pattern.
     */
    public const DATED = '^[0-9]{1,12}[ ]';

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

    /**
     * A mark without a date, dated.
     *
     * @param int    $at   The moment, in unix seconds.
     * @param string $mark The value.
     * @return string The value to store.
     */
    public static function dated(int $at, string $mark): string
    {
        return $at . ' ' . $mark;
    }
}
