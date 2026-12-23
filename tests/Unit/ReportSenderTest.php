<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Admin\ReportsScreen;
use Minos\WordPress\Log;
use Minos\WordPress\Meta;
use Minos\WordPress\ReportQueue;
use Minos\WordPress\ReportSender;
use Minos\WordPress\Retention;
use Minos\WordPress\Settings;
use WpStub;

/**
 * Shared rules R2, R3 (what is sent) and R4: the request of a report, the consent read when
 * it goes, and what each answer of the gateway means.
 */
final class ReportSenderTest extends ReportTestCase
{
    public function testWithoutTheConsentTheRequestCarriesLabelsOnly(): void
    {
        $this->configure();
        $id = $this->restored('Komentarz, którego treść zostaje na forum.');
        self::counted();

        $this->runReports();

        self::assertSame([[
            'id'       => 'wp:' . $id,
            'wersja'   => '3f0c9a41d2b7e8c5',
            'zwrocona' => ['kwalifikacja' => 'zablokowane', 'kategoria' => 'spam'],
            'poprawna' => ['kwalifikacja' => 'bezpieczne', 'kategoria' => null],
            'profil'   => 'forum_adult',
        ]], self::sentTo(ReportSender::REPORT_PATH));
        self::assertSame(self::KEY, WpStub::$requests[0]['args']['headers']['X-Gateway-Key']);
        self::assertSame(0, WpStub::$requests[0]['args']['redirection'], 'the key follows no redirect');
        self::assertSame([], $this->waiting());
        self::assertSame([], $this->plugin->reports->relayed(), 'no text left, so nothing is to be withdrawn');
        self::assertNull($this->field($id, Meta::RELAYED));
    }

    public function testWithTheConsentTheAssessedTextGoes(): void
    {
        $this->configure(['report_consent' => true]);
        $id = $this->restored('Komentarz <em>ze zgodą</em>.');
        self::counted('przekazane');

        $this->runReports();

        $body = self::sentTo(ReportSender::REPORT_PATH)[0];
        self::assertSame([true, 'Komentarz ze zgodą.'], [$body['zgoda'], $body['tekst']]);
        self::assertSame([], $this->waiting(), 'the forum keeps no copy of the text');
        self::assertSame([$this->plugin->settings->fingerprint() => $this->now], $this->plugin->reports->relayed());
    }

    /** Shared rule R3: queued under a consent that another request has withdrawn since. */
    public function testTheConsentIsReadWhenTheReportIsSentPastWhatThisRequestReadBefore(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored('Komentarz, dla którego cofnięto zgodę.');
        self::assertNotSame('', $this->waiting()[0]['text'], 'the scenario: the text waits with the report');
        WpStub::$staleOptions[Settings::OPTION] = WpStub::$options[Settings::OPTION];
        WpStub::$options[Settings::OPTION]['report_consent'] = false;
        self::assertTrue($this->plugin->settings->consent(), 'the scenario: this process still reads the consent as on');
        self::counted();

        $this->runReports();

        $body = self::sentTo(ReportSender::REPORT_PATH)[0];
        self::assertArrayNotHasKey('tekst', $body);
        self::assertArrayNotHasKey('zgoda', $body);
        self::assertSame([], $this->plugin->reports->relayed());
    }

    /**
     * The consent withdrawn, by another request, between the report being marked as on its
     * way and its own request: the last check is the database's, made after the mark.
     */
    public function testAConsentWithdrawnAtTheLastMomentStopsTheText(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        self::counted();
        $done = false;
        $name = array_keys($this->plugin->reports->reports())[0];
        $this->before('UPDATE ' . $name, static function () use ($name, &$done): void {
            $done = true;
            WpStub::$staleOptions[Settings::OPTION] = WpStub::$options[Settings::OPTION];
            WpStub::$options[Settings::OPTION]['report_consent'] = false;
        });

        $this->runReports();

        self::assertTrue($done, 'the scenario ran');
        self::assertArrayNotHasKey('tekst', self::sentTo(ReportSender::REPORT_PATH)[0]);
    }

    /** Another plugin's filter on the settings may refuse the consent, never give it. */
    public function testAFilterMayRefuseTheConsentNeverGiveIt(): void
    {
        $force = static function (bool $consent): void {
            WpStub::$hooks['option_' . Settings::OPTION] = [];
            add_filter('option_' . Settings::OPTION, static function ($value) use ($consent) {
                return ['report_consent' => $consent] + $value;
            });
        };
        $this->configure(['report_consent' => true]);
        self::assertTrue($this->plugin->settings->consentNow());
        $force(false);
        self::assertFalse($this->plugin->settings->consentNow());
        $this->configure(['report_consent' => false]);
        $force(true);
        self::assertTrue($this->plugin->settings->consent(), 'the scenario');
        self::assertFalse($this->plugin->settings->consentNow());
    }

