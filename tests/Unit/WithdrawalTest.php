<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Admin\ReportsScreen;
use Minos\WordPress\Admin\SettingsPage;
use Minos\WordPress\Log;
use Minos\WordPress\Meta;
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
        $refuse = static function () {
            throw new \RuntimeException('the database refused');
        };
        add_filter('pre_update_option_' . $name, $refuse);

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

    /** The one end without a `200`: no key can ever send it. */
    public function testAWithdrawalOfAKeyTheGatewayDoesNotKnowIsForgottenAfterThirtyDays(): void
    {
        $this->relay();
        $this->save(['report_consent' => false]);
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        self::assertStringContainsString('nie rozpoznaje klucza API', $this->notices());

        $this->now += Retention::DAYS * 86400;
        self::refusal(401, 'brak_klucza');
        $this->runReports();
        self::assertCount(1, $this->open());

        $this->now++;
        $this->runReports();
        self::assertSame([], $this->plugin->reports->withdrawals());
        self::assertSame([], $this->plugin->reports->relayed());
        self::assertContains(Log::WITHDRAWAL_DROPPED, array_column($this->plugin->log->entries(), 'code'));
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

        $this->runReports();
        self::assertTrue($confirmed, 'the scenario ran');
        self::assertCount(1, $this->open(), 'asked for again');

        self::withdrawn();
        $this->runReports();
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
                $this->now += 5;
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

    public function testDeactivationOfAForumThatNeverConsentedSendsNothing(): void
    {
        $this->configure();
        call_user_func(WpStub::$lifecycle['deactivate']);
        self::assertSame([], WpStub::$requests);
        self::assertSame([], $this->plugin->reports->withdrawals());
    }

    /** With the consent on, a comment whose text the gateway relayed. */
    private function relay(): int
    {
        $this->configure(['report_consent' => true]);
        $id = $this->restored('Komentarz przekazany do sprawdzenia.');
        self::counted('przekazane');
        $this->runReports();
        self::assertNotSame([], $this->plugin->reports->relayed(), 'the scenario: the text left the forum');
        WpStub::$requests = [];
        return $id;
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
