<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Admin\ReportsScreen;
use Minos\WordPress\Log;
use Minos\WordPress\Meta;
use Minos\WordPress\Platform;
use Minos\WordPress\RelayedMark;
use Minos\WordPress\ReportSender;
use Minos\WordPress\Retention;
use Minos\WordPress\Settings;
use WpStub;

/**
 * Shared rules A8 and R6: the mark that a comment's text was handed to the review goes 30 days
 * after the handover, whatever became of everything else, and until then a moderator can
 * withdraw the text. Invented comments only.
 */
final class RelayedMarkTest extends ReportTestCase
{
    private const MONTH = Retention::DAYS * 86400;

    /** A comment settled 40 days before its text is handed over; the clock stands at that moment. */
    private function relayedAfterTheCleaning(bool $answered): int
    {
        $this->configure(['report_consent' => true]);
        $id = $this->assessed('zablokowane', 'Komentarz zgłoszony późno.');
        $this->now += 29 * 86400;
        wp_set_comment_status($id, 'approve');
        $this->now += 11 * 86400;
        $this->clean();
        self::assertSame([], WpStub::$meta[$id], 'the scenario: the data of the settled comment is gone');
        if ($answered) {
            self::counted('przekazane');
        } else {
            WpStub::networkFailure();
        }
        $this->runReports();
        self::assertSame(['Komentarz zgłoszony późno.'], self::textsSent(), 'the scenario');
        return $id;
    }

    private function clean(): void
    {
        do_action(Retention::HOOK);
    }

    private function mark(int $id): ?string
    {
        return $this->field($id, Meta::RELAYED);
    }

    /** Whether a moderator still sees the action that withdraws the comment's text. */
    private function offered(int $id): bool
    {
        $screen = new ReportsScreen($this->plugin->wp, $this->plugin->settings, $this->plugin->reports,
            $this->plugin->consent, $this->plugin->log);
        return isset($screen->addAction([], get_comment($id))[ReportsScreen::ACTION]);
    }

    /**
     * @return array<string,array{0:string}> What happens after the handover.
     */
    public static function afterwards(): array
    {
        return array_map(static function (string $what): array {
            return [$what];
        }, ['nothing' => 'nothing', 'moderation off' => 'off', 'a withdrawal never confirmed' => 'refused',
            'another key' => 'key', 'no answer to the report' => 'unanswered']);
    }

    /**
     * @dataProvider afterwards
     */
    public function testAMarkWrittenAfterTheCleaningGoesThirtyDaysAfterTheHandover(string $what): void
    {
        $id = $this->relayedAfterTheCleaning($what !== 'unanswered');
        $handedOver = $this->now;
        if ($what === 'off') {
            $this->save(['enabled' => false]);
        } elseif ($what === 'refused') {
            $this->save(['report_consent' => false]);
            self::refusal(502, 'wycofanie_nieudane');
            $this->runReports();
            self::assertCount(1, $this->open(), 'the scenario');
        } elseif ($what === 'key') {
            WpStub::$options[Settings::KEY_OPTION] = 'wgb2b_inny_klucz_00000000000000000';
        }

        $this->now = $handedOver + self::MONTH;
        $this->clean();
        self::assertTrue($this->offered($id), 'for the whole 30 days');

        $this->now++;
        $this->clean();
        self::assertNull($this->mark($id));
        self::assertFalse($this->offered($id));
        if ($what === 'refused') {
            self::assertCount(1, $this->open(), 'the withdrawal needs no mark: it goes on');
        }
    }

    /** The comment was settled long before, but its text can still be taken back. */
    public function testTheDataOfTheSettledCommentGoesWithoutTheMark(): void
    {
        $this->configure(['report_consent' => true]);
        $id = $this->assessed('zablokowane', 'Komentarz zgłoszony po trzech tygodniach.');
        $settled = $this->now;
        $this->now += 21 * 86400;
        wp_set_comment_status($id, 'approve');
        self::counted('przekazane');
        $this->runReports();

        $this->now = $settled + self::MONTH + 1;
        $this->clean();
        self::assertSame([Meta::RELAYED], array_keys(WpStub::$meta[$id]));
        self::assertTrue($this->plugin->consent->withdrawOne($id));

        self::assertSame([['wp:' . $id, $this->plugin->settings->fingerprint()]], array_map(static function (array $row): array {
            return [$row['item'], $row['key']];
        }, $this->open()));
        self::assertNull($this->mark($id));
    }