    public function testADatabaseThatDoesNotAnswerIsNoMissingOption(): void
    {
        WpStub::$dbError = 'MySQL server has gone away';
        $failed = 0;
        foreach (['storedOption', 'storedOptions'] as $read) {
            try {
                $this->plugin->wp->$read(Settings::OPTION);
            } catch (\RuntimeException $e) {
                $failed++;
            }
        }
        self::assertSame(2, $failed);
    }

    /** Its text would not count as on its way any more, and a withdrawal would not wait. */
    public function testAReportOnItsWayIsNotForgottenForItsAge(): void
    {
        $this->configure();
        $this->restored();
        $name = array_keys($this->plugin->reports->reports())[0];
        $this->now += Retention::DAYS * 86400 + 1;
        WpStub::$options[$name]['started'] = $this->now;

        $this->runReports();
        self::assertCount(1, $this->waiting());

        $this->now += ReportQueue::STALE_S;
        $this->runReports();
        self::assertSame([], $this->waiting());
    }

    /** A database that does not answer has not said that the consent is off. */
    public function testAFailedReadIsNoWithdrawalAndSendsNothing(): void
    {
        $this->relay();
        $this->restored('Następny komentarz.');
        WpStub::$requests = [];
        WpStub::$dbError = 'MySQL server has gone away';

        $this->runReports();

        WpStub::$dbError = '';
        self::assertSame([], WpStub::$requests);
        self::assertSame([], $this->plugin->reports->withdrawals());
        self::assertSame(['Następny komentarz.'], array_column($this->waiting(), 'text'));
    }

    /**
     * @return array<string,array{0:string,1:bool}> `przekazanie`, and whether the
     *     administrator is told of a lost text.
     */
    public static function finalAnswers(): array
    {
        return ['przekazane' => ['przekazane', false], 'bez_tresci' => ['bez_tresci', false],
            'wylaczone' => ['wylaczone', false], 'odrzucone' => ['odrzucone', true]];
    }

    /**
     * @dataProvider finalAnswers
     */
    public function testA200IsFinalAndOnlyARefusedTextIsTold(string $relay, bool $lost): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        self::counted($relay);

        $this->runReports();
        $this->now += 7200;
        $this->runReports();

