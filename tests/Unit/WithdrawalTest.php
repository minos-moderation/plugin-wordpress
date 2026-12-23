<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Admin\ReportsScreen;
use Minos\WordPress\Admin\SettingsPage;
use Minos\WordPress\Log;
use Minos\WordPress\Meta;
use Minos\WordPress\RelayedMark;
use Minos\WordPress\ReportQueue;
use Minos\WordPress\ReportSender;
use Minos\WordPress\Retention;
use Minos\WordPress\Settings;
use Minos\WordPress\Uninstaller;
use WpStub;

/**
 * Shared rules R3 (the setting), R6 and R7: the consent, and taking it back - when it is
 * switched off, for one comment, before the key changes, and before the plugin goes.
 */
final class WithdrawalTest extends ReportTestCase
{
    private const ALL = ['wszystkie' => true];

    /** @var ReportsScreen */
    private $screen;

    protected function setUp(): void
    {
        parent::setUp();
        $this->screen = new ReportsScreen($this->plugin->wp, $this->plugin->settings, $this->plugin->reports,
            $this->plugin->consent, $this->plugin->log);
    }

    public function testTheConsentIsOffOnAFreshInstallAfterAnUpdateAndForAnythingButTrue(): void
    {
        self::assertFalse($this->plugin->settings->consent());
        $before = Settings::defaults();
        unset($before['report_consent']);
        WpStub::$options[Settings::OPTION] = $before;
        do_action('init');
        self::assertFalse($this->plugin->settings->consent(), 'settings an earlier version stored');
        foreach (['1', 1, 'true', null] as $value) {
            self::assertFalse(Settings::normalise(['report_consent' => $value])['report_consent']);
        }
    }

    public function testTheSettingsPageSaysWhatIsSentAndTheBoxIsUnchecked(): void
    {
        $this->configure();
        $page = $this->page();
        $page->registerSettings();
        WpStub::$currentUser = self::ADMINISTRATOR;
        ob_start();
        $page->reportsIntro();
        $page->field(['name' => 'report_consent']);
        $html = (string)ob_get_clean();

        self::assertStringContainsString('type="checkbox"', $html);
        self::assertStringNotContainsString("checked='checked'", $html);
        foreach (['TEKST KOMENTARZA', 'sprawdzenia przez człowieka', 'Domyślnie wyłączone', 'wp:NUMER', 'dane osobowe'] as $said) {
            self::assertStringContainsString($said, $html);
        }
        self::assertTrue($page->sanitizeSettings(['report_consent' => '1'])['report_consent']);
        self::assertFalse($page->sanitizeSettings([])['report_consent']);
    }

    public function testTheDefaultNoticeUnderTheFormNamesTheHumanReviewOnlyWithTheConsent(): void
    {
        $this->configure();
        self::assertSame(Settings::defaultNotice(), $this->plugin->settings->noticeText());
        $this->save(['report_consent' => true]);
        self::assertStringContainsString(Settings::consentNotice(), $this->plugin->settings->noticeText());
        $this->save(['notice_text' => 'Własny tekst.']);
        self::assertSame('Własny tekst.', $this->plugin->settings->noticeText());
    }

