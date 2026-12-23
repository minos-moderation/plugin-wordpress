<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Repo;

use PHPUnit\Framework\TestCase;

/**
 * Shared rule D1: the table of `docs/development.md` maps every rule of the bundled
 * client-php's `docs/plugin-behaviour.md`, once, and no other. A pin that brings a new rule
 * fails here until the table has a row for it.
 */
final class ComplianceTableTest extends TestCase
{
    /** An identifier as the rules file writes it: a letter, a number, maybe a letter. */
    private const IDENTIFIER = '[A-Z][0-9]{1,2}[a-z]?';

    /** The rules of 2026-09-30: a scan that finds fewer is broken, not a shorter file. */
    private const FIRST_RULES = 24;

    public function testTheTableMapsEveryRuleOnceAndNoOther(): void
    {
        $rules = self::read('/vendor/minos-moderation/client-php/docs/plugin-behaviour.md');
        preg_match_all('/\*\*(' . self::IDENTIFIER . ')\*\*/', $rules, $stated);
        self::assertGreaterThanOrEqual(self::FIRST_RULES, count($stated[1]), 'the pattern finds the rules');
        self::assertSame($stated[1], array_values(array_unique($stated[1])), 'each rule is stated once');
        self::assertEqualsCanonicalizing($stated[1], array_column(self::rows(self::section($rules, 'Index')), 0),
            'the file\'s own index names the same rules');

        self::assertEqualsCanonicalizing($stated[1], array_column(self::table(), 0));
    }

    /** A row says where the rule is, or names the issue that closes the deviation. */
    public function testEveryRowNamesAPlaceOrTheIssueOfItsDeviation(): void
    {
        $deviations = 0;
        foreach (self::table() as [$rule, $row]) {
            $cells = preg_split('/(?<!\\\\)\|/', trim($row, '| '));
            self::assertIsArray($cells);
            self::assertGreaterThanOrEqual(3, count($cells), $rule);
            self::assertNotSame('', trim((string)end($cells)), $rule);
            if (stripos($row, 'odstępstwo') !== false) {
                $deviations++;
                self::assertMatchesRegularExpression('/odstępstwo.*#\d+/isu', $row, $rule);
            }
        }
        // Without one this would check no deviation: drop this line with the last of them.
        self::assertGreaterThan(0, $deviations);
    }

    /** @return array<int,array{0:string,1:string}> The rows of the compliance table. */
    private static function table(): array
    {
        return self::rows(self::section(self::read('/docs/development.md'), 'The shared rules'));
    }

    /** @return array<int,array{0:string,1:string}> Identifier and whole row of each table row. */
    private static function rows(string $text): array
    {
        preg_match_all('/^\| `(' . self::IDENTIFIER . ')` \|.*$/m', $text, $rows, PREG_SET_ORDER);
        return array_map(static function (array $row): array {
            return [$row[1], $row[0]];
        }, $rows);
    }

    /** The text under one `##` heading. */
    private static function section(string $text, string $heading): string
    {
        self::assertSame(1, preg_match('/^## ' . preg_quote($heading, '/') . "\n(.*?)(?=^## |\\z)/ms", $text, $found),
            'the section ' . $heading);
        return $found[1];
    }

    private static function read(string $path): string
    {
        $file = dirname(__DIR__, 2) . $path;
        self::assertFileExists($file, 'run composer install');
        return (string)file_get_contents($file);
    }
}
