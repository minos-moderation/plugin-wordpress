<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Platform;
use Minos\WordPress\Plugin;
use Minos\WordPress\ReportQueue;
use Minos\WordPress\ReportSender;
use Minos\WordPress\Settings;
use WpStub;

/**
 * Shared rules R3, R5, R6, R7 while two processes work at once: a run may take minutes, and an
 * administrator withdraws the consent, deactivates the plugin or changes the key, or the next
 * run starts, while it waits for the gateway. The other process runs here inside the first
 * one's HTTP request ({@see ReportTestCase::during}) or between two of its statements
 * ({@see ReportTestCase::before}).
 */
final class OverlappingRunsTest extends ReportTestCase
{
    private const OTHER_KEY = 'wgb2b_inny_klucz_00000000000000000';

    /** Review of #20, finding 1: a text the withdrawal deleted is not brought back and sent. */
    public function testADeactivationDuringARunStopsTheTextsThatWait(): void
    {
        $this->labelsThenText();
        $this->during(ReportSender::REPORT_PATH, static function (): void {
            self::withdrawn();
            self::counted();
            call_user_func(WpStub::$lifecycle['deactivate']);
        });

        $this->runReports();

        self::assertSame([['wszystkie' => true]], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertCount(1, self::sentTo(ReportSender::REPORT_PATH), 'deactivated: the run ends');
        self::assertSame([], self::textsSent());
        self::assertSame([''], array_column($this->waiting(), 'text'));
        self::assertSame([], $this->open());
        self::assertSame([], WpStub::$mails);
    }

    /**
     * @return array<string,array{0:int}> Seconds the other process's clock is ahead.
     */
    public static function clocks(): array
    {
        return ['behind' => [-60], 'the same' => [0], 'a second ahead' => [1], 'a minute ahead' => [60]];
    }

    /**
     * The deactivation of another process withdraws while a text is on its way, and no later run
     * comes: the run that sent the text withdraws it, whatever either clock says.
     *
     * @dataProvider clocks
     */
    public function testARunWithdrawsItsTextAfterADeactivationWithAnotherClock(int $ahead): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored('Tekst w drodze.');
        self::withdrawn();
        self::counted('przekazane');
        self::withdrawn();
        $this->during(ReportSender::REPORT_PATH, function () use ($ahead): void {
            $this->processAhead($ahead)->consent->beforeDeactivation();
        });

        $this->runReports();

        self::assertCount(1, self::textsSent(), 'the scenario');
        self::assertCount(2, self::sentTo(ReportSender::WITHDRAWAL_PATH), 'before the text arrived, and after');
        self::assertSame([], $this->open());
        self::assertSame([], $this->plugin->reports->relayed());
    }

    /**
     * The consent switched off by another process while a text is on its way: the same run sends
     * the withdrawal.
     *
     * @dataProvider clocks
     */
    public function testARunWithdrawsItsTextAfterTheConsentWentOffWithAnotherClock(int $ahead): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored('Tekst w drodze.');
        self::counted('przekazane');
        self::withdrawn();
        $this->during(ReportSender::REPORT_PATH, function () use ($ahead): void {
            $other = $this->processAhead($ahead);
            $other->reports->withdraw(ReportQueue::ALL, '', $other->settings->fingerprint());
            WpStub::$options[Settings::OPTION]['report_consent'] = false;
        });

        $this->runReports();

        self::assertCount(1, self::textsSent(), 'the scenario');
        self::assertCount(1, self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([], $this->open());
    }

    /** The plugin in another process, on a server with another clock. */
    private function processAhead(int $seconds): Plugin
    {
        return new Plugin(new Platform(function () use ($seconds): int {
            return $this->now + $seconds;
        }));
    }