    /** The end counts from the last handover, and one the gateway refused is none. */
    public function testAnotherHandoverHasItsOwnEnd(): void
    {
        $id = $this->relay();
        $first = $this->mark($id);
        $this->now += 10 * 86400;
        wp_set_comment_status($id, 'hold');
        wp_set_comment_status($id, 'approve');
        self::refusal(403, 'profil_niedozwolony');
        $this->runReports();
        self::assertCount(1, self::textsSent(), 'the scenario: the text went again');
        self::assertSame($first, $this->mark($id));

        wp_set_comment_status($id, 'hold');
        wp_set_comment_status($id, 'approve');
        self::counted('przekazane');
        $this->runReports();
        $second = $this->now;
        self::assertSame($second, RelayedMark::handedOverAt((string)$this->mark($id)));

        $this->now = $second + self::MONTH;
        $this->clean();
        self::assertNotNull($this->mark($id));
        $this->now++;
        $this->clean();
        self::assertNull($this->mark($id));
    }

    /**
     * @return array<string,array{0:string}> Fingerprints: any, and ones that read as a number.
     */
    public static function fingerprints(): array
    {
        return [
            'a real one'        => [hash('sha256', self::KEY)],
            'digits only'       => [str_repeat('9', 64)],
            'digits at its start' => ['9999999999999' . str_repeat('a', 51)],
        ];
    }

    /**
     * A mark without a date does not go at once, nor stay for good.
     *
     * @dataProvider fingerprints
     */
    public function testAMarkWithoutADateGoesThirtyDaysAfterTheFirstRunThatFindsIt(string $key): void
    {
        $this->configure();
        $id = $this->post('Komentarz ze znacznikiem bez daty.');
        WpStub::$meta[$id] = [Meta::RELAYED => $key . ' wp:' . $id];
        $this->now += 50 * 86400;
        $this->clean();
        $this->now += self::MONTH;
        $this->clean();
        self::assertSame(['key' => $key, 'item' => 'wp:' . $id], RelayedMark::relayed((string)$this->mark($id)));

        $this->now++;
        $this->clean();

        self::assertNull($this->mark($id));
    }

    public function testAMarkWithoutADateStillNamesWhatToWithdraw(): void
    {
        $id = $this->relay();
        WpStub::$meta[$id][Meta::RELAYED] = $this->plugin->settings->fingerprint() . ' wp:' . $id;

        self::assertTrue($this->plugin->consent->withdrawOne($id));

        self::assertSame(['wp:' . $id], array_column($this->open(), 'item'));
    }

    /**
     * @return array<string,array{0:bool}> Marks past their end, and marks without a date.
     */
    public static function kinds(): array
    {
        return ['past their end' => [true], 'without a date' => [false]];
    }

    /**
     * @dataProvider kinds
     */
    public function testARunHandlesAtMostABatchAndTheNextOneGoesOn(bool $dated): void
    {
        $this->configure(['enabled' => false]);
        $key = $this->plugin->settings->fingerprint();
        for ($i = 1; $i <= Retention::BATCH + 5; $i++) {
            $id = WpStub::insertComment([]);
            WpStub::$meta[$id][Meta::RELAYED] = $dated ? RelayedMark::of($this->now - self::MONTH - 1, $key, 'wp:' . $id)
                : $key . ' wp:' . $id;
        }
        $left = function () use ($dated): int {
            return count(array_filter(array_column(WpStub::$meta, Meta::RELAYED), static function (string $mark) use ($dated): bool {
                return $dated || RelayedMark::handedOverAt($mark) === null;
            }));
        };
        WpStub::$queries = [];

        $this->clean();
        self::assertLessThanOrEqual(5, $left());
        self::assertNotSame([], WpStub::$queries);
        foreach (WpStub::$queries as $query) {
            self::assertSame(Retention::BATCH, $query['number'] ?? null, 'no query without a bound');
        }
        $this->clean();
        self::assertSame(0, $left());
    }