        self::assertCount(1, self::sentTo(ReportSender::REPORT_PATH), 'never sent again');
        self::assertSame($lost, $this->plugin->log->lastTextLost() !== null);
        self::assertCount($lost ? 1 : 0, ReportsScreen::statusMessages($this->plugin->reports, $this->plugin->log));
        self::assertNull($this->plugin->log->lastReportError());
    }

    /**
     * @return array<string,array{0:int|null,1:string,2:int|null,3:int}> A status (null: no
     *     answer), its code, its `ponow_za_s`, and the seconds the plugin waits.
     */
    public static function retryableAnswers(): array
    {
        return [
            'the relay failed'           => [502, 'przekazanie_nieudane', null, 60],
            'the report pool is spent'   => [429, 'limit_zgloszen_klucza', 30, 30],
            'the counters failed'        => [503, 'licznik_niedostepny', 5, 5],
            'the key is being restored'  => [503, 'klucz_odtwarzany', 300, 300],
            'another 5xx'                => [500, '', null, 60],
            'a time-out on the way'      => [408, '', null, 60],
            'another 2xx'                => [204, '', null, 60],
            'no answer'                  => [null, '', null, 60],
        ];
    }

    /**
     * @dataProvider retryableAnswers
     */
    public function testAnAnswerThatDidNotCountKeepsTheSameReport(?int $status, string $code, ?int $wait, int $expected): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $status === null ? WpStub::networkFailure() : self::refusal($status, $code, $wait);

        $this->runReports();
        $this->now += $expected - 1;
        $this->runReports();
        self::assertCount(1, self::sentTo(ReportSender::REPORT_PATH), 'not before its time');
        $this->now++;
        self::counted('przekazane');
        $this->runReports();

        $sent = self::sentTo(ReportSender::REPORT_PATH);
        self::assertCount(2, $sent);
        self::assertSame($sent[0], $sent[1], 'the same report');
        self::assertSame([], $this->waiting());
        self::assertSame(self::KEY, WpStub::$options[Settings::KEY_OPTION], 'the key stays');
        self::assertNull($this->plugin->log->lastReportError());
        self::assertNull($this->plugin->log->sendingPause(), 'the assessments go on');
    }

    public function testThePauseDoublesUpToAnHourAndTheReportIsForgottenAfterThirtyDays(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $pauses = [];
        for ($try = 0; $try < 9; $try++) {
            WpStub::networkFailure();
            $this->runReports();
            $pauses[] = $this->waiting()[0]['retry_at'] - $this->now;
            $this->now = $this->waiting()[0]['retry_at'];
        }
        self::assertSame([60, 120, 240, 480, 960, 1920, 3600, 3600, 3600], $pauses);
        self::assertCount(1, $this->plugin->log->entries(), 'one entry for one reason, not one per try');

        $this->now += Retention::DAYS * 86400;
        $sent = count(WpStub::$requests);
        $this->runReports();
        self::assertSame([], $this->waiting());
        self::assertCount($sent, WpStub::$requests);
    }

    public function testARunStopsAtTheFirstAnswerThatAsksToWait(): void
    {
        $this->configure();
        $this->restored('Pierwszy komentarz.');
        $this->restored('Drugi komentarz.');
        WpStub::$requests = [];
        self::refusal(429, 'limit_zgloszen_klucza', 30);

        $this->runReports();

        self::assertCount(1, WpStub::$requests);
        self::assertCount(2, $this->waiting());
    }

    /**
     * @return array<string,array{0:int,1:string}>
     */
    public static function wrongRequests(): array
    {
        return ['a wrong label' => [400, 'bledna_etykieta'], 'an unknown key' => [401, 'brak_klucza'],
            'a profile' => [403, 'profil_niedozwolony'], 'a redirect' => [302, '']];
    }

    /**
     * @dataProvider wrongRequests
     */
    public function testAnyOtherRefusalIsToldToTheAdministratorAndNeverResent(int $status, string $code): void
    {
        $this->configure(['report_consent' => true]);
        $id = $this->restored('Treść, której nie wolno zapisać w dzienniku.');
        self::refusal($status, $code);

        $this->runReports();
        $this->now += 7200;
        $this->runReports();

        self::assertCount(1, self::sentTo(ReportSender::REPORT_PATH));
        self::assertSame([], $this->waiting());
        $error = $this->plugin->log->lastReportError();
        self::assertSame([$status, $code === '' ? 'http_302' : $code], [$error['http'] ?? null, $error['code'] ?? null]);
        self::assertStringContainsString('zgłoszenie błędnego werdyktu', $this->notices());
        $log = (string)json_encode([$this->plugin->log->entries(), WpStub::$options[Log::REPORTING_OPTION]], JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('nie wolno', $log);
        self::assertStringNotContainsString(self::KEY, $log);
        self::assertSame($id, $this->plugin->log->entries()[0]['comment']);

        // The next report the gateway takes ends the notice.
        $this->restored('Następny komentarz.');
        self::counted('przekazane');
        $this->runReports();
        self::assertSame('', $this->notices());
    }

    /** Shared rules F3, R4, A8. */
    public function testSwitchedOffAReportWaitsAndIsForgottenAfterThirtyDays(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $this->save(['enabled' => false]);

        $this->runReports();
        self::assertSame([], WpStub::$requests);
        self::assertCount(1, $this->waiting());

        $this->now += Retention::DAYS * 86400 + 1;
        $this->runReports();
        self::assertSame([], WpStub::$requests);
        self::assertSame([], $this->waiting());
    }

    /** Shared rule F6: one report whose request throws stops no withdrawal and no later run. */
    public function testAFailingRequestKeepsTheReportAndIsLoggedByStepOnly(): void
    {
        $this->configure();
        $id = $this->restored();
        $throw = true;
        add_filter('pre_http_request', static function ($answer) use (&$throw) {
            if ($throw) {
                throw new \RuntimeException('sekret w wyjątku');
            }
            return $answer;
        });

        $this->runReports();

        self::assertCount(1, $this->waiting());
        self::assertContains([Log::failureCode(Log::STEP_REPORT), $id], array_map(static function (array $entry): array {
            return [$entry['code'], $entry['comment']];
        }, $this->plugin->log->entries()));
        self::assertStringNotContainsString('sekret w', (string)json_encode(WpStub::$options, JSON_UNESCAPED_UNICODE));
        $throw = false;
        $this->now += 60;
        self::counted();
        $this->runReports();
        self::assertSame([], $this->waiting());
    }

    /** A process that died in the middle: the report is sent again, once it is surely dead. */
    public function testAReportLeftOnItsWayIsSentAgain(): void
    {
        $this->configure();
        $this->restored();
        $name = array_keys($this->plugin->reports->reports())[0];
        WpStub::$options[$name]['started'] = $this->now;

        $this->now += ReportQueue::STALE_S - 1;
        $this->runReports();
        self::assertSame([], WpStub::$requests, 'another process may still be sending it');

        $this->now++;
        self::counted();
        $this->runReports();
        self::assertCount(1, WpStub::$requests);
    }

    public function testTheRunIsScheduled(): void
    {
        do_action('init');

        self::assertCount(1, self::events(ReportSender::HOOK));
        self::assertNotNull(self::events(ReportSender::HOOK)[0]['recurrence']);
    }

    /** What the administrator reads on every admin screen. */
    private function notices(): string
    {
        $user = WpStub::$currentUser;
        WpStub::$currentUser = self::ADMINISTRATOR;
        ob_start();
        (new ReportsScreen($this->plugin->wp, $this->plugin->settings, $this->plugin->reports, $this->plugin->consent,
            $this->plugin->log))->renderNotices();
        WpStub::$currentUser = $user;
        return (string)ob_get_clean();
    }
}