    /** The same finding, with the consent switched off and on again. */
    public function testATextTheWithdrawalDeletedStaysDeletedWhenTheConsentIsBack(): void
    {
        $this->labelsThenText();
        self::counted();
        self::counted();
        $this->during(ReportSender::REPORT_PATH, function (): void {
            $this->save(['report_consent' => false]);
            $this->save(['report_consent' => true]);
        });

        $this->runReports();

        self::assertTrue($this->plugin->settings->consentNow(), 'the scenario');
        self::assertCount(2, self::sentTo(ReportSender::REPORT_PATH));
        self::assertSame([], self::textsSent());
        self::assertSame([], $this->waiting());
        self::assertCount(1, $this->open());
    }

    /** The same finding: one report a decision, whichever run sends it. */
    public function testTwoRunsAtOnceSendEachReportOnce(): void
    {
        $this->configure(['report_consent' => true]);
        $ids = [$this->restored('Pierwszy.'), $this->restored('Drugi.'), $this->restored('Trzeci.')];
        WpStub::$requests = [];
        for ($answer = 0; $answer < 3; $answer++) {
            self::counted('przekazane');
        }
        $this->during(ReportSender::REPORT_PATH, function (): void {
            $this->otherProcess()->reportSender->run();
        });

        $this->runReports();

        $sent = array_column(self::sentTo(ReportSender::REPORT_PATH), 'id');
        sort($sent);
        self::assertSame(array_map(static function (int $id): string {
            return 'wp:' . $id;
        }, $ids), $sent);
        self::assertSame([], $this->waiting(), 'a row the other run finished is not created again');
    }

    /** Taking a report is one conditional write: the other run wins between the read and it. */
    public function testAReportTakenBetweenTheReadAndTheWriteIsNotSentAgain(): void
    {
        $this->configure();
        $this->restored();
        self::counted();
        $this->before('UPDATE ' . $this->reportName(), function (): void {
            $this->otherProcess()->reportSender->run();
        });

        $this->runReports();

        self::assertCount(1, self::sentTo(ReportSender::REPORT_PATH));
        self::assertSame([], $this->waiting());
    }

    /** The same moment, for a text: a withdrawal of the consent that comes there is not lost. */
    public function testATextDeletedBetweenTheReadAndTheWriteStaysDeleted(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $name = $this->reportName();
        self::counted();
        $this->before('UPDATE ' . $name, static function () use ($name): void {
            WpStub::$options[$name] = ['text' => '', 'rev' => 'inny'] + WpStub::$options[$name];
        });

        $this->runReports();

        self::assertCount(1, self::sentTo(ReportSender::REPORT_PATH));
        self::assertSame([], self::textsSent());
    }

    /** A moderator withdraws the one text right after its report was taken; the consent stays. */
    public function testATextWithdrawnAfterItsReportWasTakenDoesNotLeave(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $name = $this->reportName();
        self::counted();
        $this->before('UPDATE ' . $name, function () use ($name): void {
            $this->before('SELECT ' . Settings::OPTION, function (): void {
                $this->plugin->reports->dropTexts(null);
            });
        });

        $this->runReports();

        self::assertCount(1, self::sentTo(ReportSender::REPORT_PATH));
        self::assertSame([], self::textsSent());
        self::assertSame([], $this->plugin->reports->relayed());
    }

    public function testAnAnswerCreatesNoRowThatIsGone(): void
    {
        $this->configure();
        $this->restored();
        $name = $this->reportName();
        self::refusal(502, 'przekazanie_nieudane');
        $this->during(ReportSender::REPORT_PATH, static function () use ($name): void {
            unset(WpStub::$options[$name]);
        });

        $this->runReports();

        self::assertSame([], $this->waiting());
    }

    public function testAReportForgottenAfterItWasTakenIsNotSentWithItsText(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $name = $this->reportName();
        // Between taking the report and reading its text: the consent is read there.
        $this->before('UPDATE ' . $name, function () use ($name): void {
            $this->before('SELECT ' . Settings::OPTION, static function () use ($name): void {
                unset(WpStub::$options[$name]);
            });
        });

        $this->runReports();

        self::assertArrayNotHasKey($name, WpStub::$options, 'the scenario ran');
        self::assertSame([], WpStub::$requests);
        self::assertSame([], $this->plugin->reports->relayed());
    }