    /** One mark the database refuses to write stops no other (shared rule F6). */
    public function testAMarkThatFailsStopsNoOther(): void
    {
        $this->configure();
        $key = $this->plugin->settings->fingerprint();
        $ids = [WpStub::insertComment([]), WpStub::insertComment([])];
        foreach ($ids as $id) {
            WpStub::$meta[$id][Meta::RELAYED] = $key . ' wp:' . $id;
        }
        add_filter('update_comment_metadata', static function ($check, $id) use ($ids) {
            return $id === $ids[0] ? false : $check;
        }, 10, 2);

        $this->clean();

        self::assertNull(RelayedMark::handedOverAt((string)$this->mark($ids[0])));
        self::assertSame($this->now, RelayedMark::handedOverAt((string)$this->mark($ids[1])));
        self::assertSame([Log::failureCode(Log::STEP_RETENTION)], array_column($this->plugin->log->entries(), 'code'));
    }

    /**
     * Another process hands the text over again right before the run writes.
     *
     * @dataProvider kinds
     */
    public function testAHandoverDuringTheCleaningKeepsItsMark(bool $dated): void
    {
        $this->configure();
        $key = $this->plugin->settings->fingerprint();
        $id = WpStub::insertComment([]);
        $new = RelayedMark::of($this->now, $key, 'wp:' . $id . '.1');
        WpStub::$meta[$id][Meta::RELAYED] = $dated ? RelayedMark::of($this->now - self::MONTH - 1, $key, 'wp:' . $id)
            : $key . ' wp:' . $id;
        $wp = new class (WpStub::$clock, $new) extends Platform {
            /** @var string */
            private $new;

            public function __construct(callable $clock, string $new)
            {
                parent::__construct($clock);
                $this->new = $new;
            }

            public function setMeta(int $id, string $key, $value, string $old = ''): void
            {
                WpStub::$meta[$id][$key] = $this->new;
                parent::setMeta($id, $key, $value, $old);
            }

            public function deleteMeta(int $id, string $key, string $old = ''): void
            {
                WpStub::$meta[$id][$key] = $this->new;
                parent::deleteMeta($id, $key, $old);
            }
        };

        (new Retention($wp, $this->plugin->log))->run();

        self::assertSame($new, $this->mark($id));
    }

    /** Deactivated for longer than the period: the first run after the activation goes on. */
    public function testAfterALongDeactivationTheNextRunRemovesTheMarkAndTheWithdrawalStillGoes(): void
    {
        $id = $this->relay();
        self::refusal(502, 'wycofanie_nieudane');
        call_user_func(WpStub::$lifecycle['deactivate']);
        self::assertSame([], self::events(Retention::HOOK));
        $this->now += 90 * 86400;
        self::assertNotNull($this->mark($id), 'the scenario: nothing ran meanwhile');

        call_user_func(WpStub::$lifecycle['activate']);
        do_action('init');
        self::assertCount(1, self::events(Retention::HOOK));
        $this->clean();
        self::assertNull($this->mark($id));

        WpStub::$requests = [];
        self::withdrawn();
        $this->runReports();
        self::assertSame([['wszystkie' => true]], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([], $this->open());
    }

    /** A comment that waits for its verdict keeps everything but a mark past its end. */
    public function testOnlyTheMarkGoesFromACommentThatWaits(): void
    {
        $this->configure();
        $id = $this->post('Komentarz, który czeka na werdykt.');
        $before = WpStub::$meta[$id];
        WpStub::$meta[$id][Meta::RELAYED] = RelayedMark::of($this->now - self::MONTH - 1, $this->plugin->settings->fingerprint(), 'wp:' . $id);

        $this->clean();

        self::assertSame($before, WpStub::$meta[$id]);
    }
}