    public function testSwitchingTheConsentOffDropsTheWaitingTextsAndWithdrawsEverything(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        self::assertNotSame('', $this->waiting()[0]['text']);

        $this->save(['report_consent' => false]);

        self::assertSame([''], array_column($this->waiting(), 'text'), 'the report stays, its text does not');
        self::assertSame([], WpStub::$requests, 'sent from WP-Cron');
        self::withdrawn();
        self::counted();
        $this->runReports();
        self::assertSame([self::ALL], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([], $this->open());

        $this->now += 7200;
        $this->runReports();
        self::assertCount(1, self::sentTo(ReportSender::WITHDRAWAL_PATH), 'a confirmed withdrawal is final');
    }

    public function testSavingOtherSettingsWithdrawsNothing(): void
    {
        $this->configure(['report_consent' => true]);
        $this->save(['timeout_min' => 60]);
        $this->save(['enabled' => false]);
        self::assertSame([], $this->plugin->reports->withdrawals());
    }

    /** A withdrawal that cannot be stored leaves the consent on, for the administrator to see. */
    public function testTheConsentGoesOffOnlyOnceItsWithdrawalIsStored(): void
    {
        $this->configure(['report_consent' => true]);
        $name = ReportQueue::WITHDRAWAL_PREFIX . substr(hash('sha256', self::KEY), 0, 32);
        $this->before('INSERT ' . $name, static function (): void {
            throw new \RuntimeException('the database refused');
        });

        $this->save(['report_consent' => false, 'timeout_min' => 60]);

        self::assertTrue($this->plugin->settings->consent());
        self::assertSame(60, $this->plugin->settings->all()['timeout_min'], 'the other settings are saved');
        self::assertSame(['minos_report_consent'], array_column(WpStub::$settingsErrors, 'code'));
    }

    /**
     * @return array<string,array{0:int|null,1:string,2:int|null,3:int}> A status, its code, its
     *     `ponow_za_s` and the wait.
     */
    public static function unconfirmed(): array
    {
        return [
            'the review did not confirm'   => [502, 'wycofanie_nieudane', null, 60],
            'the pool is spent'            => [429, 'limit_wycofan_klucza', 30, 30],
            'the relay is not configured'  => [503, 'wycofanie_niedostepne', null, 60],
            'the key is being restored'    => [503, 'klucz_odtwarzany', 300, 300],
            'no answer'                    => [null, '', null, 60],
            'a page in the gateway\'s place' => [200, '', null, 60],
            'a refusal'                    => [403, 'nie_ta_powierzchnia', null, 3600],
        ];
    }

    /**
     * @dataProvider unconfirmed
     */
    public function testAWithdrawalIsKeptUntilTheGatewayConfirmsAlsoSwitchedOff(?int $status, string $code, ?int $wait, int $expected): void
    {
        $this->configure(['report_consent' => true]);
        $this->save(['report_consent' => false, 'enabled' => false]);
        $status === null ? WpStub::networkFailure() : self::refusal($status, $code, $wait);

        $this->runReports();
        $this->now += $expected - 1;
        $this->runReports();
        self::assertCount(1, self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertCount(1, $this->open());
        $this->now++;
        self::withdrawn();
        $this->runReports();

        self::assertSame([self::ALL, self::ALL], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([], $this->open());
    }

    public function testARefusedWithdrawalIsToldLoggedOnceAndOutlivesTheThirtyDays(): void
    {
        $this->configure(['report_consent' => true]);
        $this->save(['report_consent' => false]);
        for ($hour = 0; $hour < 3; $hour++) {
            self::refusal(403, 'nie_ta_powierzchnia');
            $this->runReports();
            $this->now += 3600;
        }
        self::assertCount(3, self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame(['nie_ta_powierzchnia'], array_column($this->plugin->log->entries(), 'code'));
        self::assertStringContainsString('odrzuciła wycofanie zgody', $this->notices());

        $this->now += 2 * Retention::DAYS * 86400;
        self::refusal(403, 'nie_ta_powierzchnia');
        $this->runReports();
        self::assertCount(1, $this->open());
    }

    /** Shared rule R6: it ends on a `brak_klucza` that comes once the thirty days have passed. */
    public function testAWithdrawalOfAKeyTheGatewayDoesNotKnowEndsLoudlyAfterThirtyDays(): void
    {
        $this->relay();
        $this->save(['report_consent' => false]);
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        self::assertStringContainsString('nie rozpoznaje klucza API', $this->notices());
        self::assertStringContainsString('Kod: brak_klucza', $this->notices());

        $this->now += Retention::DAYS * 86400 - 1;
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        self::assertCount(1, $this->open());

        $this->now += 7200;
        foreach ([[503, 'magazyn_niedostepny'], [502, 'wycofanie_nieudane']] as [$status, $code]) {
            self::refusal($status, $code);
            $this->runReports();
            self::assertCount(1, $this->open(), "after a {$code} a 200 may still come");
            self::assertStringContainsString('Kod: ' . $code, $this->notices());
            $this->now += 7200;
        }

        self::refusal(401, 'brak_klucza');
        $this->runReports();
        self::assertSame([], $this->plugin->reports->withdrawals());
        self::assertSame([], $this->plugin->reports->relayed());
        self::assertContains(Log::WITHDRAWAL_DROPPED, array_column($this->plugin->log->entries(), 'code'));
        $notices = $this->notices();
        self::assertStringContainsString('bez potwierdzenia bramy', $notices);
        self::assertStringContainsString('Kod: brak_klucza', $notices);
        self::assertStringNotContainsString(self::KEY, $notices);
    }

    /** Shared rule R6: the pause of a failed report, not the hourly one of a refusal. */
    public function testAnUnknownKeyIsAskedForAgainAfterThePauseOfAFailedReport(): void
    {
        $this->relay();
        $this->save(['report_consent' => false]);
        foreach ([[null, 60], [null, 120], [7, 7]] as [$wait, $pause]) {
            self::refusal(401, 'brak_klucza', $wait);
            $this->runReports();
            self::assertSame($this->now + $pause, $this->open()[0]['retry_at']);
            $this->now += $pause;
        }
    }

    /**
     * Shared rule R6: every withdrawal that fails is told with its code.
     *
     * @dataProvider unconfirmed
     */
    public function testAWithdrawalThatFailsIsToldOnEveryAdminScreen(?int $status, string $code, ?int $wait): void
    {
        $this->relay();
        $this->save(['report_consent' => false]);
        self::assertSame('', $this->notices(), 'nothing failed yet');
        $status === null ? WpStub::networkFailure() : self::refusal($status, $code, $wait);

        $this->runReports();

        $logged = array_column($this->plugin->log->entries(), 'code');
        self::assertCount(1, $logged);
        self::assertStringContainsString((string)$logged[0], $this->notices());
        self::assertStringContainsString('notice-error', $this->notices());
    }

    /**
     * Shared rule R6: for the old key a replacement is a leaving, with the consent on too. The
     * withdrawal waits for that key thirty days, and is told.
     */
    public function testAKeyReplacedOutsideTheFormIsALeavingForTheOldOne(): void
    {
        $other = 'wgb2b_inny_klucz_00000000000000000';
        $this->relay();
        WpStub::$options[Settings::KEY_OPTION] = $other;

        $this->runReports();
        self::assertSame([Settings::fingerprintOf(self::KEY)], array_column($this->open(), 'key'));
        self::assertSame([], WpStub::$requests);
        self::assertStringContainsString('Przywróć poprzedni klucz', $this->notices());
        self::assertStringContainsString('Kod: ' . Log::WITHDRAWAL_WAITS_FOR_KEY, $this->notices());
        $this->runReports();
        self::assertSame([Log::WITHDRAWAL_WAITS_FOR_KEY], array_column($this->plugin->log->entries(), 'code'), 'logged once');

        $this->now += Retention::DAYS * 86400 - 1;
        $this->runReports();
        self::assertCount(1, $this->open());
        $this->now++;
        $this->runReports();
        self::assertSame([], $this->plugin->reports->withdrawals());
        self::assertSame([], $this->plugin->reports->relayed());
        self::assertContains(Log::WITHDRAWAL_DROPPED, array_column($this->plugin->log->entries(), 'code'));
        self::assertStringContainsString('bez potwierdzenia bramy', $this->notices());
    }

    /** The old withdrawal goes on to the end of the thirty days its key's refusal began. */
    public function testAWithdrawalOfARefusedKeyThatWasReplacedKeepsItsEnd(): void
    {
        $this->relay();
        $this->save(['report_consent' => false]);
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        $this->now += 10 * 86400;
        WpStub::$options[Settings::KEY_OPTION] = 'wgb2b_inny_klucz_00000000000000000';
        $this->runReports();
        self::assertStringNotContainsString('możesz zmienić', $this->notices(), 'it is changed already');

        $this->now += (Retention::DAYS - 10) * 86400 - 1;
        $this->runReports();
        self::assertCount(1, $this->open());
        $this->now++;
        $this->runReports();
        self::assertSame([], $this->open());
        self::assertStringContainsString('Kod: brak_klucza', $this->notices());
    }

    /** Asked for again meanwhile, a withdrawal keeps the moment its thirty days began. */
    public function testAskingAgainDoesNotStartTheThirtyDaysAnew(): void
    {
        foreach (['refused', 'replaced'] as $why) {
            WpStub::$options[Settings::KEY_OPTION] = self::KEY;
            $this->relay();
            $this->save(['report_consent' => false]);
            if ($why === 'refused') {
                self::refusal(401, 'brak_klucza');
            } else {
                WpStub::$options[Settings::KEY_OPTION] = 'wgb2b_inny_klucz_00000000000000000';
            }
            $this->runReports();
            $this->now += 10 * 86400;
            $this->save(['report_consent' => true]);
            $this->save(['report_consent' => false]);
            $this->now += (Retention::DAYS - 10) * 86400;
            WpStub::$responses = [];
            $why === 'refused' ? self::refusal(401, 'brak_klucza') : self::withdrawn();
            $this->runReports();

            self::assertSame([], $this->plugin->reports->relayed(), $why);
            self::assertNotContains(Settings::fingerprintOf(self::KEY), array_column($this->open(), 'key'), $why);
        }
    }

    /** The end of an old withdrawal says nothing about a text that left after its count began. */
    public function testAnUnconfirmedEndKeepsTheRecordOfATextThatLeftLater(): void
    {
        $this->relay();
        $this->save(['report_consent' => false]);
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        $this->now += 30;
        $this->save(['report_consent' => true]);
        $this->restored('Komentarz przekazany po odmowie.');
        self::counted('przekazane');
        $this->runReports();
        self::assertCount(1, self::textsSent(), 'the scenario');

        $this->now += Retention::DAYS * 86400;
        self::refusal(401, 'brak_klucza');
        $this->runReports();

        self::assertSame([], $this->open(), 'the scenario: it ended');
        self::assertSame([$this->plugin->settings->fingerprint()], array_keys($this->plugin->reports->relayed()));
    }

    /** The key is back, so its count ends, and its withdrawal goes out under it. */
    public function testAKeyThatIsBackSendsItsWithdrawal(): void
    {
        $this->relay();
        WpStub::$options[Settings::KEY_OPTION] = 'wgb2b_inny_klucz_00000000000000000';
        $this->runReports();
        $this->now += (Retention::DAYS + 1) * 86400;
        WpStub::$options[Settings::KEY_OPTION] = self::KEY;
        self::withdrawn();

        $this->runReports();

        self::assertSame([self::ALL], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame(self::KEY, WpStub::$requests[0]['args']['headers']['X-Gateway-Key']);
        self::assertSame([], $this->plugin->reports->relayed());
    }

    /**
     * Shared rules A8, R6: that a key relayed a text is known until its withdrawal is confirmed,
     * and a confirmed withdrawal of one text does not end it.
     */
    public function testTheRecordOfARelayedTextOutlivesTheThirtyDaysAndASingleWithdrawal(): void
    {
        $id = $this->relay();
        self::assertTrue($this->plugin->consent->withdrawOne($id));
        self::withdrawn();
        $this->runReports();
        self::assertSame([], $this->open(), 'the scenario: the single one is confirmed');

        $this->now += 3 * Retention::DAYS * 86400;
        $this->runReports();

        self::assertSame([$this->plugin->settings->fingerprint()], array_keys($this->plugin->reports->relayed()));
    }

    /** From the first `brak_klucza` on, whatever comes later; the old withdrawal goes on. */
    public function testAKeyRefusedOnceMayBeReplacedAlsoAfterAnotherAnswer(): void
    {
        $other = 'wgb2b_inny_klucz_00000000000000000';
        $this->relay();
        $this->save(['report_consent' => false]);
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        $this->now += 60;
        self::refusal(503, 'magazyn_niedostepny');
        $this->runReports();
        self::assertCount(2, WpStub::$requests, 'the scenario');

        self::assertSame($other, $this->page()->sanitizeKey($other));

        WpStub::$options[Settings::KEY_OPTION] = $other;
        $this->runReports();
        self::assertContains(Settings::fingerprintOf(self::KEY), array_column($this->open(), 'key'));
    }

    /** The administrator has thirty days from the first such answer to see the notice. */
    public function testTheThirtyDaysOfAnUnknownKeyCountFromItsFirstRefusal(): void
    {
        $this->relay();
        $this->save(['report_consent' => false]);
        self::refusal(503, 'wycofanie_niedostepne');
        $this->runReports();
        $this->now += (Retention::DAYS + 1) * 86400;
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        $this->now += 300;
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        self::assertCount(1, $this->open(), 'refused a moment ago');
        self::assertStringContainsString('nie rozpoznaje klucza API', $this->notices());

        $this->now += Retention::DAYS * 86400;
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        self::assertSame([], $this->plugin->reports->withdrawals());
    }

    /**
     * Review of #20, finding 5: a restored backup, an import, a change in the database.
     *
     * @return array<string,array{0:bool}> Whether the gateway answered the report.
     */
    public static function relayedOrMaybe(): array
    {
        return ['the text was relayed' => [true], 'no answer, so it may have been' => [false]];
    }

    /**
     * @dataProvider relayedOrMaybe
     */
    public function testAConsentThatIsOffWithoutTheFormIsWithdrawnByTheNextRun(bool $answered): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $answered ? self::counted('przekazane') : WpStub::networkFailure();
        $this->runReports();
        $this->runReports();
        self::assertSame([], $this->plugin->reports->withdrawals(), 'the consent is on: nothing to withdraw');
        WpStub::$options[Settings::OPTION]['report_consent'] = false;

        self::refusal(502, 'wycofanie_nieudane');
        $this->runReports();
        self::assertSame([self::ALL], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertNotContains(true, array_map('boolval', array_column($this->waiting(), 'text')));
        $asked = $this->open()[0]['asked'];
        $this->runReports();
        self::assertSame($asked, $this->open()[0]['asked'], 'one that is open is not asked for again');

        $this->now += 60;
        self::withdrawn();
        self::counted();
        $this->runReports();
        $this->now += 7200;
        $this->runReports();
        self::assertCount(2, self::sentTo(ReportSender::WITHDRAWAL_PATH), 'and a confirmed one is final');
        self::assertSame([], $this->plugin->reports->relayed());
    }

    /**
     * Review of plugin-mybb#21, finding 4: nothing was relayed, so the key could be replaced
     * before its withdrawal was confirmed.
     */
    public function testAWithdrawalThatCoversNothingEndsWithItsKey(): void
    {
        $this->configure(['report_consent' => true]);
        $this->save(['report_consent' => false]);
        self::refusal(503, 'wycofanie_niedostepne');
        $this->runReports();
        $this->now += 60;
        self::refusal(503, 'wycofanie_niedostepne');
        $this->runReports();
        self::assertCount(1, $this->open(), 'under its own key it goes on');
        WpStub::$options[Settings::KEY_OPTION] = $this->page()->sanitizeKey('wgb2b_inny_klucz_00000000000000000');

        $this->runReports();

        self::assertSame([], $this->plugin->reports->withdrawals());
        self::assertSame('', $this->notices());
    }

    /** The consent is on again, and the key was changed past the form: texts are still there. */
    public function testAWithdrawalThatCoversATextOutlivesItsKey(): void
    {
        $this->relay();
        $this->save(['report_consent' => false]);
        $this->save(['report_consent' => true]);
        WpStub::$options[Settings::KEY_OPTION] = 'wgb2b_inny_klucz_00000000000000000';

        $this->runReports();

        self::assertCount(1, $this->open());
        self::assertSame([], WpStub::$requests);
    }

    /** Also while moderation is off, when no report goes and none would lose its text later. */
    public function testAConsentThatIsOffWithoutTheFormDeletesTheWaitingTexts(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        WpStub::$options[Settings::OPTION] = ['report_consent' => false, 'enabled' => false] + WpStub::$options[Settings::OPTION];

        $this->runReports();

        self::assertSame([''], array_column($this->waiting(), 'text'));
    }

    /** Leaving, there is time for one request: the one that covers everything. */
    public function testTheLastChanceIsOneRequest(): void
    {
        $this->relay();
        $key = $this->plugin->settings->fingerprint();
        $this->plugin->reports->withdraw(ReportQueue::ALL, '', $key);
        $this->plugin->reports->withdraw(ReportQueue::ONE, 'wp:55', $key);
        self::withdrawn();

        $this->plugin->reportSender->sendWithdrawals($this->now + 30);

        self::assertSame([self::ALL], self::sentTo(ReportSender::WITHDRAWAL_PATH));
    }

    /** One of everything goes first, however many single ones were queued before it. */
    public function testTheWithdrawalOfEverythingGoesBeforeTheSingleOnes(): void
    {
        $this->relay();
        $key = $this->plugin->settings->fingerprint();
        $this->plugin->reports->withdraw(ReportQueue::ALL, '', $key);
        $everything = array_keys($this->plugin->reports->withdrawals())[0];
        $row = WpStub::$options[$everything];
        unset(WpStub::$options[$everything]);
        $this->plugin->reports->withdraw(ReportQueue::ONE, 'wp:55', $key);
        WpStub::$options[$everything] = $row;
        self::withdrawn();
        self::withdrawn();

        $this->runReports();

        self::assertSame([self::ALL, ['id' => 'wp:55']], self::sentTo(ReportSender::WITHDRAWAL_PATH));
    }

    /** Shared rule R6: the text must not arrive after its withdrawal. */
    public function testAWithdrawalWaitsForATextOnItsWay(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $name = array_keys($this->plugin->reports->reports())[0];
        WpStub::$options[$name] = ['started' => $this->now, 'text_out' => true] + WpStub::$options[$name];
        $this->save(['report_consent' => false]);

        $this->runReports();
        self::assertSame([], WpStub::$requests);

        $this->now += ReportQueue::STALE_S;
        self::withdrawn();
        self::counted();
        $this->runReports();
        self::assertSame([ReportSender::WITHDRAWAL_PATH, ReportSender::REPORT_PATH], array_map(static function (array $request): string {
            return (string)parse_url($request['url'], PHP_URL_PATH);
        }, WpStub::$requests));
        self::assertArrayNotHasKey('tekst', self::sentTo(ReportSender::REPORT_PATH)[0]);
    }

    /** The consent goes off while the request with the text is out: withdrawn after it. */
    public function testATextAnsweredAfterItsWithdrawalIsWithdrawnAgain(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $confirmed = false;
        add_filter('pre_http_request', function ($answer, $args, $url) use (&$confirmed) {
            if (!$confirmed && strpos($url, 'wycofanie') === false) {
                $confirmed = true;
                // Another request withdraws, and its withdrawal is confirmed, meanwhile.
                $this->save(['report_consent' => false]);
                $name = array_keys($this->plugin->reports->withdrawals())[0];
                WpStub::$options[$name] = ['open' => false, 'closed_at' => $this->now] + WpStub::$options[$name];
            }
            return $answer;
        }, 10, 3);
        self::counted('przekazane');
        self::withdrawn();

        $this->runReports();
        self::assertTrue($confirmed, 'the scenario ran');
        self::assertSame([], $this->open());
        self::assertSame([self::ALL], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([], $this->plugin->reports->relayed());
    }

    /** A withdrawal asked for again while the first is being answered stays open. */
    public function testAnAnswerToAnEarlierWithdrawalDoesNotEndALaterOne(): void
    {
        $this->configure(['report_consent' => true]);
        $this->save(['report_consent' => false]);
        $again = false;
        add_filter('pre_http_request', function ($answer) use (&$again) {
            if (!$again) {
                $again = true;
                $this->save(['report_consent' => true]);
                $this->save(['report_consent' => false]);
            }
            return $answer;
        });
        self::withdrawn();

        $this->runReports();

        self::assertCount(1, $this->open());
    }

    /** `id`: a moderator takes one comment out of the review. */
    public function testOneCommentsTextIsWithdrawnByItsItemId(): void
    {
        $id = $this->relay();
        $comment = get_comment($id);
        $actions = $this->screen->addAction([], $comment);
        self::assertCount(1, $actions);
        self::assertSame([], $this->screen->addAction([], get_comment($this->assessed('bezpieczne'))), 'no text left the forum');

        self::assertSame('https://forum.example/wp-admin/edit-comments.php', $this->clickAction($id, true));
        self::withdrawn();
        $this->runReports();

        self::assertSame([['id' => 'wp:' . $id]], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([], $this->screen->addAction([], $comment));
        self::assertNotSame([], $this->plugin->reports->relayed(), 'one withdrawn text does not release the key');
    }

    /** Its report got no answer and waits with the text: withdrawn, it goes on without it. */
    public function testWithdrawingOneCommentDropsTheTextOfItsWaitingReportOnly(): void
    {
        $this->configure(['report_consent' => true]);
        $id = $this->restored('Komentarz, którego zgłoszenie czeka.');
        WpStub::networkFailure();
        $this->runReports();
        $this->restored('Inny komentarz.');
        self::assertNotContains('', array_column($this->waiting(), 'text'), 'the scenario: both texts wait');

        self::assertTrue($this->plugin->consent->withdrawOne($id));

        self::assertSame(['', 'Inny komentarz.'], array_column($this->waiting(), 'text'));
        self::assertCount(2, $this->waiting());
    }

    public function testOneCommentIsWithdrawnOnlyByAModeratorWithTheNonce(): void
    {
        $id = $this->relay();
        self::assertSame('check_admin_referer', $this->clickAction($id, false));
        WpStub::$currentUser = 9;
        self::assertSame([], $this->screen->addAction([], get_comment($id)));
        self::assertSame('wp_die', $this->clickAction($id, true));
        self::assertSame([], $this->plugin->reports->withdrawals());
    }

    /** Shared rule R6: a withdrawal that is not stored is told to the moderator who asked. */
    public function testAWithdrawalOfOneCommentThatIsNotStoredIsToldAtOnce(): void
    {
        $id = $this->relay();
        add_filter('query', static function ($query) {
            if (strpos($query, 'INSERT ' . ReportQueue::WITHDRAWAL_PREFIX) === 0) {
                throw new \RuntimeException('baza');
            }
            return $query;
        });

        self::assertSame('wp_die', $this->clickAction($id, true));

        self::assertSame([], $this->open());
        self::assertNotNull($this->field($id, Meta::RELAYED), 'the action stays in the list');
    }

    /** Shared rule R7: only the key a text left under can withdraw it. */
    public function testTheKeyIsNotReplacedUntilItsTextsAreWithdrawn(): void
    {
        $other = 'wgb2b_inny_klucz_00000000000000000';
        $this->configure(['report_consent' => true]);
        self::assertSame($other, $this->page()->sanitizeKey($other), 'nothing left under this key yet');
        $this->relay();

        self::assertSame(self::KEY, $this->page()->sanitizeKey($other));
        self::assertSame(['minos_api_key_relayed'], array_column(WpStub::$settingsErrors, 'code'));
        $this->save(['report_consent' => false]);
        self::refusal(502, 'wycofanie_nieudane');
        $this->runReports();
        self::assertSame(self::KEY, $this->page()->sanitizeKey($other), 'not confirmed yet');

        $this->now += 60;
        self::withdrawn();
        $this->runReports();
        self::assertSame($other, $this->page()->sanitizeKey($other));
    }

    public function testAKeyTheGatewayDoesNotKnowMayBeReplaced(): void
    {
        $other = 'wgb2b_inny_klucz_00000000000000000';
        $this->relay();
        $this->save(['report_consent' => false]);
        WpStub::$responses = [['response' => ['code' => 401], 'body' => '<html>firewall</html>']];
        $this->runReports();
        self::assertSame(self::KEY, $this->page()->sanitizeKey($other), 'a 401 that is not the gateway\'s');

        $this->now += 3600;
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        self::assertSame($other, $this->page()->sanitizeKey($other));
        self::assertStringContainsString('możesz zmienić już teraz', $this->notices());
    }

    /** The gateway knew the key again after that refusal: only it can withdraw the new text. */
    public function testATextThatLeftAfterTheKeyWasRefusedLocksTheKeyAgain(): void
    {
        $other = 'wgb2b_inny_klucz_00000000000000000';
        $this->relay();
        $this->save(['report_consent' => false]);
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        self::assertSame($other, $this->page()->sanitizeKey($other), 'the scenario: the refusal released the key');

        $this->now += 30;
        $this->save(['report_consent' => true]);
        $this->restored('Komentarz przekazany po odmowie.');
        self::counted('przekazane');
        $this->runReports();

        self::assertCount(1, self::textsSent(), 'the scenario: a text left under the key again');
        self::assertTrue(ReportQueue::isHopeless($this->open()[0]), 'the scenario: the refusal still stands');
        self::assertSame(self::KEY, $this->page()->sanitizeKey($other));
    }

    /**
     * @return array<string,array{0:int,1:array<string,mixed>,2:bool}> An answer to a report with
     *     a text, and whether the text may be at the review.
     */
    public static function whetherRelayed(): array
    {
        return [
            'the key is revoked'               => [401, ['blad' => ['kod' => 'brak_klucza']], false],
            'the gateway refused the report'   => [403, ['blad' => ['kod' => 'profil_niedozwolony']], false],
            'the pool is spent'                => [429, ['blad' => ['kod' => 'limit_zgloszen_klucza']], false],
            'the relay is off'                 => [200, ['zliczone' => true, 'przekazanie' => 'wylaczone'], false],
            'the review refused the text'      => [200, ['zliczone' => true, 'przekazanie' => 'odrzucone'], false],
            'the review has it'                => [200, ['zliczone' => true, 'przekazanie' => 'przekazane'], true],
            'an answer that does not say'      => [200, [], true],
            'the relay failed on the way'      => [502, ['blad' => ['kod' => 'przekazanie_nieudane']], true],
            'a refusal that is not the gateway\'s' => [403, [], true],
        ];
    }

    /**
     * Review of #20, finding 4: a key that relayed nothing does not lock its own field.
     *
     * @dataProvider whetherRelayed
     */
    public function testOnlyATextThatMayBeAtTheReviewLocksTheKey(int $status, array $body, bool $relayed): void
    {
        $other = 'wgb2b_inny_klucz_00000000000000000';
        $this->configure(['report_consent' => true]);
        $id = $this->restored();
        WpStub::answer($status, $body);

        $this->runReports();

        self::assertCount(1, self::textsSent(), 'the scenario: the text left the forum');
        self::assertSame($relayed ? self::KEY : $other, $this->page()->sanitizeKey($other));
        self::assertSame($relayed, $this->plugin->reports->relayed() !== []);
        self::assertSame($relayed, $this->field($id, Meta::RELAYED) !== null);
    }

    /** A refusal says nothing about what left under the key before. */
    public function testARefusedReportDoesNotReleaseAKeyThatRelayedATextBefore(): void
    {
        $other = 'wgb2b_inny_klucz_00000000000000000';
        $id = $this->relay();
        // The earlier text went as another revision, so its record names another item.
        $before = RelayedMark::of($this->now, $this->plugin->settings->fingerprint(), 'wp:' . $id . '.7');
        WpStub::$meta[$id][Meta::RELAYED] = $before;
        $this->now += 86400;
        wp_set_comment_status($id, 'hold');
        wp_set_comment_status($id, 'approve');
        self::assertCount(1, $this->waiting(), 'the scenario: a second decision about the same comment');
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        self::assertSame(self::KEY, $this->page()->sanitizeKey($other));
        self::assertSame($before, $this->field($id, Meta::RELAYED), 'with the moment of that handover');
    }

    /** The first try got no answer, so its text may be there, whatever the second one gets. */
    public function testARefusedRetryDoesNotUndoATryWithoutAnAnswer(): void
    {
        $this->configure(['report_consent' => true]);
        $this->restored();
        $name = array_keys($this->plugin->reports->reports())[0];
        // One process died with its request, without a word.
        $this->plugin->reports->markRelayed($this->plugin->settings->fingerprint(), $name);
        $this->now += ReportQueue::STALE_S;
        self::refusal(401, 'brak_klucza');

        $this->runReports();

        self::assertNotSame([], $this->plugin->reports->relayed());
    }

    /** The key changed outside the form: the withdrawal waits for the key it is for. */
    public function testAWithdrawalNeverGoesUnderAnotherKey(): void
    {
        $this->relay();
        WpStub::$options[Settings::KEY_OPTION] = 'wgb2b_inny_klucz_00000000000000000';
        $this->save(['report_consent' => false]);
        self::withdrawn();
        $this->runReports();

        self::assertCount(1, self::sentTo(ReportSender::WITHDRAWAL_PATH), 'the new key\'s own');
        self::assertCount(1, $this->open());
        self::assertStringContainsString('Przywróć poprzedni klucz', $this->notices());

        WpStub::$options[Settings::KEY_OPTION] = self::KEY;
        self::withdrawn();
        $this->runReports();
        self::assertSame([], $this->open());
        self::assertSame(self::KEY, end(WpStub::$requests)['args']['headers']['X-Gateway-Key']);
    }

    /** Shared rule R7: while the key is still there, once, then everything goes. */
    public function testDeletingThePluginWithdrawsEverythingFirst(): void
    {
        $id = $this->relay();
        self::withdrawn();

        Uninstaller::run($this->plugin->wp);

        self::assertSame([self::ALL], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame(self::KEY, WpStub::$requests[0]['args']['headers']['X-Gateway-Key']);
        self::assertSame([], WpStub::$options);
        self::assertNull($this->field($id, Meta::RELAYED));
        self::assertSame([], WpStub::$mails, 'nothing is left to tell');
    }

    /**
     * @dataProvider unconfirmed
     */
    public function testAGatewayThatDoesNotConfirmNeverStopsTheDeletionAndTheAdministratorIsTold(?int $status, string $code, ?int $wait): void
    {
        $id = $this->relay();
        // A text on its way and a withdrawal not due hold the last request back no more.
        $this->plugin->consent->withdrawOne($id);
        WpStub::$options[Settings::KEY_OPTION] = self::KEY;
        $status === null ? WpStub::networkFailure() : self::refusal($status, $code, $wait);
        WpStub::$options['admin_email'] = 'admin@example.invalid';

        Uninstaller::run($this->plugin->wp);

        self::assertCount(1, WpStub::$requests, 'one request, so at most ten seconds');
        self::assertSame(ReportSender::TIMEOUT_S, WpStub::$requests[0]['args']['timeout']);
        self::assertSame(['admin_email'], array_keys(WpStub::$options));
        self::assertCount(1, WpStub::$mails);
        self::assertSame('admin@example.invalid', WpStub::$mails[0][0]);
        self::assertStringNotContainsString(self::KEY, implode(' ', WpStub::$mails[0]));
        self::assertStringContainsString('did not confirm the withdrawal', $this->serverLog());
        self::assertStringNotContainsString(self::KEY, $this->serverLog());
    }

    /**
     * Shared rule R7 has no condition. The backup is from before the consent, and the text was
     * relayed after it: nothing in the database tells of it any more.
     */
    public function testDeletingThePluginWithdrawsAlsoWithTheConsentOffAndNoRecord(): void
    {
        $this->configure();
        $backup = WpStub::$options;
        $this->relay();
        WpStub::$options = $backup;
        $this->runReports();
        call_user_func(WpStub::$lifecycle['deactivate']);
        self::assertSame([[], []], [WpStub::$requests, WpStub::$mails], 'the scenario: the plugin knows of nothing');
        self::withdrawn();

        Uninstaller::run($this->plugin->wp);

        self::assertSame([self::ALL], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([[], []], [WpStub::$options, WpStub::$mails]);
        self::assertSame('', $this->serverLog());
    }

    /**
     * @dataProvider unconfirmed
     */
    public function testADeletionWithoutARecordThatIsNotConfirmedIsTold(?int $status, string $code, ?int $wait): void
    {
        $this->configure();
        WpStub::$options['admin_email'] = 'admin@example.invalid';
        $status === null ? WpStub::networkFailure() : self::refusal($status, $code, $wait);

        Uninstaller::run($this->plugin->wp);

        self::assertSame([self::ALL], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame(['admin@example.invalid'], array_column(WpStub::$mails, 0));
        self::assertStringContainsString('did not confirm the withdrawal', $this->serverLog());
        self::assertSame(['admin_email'], array_keys(WpStub::$options));
    }

    public function testDeletingAPluginWithoutAKeySendsNothing(): void
    {
        WpStub::$options[Settings::OPTION] = Settings::defaults();
        Uninstaller::run($this->plugin->wp);
        self::assertSame([[], [], []], [WpStub::$requests, WpStub::$options, WpStub::$mails]);
    }

    /** WP-Cron stops with the plugin, so the withdrawal is tried at once and otherwise kept. */
    public function testDeactivationWithdrawsWhatWasRelayedAndKeepsWhatIsNotConfirmed(): void
    {
        $this->relay();
        WpStub::networkFailure();
        call_user_func(WpStub::$lifecycle['deactivate']);
        self::assertSame([self::ALL], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertCount(1, $this->open());

        call_user_func(WpStub::$lifecycle['activate']);
        $this->now += 60;
        self::withdrawn();
        $this->runReports();
        self::assertSame([], $this->open());
    }

    /** Shared rule R7: no admin page of the plugin is left to say it. */
    public function testADeactivationThatIsNotConfirmedIsLoggedAndMailed(): void
    {
        $this->relay();
        WpStub::$options['admin_email'] = 'admin@example.invalid';
        WpStub::networkFailure();
        call_user_func(WpStub::$lifecycle['deactivate']);

        self::assertCount(1, WpStub::$mails);
        self::assertSame('admin@example.invalid', WpStub::$mails[0][0]);
        self::assertStringContainsString('dezaktywowana', WpStub::$mails[0][2]);
        self::assertStringNotContainsString(self::KEY, implode(' ', WpStub::$mails[0]));
        self::assertContains(Log::WITHDRAWAL_UNCONFIRMED, array_column($this->plugin->log->entries(), 'code'));
    }

    public function testADeactivationWithNothingLeftAtTheReviewTellsNobody(): void
    {
        $this->relay();
        self::withdrawn();
        call_user_func(WpStub::$lifecycle['deactivate']);
        self::assertSame([], WpStub::$mails);
        self::assertSame([], $this->plugin->log->entries());

        // The consent is on and nothing was relayed since: no answer leaves nothing there.
        call_user_func(WpStub::$lifecycle['activate']);
        WpStub::networkFailure();
        call_user_func(WpStub::$lifecycle['deactivate']);
        self::assertCount(2, self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([], WpStub::$mails);
    }

    /** The consent went off in the database, and no run has seen it yet. */
    public function testADeactivationWithdrawsWhatWasRelayedAlsoWithTheConsentOff(): void
    {
        $this->relay();
        WpStub::$options[Settings::OPTION]['report_consent'] = false;
        self::withdrawn();

        call_user_func(WpStub::$lifecycle['deactivate']);

        self::assertSame([self::ALL], self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([], $this->plugin->reports->relayed());
        self::assertSame([], WpStub::$mails);
    }

    /** Another plugin's mail hook throws: the plugin is deactivated all the same. */
    public function testAnEmailThatFailsStopsNoDeactivation(): void
    {
        $this->relay();
        add_filter('wp_mail', static function (): void {
            throw new \RuntimeException('sekret w wyjątku');
        });
        WpStub::networkFailure();

        call_user_func(WpStub::$lifecycle['deactivate']);

        self::assertStringContainsString('e-mail', $this->serverLog());
        self::assertStringNotContainsString('sekret', $this->serverLog());
    }

    public function testDeactivationOfAForumThatNeverConsentedSendsNothing(): void
    {
        $this->configure();
        call_user_func(WpStub::$lifecycle['deactivate']);
        self::assertSame([], WpStub::$requests);
        self::assertSame([], $this->plugin->reports->withdrawals());
    }

    private function page(): SettingsPage
    {
        return new SettingsPage($this->plugin->settings, $this->plugin->log, $this->plugin->receiver,
            $this->plugin->stats, $this->plugin->reports);
    }

    /** What the administrator reads on every admin screen. */
    private function notices(): string
    {
        $user = WpStub::$currentUser;
        WpStub::$currentUser = self::ADMINISTRATOR;
        ob_start();
        $this->screen->renderNotices();
        WpStub::$currentUser = $user;
        return (string)ob_get_clean();
    }

    /**
     * Follows the row action's link.
     *
     * @return string Where it redirects, or what stopped it.
     */
    private function clickAction(int $id, bool $nonce): string
    {
        WpStub::$hooks['wp_redirect'] = [];
        add_filter('wp_redirect', static function ($location): void {
            throw new \RuntimeException($location);
        });
        $_GET = ['c' => (string)$id];
        $_REQUEST = $nonce ? ['_wpnonce' => wpstub_nonce(ReportsScreen::ACTION . '_' . $id)] : [];
        try {
            $this->screen->handleAction();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        } finally {
            $_GET = $_REQUEST = [];
        }
        self::fail('the action did not redirect');
    }
}