    /**
     * Review of plugin-mybb#21, finding 2: how long a request is on its way counts from the
     * moment the report was taken, however long the run took before.
     */
    public function testASlowRunKeepsItsReportsFromTheNextOne(): void
    {
        $this->configure();
        $this->restored('Pierwszy.');
        $this->restored('Drugi.');
        WpStub::$requests = [];
        self::counted();
        self::counted();
        $this->during(ReportSender::REPORT_PATH, function (): void {
            $this->now += 290;
            $this->during(ReportSender::REPORT_PATH, function (): void {
                $this->now += 11;
                $this->otherProcess()->reportSender->run();
            });
        });

        $this->runReports();

        self::assertCount(2, self::sentTo(ReportSender::REPORT_PATH));
        self::assertSame([], $this->waiting());
    }

    /** A process given up for dead answers after all: the row is the later run's. */
    public function testALateAnswerDoesNotChangeAReportAnotherRunTookOver(): void
    {
        $this->configure();
        $this->restored();
        self::refusal(429, 'limit_zgloszen_klucza', 3000);
        self::refusal(429, 'limit_zgloszen_klucza', 30);
        $this->during(ReportSender::REPORT_PATH, function (): void {
            $this->now += ReportQueue::STALE_S;
            $this->otherProcess()->reportSender->run();
        });

        $this->runReports();

        self::assertCount(2, WpStub::$requests, 'the scenario: both sent it');
        self::assertSame($this->now + 3000, $this->waiting()[0]['retry_at']);
    }

