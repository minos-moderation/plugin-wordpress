<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Admin\ReportsScreen;
use Minos\WordPress\Log;
use Minos\WordPress\Meta;
use Minos\WordPress\RelayedMark;
use Minos\WordPress\ReportSender;
use Minos\WordPress\Retention;
use Minos\WordPress\Settings;
use WpStub;

/**
 * Shared rules A8 and R6: the mark that a comment's text was handed to the review goes 30 days
 * after the handover, whatever became of everything else, and until then a moderator can
 * withdraw the text; nothing brings back one that another process removed. Invented comments
 * only.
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
        self::assertGreaterThanOrEqual(5, $left(), 'no more than a batch');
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
        $this->before('UPDATE ' . Meta::RELAYED, static function (): void {
            throw new \RuntimeException('baza');
        });

        $this->clean();

        self::assertNull(RelayedMark::handedOverAt((string)$this->mark($ids[0])));
        self::assertSame($this->now, RelayedMark::handedOverAt((string)$this->mark($ids[1])));
        self::assertSame([Log::failureCode(Log::STEP_RETENTION)], array_column($this->plugin->log->entries(), 'code'));
    }

    /**
     * @return array<string,array{0:bool,1:string}> Which mark, and what another process does.
     */
    public static function meanwhile(): array
    {
        return [
            'past its end, handed over again' => [true, 'again'],
            'without a date, handed over again' => [false, 'again'],
            'without a date, withdrawn'       => [false, 'withdrawn'],
            'without a date, deleted'         => [false, 'deleted'],
        ];
    }

    /**
     * Another process does something right before the run writes.
     *
     * @dataProvider meanwhile
     */
    public function testWhatHappensDuringTheCleaningStands(bool $dated, string $what): void
    {
        $this->configure();
        $key = $this->plugin->settings->fingerprint();
        $id = WpStub::insertComment([]);
        $new = RelayedMark::of($this->now, $key, 'wp:' . $id . '.1');
        WpStub::$meta[$id][Meta::RELAYED] = $dated ? RelayedMark::of($this->now - self::MONTH - 1, $key, 'wp:' . $id)
            : $key . ' wp:' . $id;
        $ran = false;
        $this->before(($dated ? 'DELETE ' : 'UPDATE ') . Meta::RELAYED, function () use ($id, $new, $what, &$ran): void {
            $ran = true;
            if ($what === 'again') {
                WpStub::$meta[$id][Meta::RELAYED] = $new;
            } elseif ($what === 'withdrawn') {
                self::assertTrue($this->otherProcess()->consent->withdrawOne($id));
            } else {
                wp_delete_comment($id, true);
            }
        });

        $this->clean();

        self::assertTrue($ran, 'the scenario');
        self::assertSame($what === 'again' ? $new : null, $this->mark($id));
        self::assertSame([], $this->plugin->log->entries(), 'nothing failed');
    }

    /** Values nobody can use are no reason to leave the marks behind them undated. */
    public function testValuesThatNameNoTextGoAndHoldNothingBack(): void
    {
        $this->configure();
        $garbage = ['', 'a:1:{i:0;i:1;}', 'garbage', '12 a', ' 12 a', '9999999999 a', str_repeat('9', 64), "\\' OR 1=1"];
        for ($i = 0; $i < Retention::BATCH + 5; $i++) {
            WpStub::$meta[WpStub::insertComment([])][Meta::RELAYED] = $garbage[$i % count($garbage)];
        }
        $id = WpStub::insertComment([]);
        WpStub::$meta[$id][Meta::RELAYED] = $this->plugin->settings->fingerprint() . ' wp:' . $id;

        $this->clean();
        $this->clean();

        self::assertSame([RelayedMark::of($this->now, $this->plugin->settings->fingerprint(), 'wp:' . $id)],
            array_column(WpStub::$meta, Meta::RELAYED));
    }

    /** The clock was wrong when the text left: the mark does not wait for that moment. */
    public function testAMarkDatedFarAheadGoesThirtyDaysAfterTheRunThatFindsIt(): void
    {
        $this->configure();
        $key = $this->plugin->settings->fingerprint();
        [$far, $near] = [WpStub::insertComment([]), WpStub::insertComment([])];
        WpStub::$meta[$far][Meta::RELAYED] = RelayedMark::of($this->now + 400 * 86400, $key, 'wp:' . $far);
        WpStub::$meta[$near][Meta::RELAYED] = $before = RelayedMark::of($this->now + 60, $key, 'wp:' . $near);

        $this->clean();
        self::assertSame(RelayedMark::of($this->now, $key, 'wp:' . $far), $this->mark($far));
        self::assertSame($before, $this->mark($near), 'another server\'s clock');

        $this->now += self::MONTH + 1;
        $this->clean();
        self::assertNull($this->mark($far));
    }

    /** A mark whose comment is gone has nobody else to remove it. */
    public function testAMarkWithoutItsCommentGoesToo(): void
    {
        $this->configure();
        WpStub::$meta[77][Meta::RELAYED] = RelayedMark::of($this->now, $this->plugin->settings->fingerprint(), 'wp:77');

        $this->now += self::MONTH + 1;
        $this->clean();

        self::assertNull($this->mark(77));
    }

    public function testADatabaseThatDoesNotAnswerIsLoggedAndEndsTheRun(): void
    {
        $this->configure();
        $id = WpStub::insertComment([]);
        WpStub::$meta[$id][Meta::RELAYED] = $before = $this->plugin->settings->fingerprint() . ' wp:' . $id;
        WpStub::$dbError = 'gone away';

        $this->clean();

        self::assertSame([Log::failureCode(Log::STEP_RETENTION)], array_column($this->plugin->log->entries(), 'code'));
        self::assertSame($before, $this->mark($id));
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

    /**
     * @return array<string,array{0:int,1:array<string,mixed>}> Answers that say the review does
     *     not have the text.
     */
    public static function notThere(): array
    {
        return [
            'refused'                 => [403, ['blad' => ['kod' => 'profil_niedozwolony', 'komunikat' => 'odmowa']]],
            'the pool is spent'       => [429, ['blad' => ['kod' => 'limit_zgloszen_klucza', 'komunikat' => 'odmowa']]],
            'the review did not take it' => [200, ['zliczone' => true, 'przekazanie' => 'odrzucone']],
        ];
    }

    /**
     * Two decisions about one comment wait, and two runs send them at once, within a second:
     * the refusal of the first says nothing about the second.
     *
     * @dataProvider notThere
     */
    public function testARefusedHandoverLeavesTheMarkOfAnotherRun(int $status, array $body): void
    {
        $this->configure(['report_consent' => true]);
        $id = $this->restored('Komentarz z dwiema decyzjami.');
        $this->decideAgain($id);
        self::assertCount(2, $this->waiting(), 'the scenario');
        self::counted('przekazane');
        WpStub::answer($status, $body);
        $this->during(ReportSender::REPORT_PATH, function (): void {
            $this->otherProcess()->reportSender->run();
        });

        $this->runReports();

        self::assertCount(2, self::textsSent(), 'the scenario: each run sent one');
        self::assertTrue($this->offered($id));
        self::assertTrue($this->plugin->consent->withdrawOne($id));
        self::assertSame(['wp:' . $id], array_column($this->open(), 'item'));
    }

    /**
     * @return array<string,array{0:string,1:int,2:array<string,mixed>}> What another process
     *     does during the request, and the answer.
     */
    public static function goneMeanwhile(): array
    {
        $cases = [];
        foreach (self::notThere() as $answer => [$status, $body]) {
            foreach (['deleted', 'withdrawn'] as $what) {
                $cases[$what . ', ' . $answer] = [$what, $status, $body];
            }
        }
        return $cases;
    }

    /**
     * An earlier text is at the review, and a later request is refused; meanwhile the comment is
     * deleted for good, or a moderator withdraws the text.
     *
     * @dataProvider goneMeanwhile
     */
    public function testARefusedHandoverBringsBackNoMarkThatIsGone(string $what, int $status, array $body): void
    {
        $id = $this->relay();
        $this->decideAgain($id);
        WpStub::answer($status, $body);
        $this->during(ReportSender::REPORT_PATH, function () use ($id, $what): void {
            if ($what === 'deleted') {
                wp_delete_comment($id, true);
            } else {
                self::assertTrue($this->otherProcess()->consent->withdrawOne($id));
            }
        });

        $this->runReports();

        self::assertCount(1, self::textsSent(), 'the scenario');
        self::assertNull($this->mark($id));
    }

    /** The comment was deleted before the request: nobody could withdraw its text by the mark. */
    public function testAReportOfADeletedCommentWritesNoMark(): void
    {
        $this->configure(['report_consent' => true]);
        $id = $this->restored('Komentarz usunięty przed wysłaniem zgłoszenia.');
        wp_delete_comment($id, true);
        self::counted('przekazane');

        $this->runReports();

        self::assertCount(1, self::textsSent(), 'the scenario');
        self::assertNull($this->mark($id));
        self::assertNotSame([], $this->plugin->reports->relayed(), 'the key\'s record still covers it');
    }

    /** A moderator changes their mind and back: one more report of the same comment waits. */
    private function decideAgain(int $id): void
    {
        wp_set_comment_status($id, 'hold');
        wp_set_comment_status($id, 'approve');
    }
}