    public function testTwoRunsAtOnceSendAWithdrawalOnce(): void
    {
        $this->configure(['report_consent' => true]);
        $this->save(['report_consent' => false]);
        self::withdrawn();
        $this->during(ReportSender::WITHDRAWAL_PATH, function (): void {
            $this->otherProcess()->reportSender->run();
        });

        $this->runReports();

        self::assertCount(1, self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([], $this->open());
    }

    /** Consented to again, and sent while the withdrawal of the earlier texts was on its way. */
    public function testATextThatLeftDuringAWithdrawalIsNotForgottenWithTheEarlierOnes(): void
    {
        $this->relay();
        $this->save(['report_consent' => false]);
        self::counted('przekazane');
        self::withdrawn();
        $this->during(ReportSender::WITHDRAWAL_PATH, function (): void {
            $this->now++;
            WpStub::$options[Settings::OPTION]['report_consent'] = true;
            $this->plugin->reports->add(901, 0, 1, ['item' => 'wp:901', 'wersja' => '', 'from' => 'zablokowane',
                'category' => '', 'to' => 'bezpieczne', 'profile' => 'forum_adult', 'text' => 'Nowy tekst.']);
            $this->otherProcess()->reportSender->run();
        });

        $this->runReports();

        self::assertSame(['Nowy tekst.'], self::textsSent(), 'the scenario');
        self::assertSame([], $this->open());
        self::assertSame([$this->plugin->settings->fingerprint()], array_keys($this->plugin->reports->relayed()));
    }

    /**
     * Shared rules R6, R7: a text on its way while the plugin is deactivated may arrive after
     * the withdrawal, and WP-Cron is off afterwards.
     */
    public function testATextOnItsWayDuringADeactivationIsWithdrawnByTheRunThatSentIt(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        self::withdrawn();
        self::counted('przekazane');
        self::withdrawn();
        $this->during(ReportSender::REPORT_PATH, function (): void {
            call_user_func(WpStub::$lifecycle['deactivate']);
            self::assertCount(1, $this->open(), 'a confirmation does not cover a text still on its way');
            self::assertCount(1, WpStub::$mails, 'nobody knows yet whether the text is taken back');
        });

        $this->runReports();

        self::assertCount(2, self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame(ReportSender::WITHDRAWAL_PATH, (string)parse_url((string)end(WpStub::$requests)['url'], PHP_URL_PATH));
        self::assertSame([], $this->open());
        self::assertSame([], $this->plugin->reports->relayed());
    }

    /**
     * Review of plugin-mybb#21, finding 1: the plugin is still active while its deactivation
     * waits for the gateway.
     */
    public function testARunThatStartsDuringTheDeactivationSendsNoTextAndSchedulesNothing(): void
    {
        $this->relay();
        do_action('init');
        self::assertCount(1, self::events(ReportSender::HOOK));
        $blocked = $this->assessed('zablokowane', 'Tekst zatwierdzony w trakcie dezaktywacji.');
        self::withdrawn();
        $scheduled = null;
        $this->during(ReportSender::WITHDRAWAL_PATH, function () use ($blocked, &$scheduled): void {
            $scheduled = self::events(ReportSender::HOOK);
            do_action('init');
            wp_set_comment_status($blocked, 'approve');
            $this->otherProcess()->reportSender->run();
        });

        call_user_func(WpStub::$lifecycle['deactivate']);

        self::assertSame([], $scheduled, 'WP-Cron is off before the gateway is asked');
        self::assertSame([], self::events(ReportSender::HOOK));
        self::assertSame([''], array_column($this->waiting(), 'text'), 'the decision waits without its text');
        self::assertCount(1, WpStub::$requests, 'the withdrawal alone');
        self::assertSame([], $this->plugin->reports->relayed());

        // Active again: the report goes, and so does the text of the next decision.
        call_user_func(WpStub::$lifecycle['activate']);
        self::counted();
        $this->runReports();
        $this->restored('Następny tekst.');
        self::counted('przekazane');
        $this->runReports();
        self::assertSame(['Następny tekst.'], self::textsSent());
    }

    /** A text queued before, and a run that starts first thing: no text may leave either. */
    public function testNoTextLeavesOnceTheDeactivationHasBegun(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $this->plugin->settings->setLeaving(true);
        self::assertFalse($this->plugin->settings->consentNow());
        $this->restored('Komentarz zatwierdzony już po jej początku.');
        self::assertSame('', $this->waiting()[1]['text'], 'nor is one stored');
        WpStub::$requests = [];

        $this->runReports();
        self::assertSame([], self::sentTo(ReportSender::REPORT_PATH));

        // A deactivation that broke off, or a restored backup, does not stop them for good.
        $this->now += Settings::LEAVING_S;
        self::assertTrue($this->plugin->settings->consentNow());
        WpStub::$responses = [];
        self::withdrawn();
        self::counted();
        self::counted();
        $this->runReports();
        self::assertCount(2, self::sentTo(ReportSender::REPORT_PATH));
    }

    /** Shared rule R5: a run is for the key it began with; the next one sends the rest. */
    public function testAKeyReplacedDuringARunEndsItAndTheNextOneSendsUnderTheNewKey(): void
    {
        $this->labelsThenText();
        self::counted();
        $this->during(ReportSender::REPORT_PATH, static function (): void {
            WpStub::$staleOptions[Settings::KEY_OPTION] = self::KEY;
            WpStub::$options[Settings::KEY_OPTION] = self::OTHER_KEY;
        });

        $this->runReports();
        self::assertCount(1, self::sentTo(ReportSender::REPORT_PATH));
        self::assertSame([], self::textsSent());

        self::counted('przekazane');
        $this->runReports();
        self::assertCount(1, self::textsSent());
        self::assertSame(self::OTHER_KEY, end(WpStub::$requests)['args']['headers']['X-Gateway-Key']);
        self::assertSame([Settings::fingerprintOf(self::OTHER_KEY)], array_keys($this->plugin->reports->relayed()));
    }

    /** The key is replaced after the report was taken, before its text is recorded as relayed. */
    public function testAKeyReplacedAfterTheReportWasTakenStopsTheRun(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $done = false;
        $this->before('INSERT ' . ReportQueue::RELAYED_PREFIX . substr(Settings::fingerprintOf(self::KEY), 0, 32),
            static function () use (&$done): void {
                $done = true;
                WpStub::$staleOptions[Settings::KEY_OPTION] = self::KEY;
                WpStub::$options[Settings::KEY_OPTION] = self::OTHER_KEY;
            });

        $this->runReports();

        self::assertTrue($done, 'the scenario ran');
        self::assertSame([], WpStub::$requests);
        self::assertSame([], $this->plugin->reports->relayed());

        self::counted('przekazane');
        $this->runReports();
        self::assertCount(1, self::textsSent());
        self::assertSame(self::OTHER_KEY, WpStub::$requests[0]['args']['headers']['X-Gateway-Key']);
    }

    /**
     * Shared rules R3, R5: what may happen right after a report was taken.
     *
     * @return array<string,array{0:string,1:bool}> The change, and whether the report has a text.
     */
    public static function reasonsToStop(): array
    {
        $cases = [];
        foreach (['the key is replaced', 'moderation is switched off', 'the plugin is leaving'] as $change) {
            $cases[$change . ', labels only'] = [$change, false];
            $cases[$change . ', with a text'] = [$change, true];
        }
        return $cases;
    }

    /**
     * The key, the switch and the deactivation are read again once the report is taken, for a
     * report of labels only too; the report is given back as it was.
     *
     * @dataProvider reasonsToStop
     */
    public function testWhatChangesOnceAReportIsTakenStopsItsRequest(string $change, bool $text): void
    {
        $this->configure(['report_consent' => $text]);
        $this->restored();
        $name = $this->reportName();
        $before = WpStub::$options[$name];
        // After the last look at them before the write that takes the report.
        $this->before('UPDATE ' . $name, static function () use ($change): void {
            WpStub::$staleOptions[Settings::KEY_OPTION] = self::KEY;
            WpStub::$staleOptions[Settings::OPTION] = WpStub::$options[Settings::OPTION];
            if ($change === 'the key is replaced') {
                WpStub::$options[Settings::KEY_OPTION] = self::OTHER_KEY;
            } elseif ($change === 'moderation is switched off') {
                WpStub::$options[Settings::OPTION]['enabled'] = false;
            } else {
                (new Settings(new Platform(WpStub::$clock)))->setLeaving(true);
            }
        });

        $this->runReports();

        self::assertSame([], WpStub::$requests);
        self::assertSame([], $this->plugin->reports->relayed());
        $after = WpStub::$options[$name];
        self::assertSame([0, 0, false], [$after['started'], $after['attempts'], $after['text_out']]);
        self::assertSame($change === 'the plugin is leaving' ? '' : $before['text'], $after['text'], 'leaving deletes the text');
    }

    /** Shared rule R5 for a withdrawal: never under a key that is not the forum's any more. */
    public function testAKeyReplacedOnceAWithdrawalIsTakenStopsItsRequest(): void
    {
        $this->relay();
        $this->save(['report_consent' => false]);
        $name = array_keys($this->plugin->reports->withdrawals())[0];
        $this->before('UPDATE ' . $name, static function (): void {
            WpStub::$staleOptions[Settings::KEY_OPTION] = self::KEY;
            WpStub::$options[Settings::KEY_OPTION] = self::OTHER_KEY;
        });

        $this->runReports();

        self::assertSame(self::OTHER_KEY, WpStub::$options[Settings::KEY_OPTION], 'the scenario ran');
        self::assertSame([], WpStub::$requests);
        self::assertSame(0, $this->open()[0]['started'], 'given back');
    }

    /** The same rule between two withdrawals of one run. */
    public function testAKeyReplacedDuringAWithdrawalLeavesTheNewKeysOwnToTheNextRun(): void
    {
        $this->relay();
        $this->save(['report_consent' => false]);
        $this->during(ReportSender::WITHDRAWAL_PATH, function (): void {
            WpStub::$staleOptions[Settings::KEY_OPTION] = self::KEY;
            WpStub::$options[Settings::KEY_OPTION] = self::OTHER_KEY;
        });
        // A text left under the other key once, so its withdrawal waits for it.
        $this->plugin->reports->markRelayed(Settings::fingerprintOf(self::OTHER_KEY), 'minos_test');
        $this->plugin->reports->settleRelayed(Settings::fingerprintOf(self::OTHER_KEY), 'minos_test', true);
        self::withdrawn();
        self::withdrawn();

        $this->runReports();
        self::assertSame([self::KEY], $this->keysUsed());

        $this->runReports();
        self::assertSame([self::KEY, self::OTHER_KEY], $this->keysUsed());
    }

    /** @return array<int,string> The key of every request, in order. */
    private function keysUsed(): array
    {
        return array_map(static function (array $request): string {
            return $request['args']['headers']['X-Gateway-Key'];
        }, WpStub::$requests);
    }

    /**
     * How the request of a report ends after the withdrawal was sent.
     *
     * @return array<string,array{0:int|null,1:string}>
     */
    public static function endsOfAReport(): array
    {
        return ['no answer' => [null, ''], 'a failure' => [502, 'przekazanie_nieudane'], 'a refusal' => [403, 'nie_ta_powierzchnia']];
    }

    /**
     * Shared rule R6: a withdrawal confirmed while a text was on its way is asked for again
     * however that request ended.
     *
     * @dataProvider endsOfAReport
     */
    public function testAWithdrawalIsSentAgainHoweverTheReportEnded(?int $status, string $code): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $status === null ? WpStub::networkFailure() : self::refusal($status, $code);
        $this->during(ReportSender::REPORT_PATH, function (): void {
            $this->save(['report_consent' => false]);
            $name = array_keys($this->plugin->reports->withdrawals())[0];
            WpStub::$options[$name] = ['open' => false, 'closed_at' => $this->now] + WpStub::$options[$name];
        });

        $this->runReports();
        self::assertCount(1, self::textsSent(), 'the scenario');

        // The same run or the next one sends it: once more, and that one covers the text.
        self::withdrawn();
        $this->now += 60;
        $this->runReports();
        self::assertContains(['wszystkie' => true], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([], $this->plugin->reports->relayed());
    }

    /** The answer to a withdrawal that was on its way when the report ended does not end it. */
    public function testAReportThatEndsDuringAWithdrawalIsCoveredByAnother(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $this->during(ReportSender::REPORT_PATH, function (): void {
            $this->save(['report_consent' => false]);
            $name = array_keys($this->plugin->reports->withdrawals())[0];
            WpStub::$options[$name] = ['started' => $this->now, 'asked' => 'w drodze'] + WpStub::$options[$name];
        });
        self::counted('przekazane');
        self::withdrawn();

        $this->runReports();

        $asked = array_column($this->plugin->reports->withdrawals(), 'asked');
        self::assertCount(1, $asked);
        self::assertNotSame('w drodze', $asked[0]);
    }

    /** Shared rule F3: moderation switched off during a run ends it. */
    public function testModerationSwitchedOffDuringARunEndsIt(): void
    {
        $this->labelsThenText();
        self::counted();
        $this->during(ReportSender::REPORT_PATH, static function (): void {
            WpStub::$staleOptions[Settings::OPTION] = WpStub::$options[Settings::OPTION];
            WpStub::$options[Settings::OPTION]['enabled'] = false;
        });

        $this->runReports();

        self::assertCount(1, self::sentTo(ReportSender::REPORT_PATH));
        self::assertCount(1, $this->waiting());
    }

    /** Two reports wait: the first of labels only, the second with its text. */
    private function labelsThenText(): void
    {
        $this->configure();
        $this->restored('Pierwszy komentarz.');
        WpStub::$options[Settings::OPTION]['report_consent'] = true;
        $this->restored('Drugi komentarz.');
        WpStub::$requests = [];
        self::assertSame(['', 'Drugi komentarz.'], array_column($this->waiting(), 'text'), 'the scenario');
    }

    /** The option of the one report that waits. */
    private function reportName(): string
    {
        self::assertCount(1, $this->plugin->reports->reports());
        return array_keys($this->plugin->reports->reports())[0];
    }
}
