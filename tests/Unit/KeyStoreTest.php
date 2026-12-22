<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Admin\CommentsScreen;
use Minos\WordPress\Meta;
use Minos\WordPress\Settings;
use WpStub;

/**
 * Shared rule F11: a `503` of the gateway's key store is transient. The comment stays
 * pending, the plugin waits `ponow_za_s` and sends again with the same key, and nobody is
 * told the key is invalid. Invented comments only.
 */
final class KeyStoreTest extends PluginTestCase
{
    /**
     * @return array<string,array{0:string,1:int}> The key store's codes and their waits.
     */
    public static function keyStoreRefusals(): array
    {
        return [
            'the key is being restored'       => ['klucz_odtwarzany', 300],
            'the key store is not reconciled' => ['magazyn_kluczy_nieuzgodniony', 300],
            'the key store is unavailable'    => ['magazyn_niedostepny', 30],
        ];
    }

    /**
     * @dataProvider keyStoreRefusals
     */
    public function testAKeyStoreRefusalKeepsTheKeyAndTheSameCommentGoesAgainAfterTheWait(string $code, int $wait): void
    {
        $this->configure();
        WpStub::answer(503, ['blad' => ['kod' => $code, 'ponow_za_s' => $wait]]);
        $id = $this->post('Komentarz wysłany, gdy magazyn kluczy był niedostępny.');

        self::assertTrue($this->pending($id));
        self::assertSame('0', $this->field($id, 'comment_approved'));
        self::assertNull($this->field($id, Meta::ERROR), 'no failure mode, no error on the comment');
        self::assertSame((string)($this->now + $wait), $this->field($id, Meta::RETRY_AT));
        self::assertNull($this->plugin->log->lastConfigError(), 'a 503 is no configuration error');
        self::assertSame(self::KEY, WpStub::$options[Settings::KEY_OPTION]);
        $this->assertTheAdministratorSeesAWaitAndNoInvalidKey($code);

        $this->now += $wait - 1;
        $this->runDueRetries();
        self::assertCount(1, WpStub::$requests, 'not before the gateway\'s moment');

        $this->now += 1;
        $this->runDueRetries();

        self::assertCount(2, WpStub::$requests);
        self::assertSame(self::KEY, WpStub::$requests[1]['args']['headers']['X-Gateway-Key'], 'the same key');
        self::assertSame(['wp:' . $id], $this->sentIds());
        self::assertSame((string)$this->now, $this->field($id, Meta::SUBMITTED_AT), 'accepted');
        self::assertNull($this->plugin->log->sendingPause());
    }

    /**
     * F11 keeps F5c: a wait that ends after the comment's time-out gives the failure mode at
     * once, and still leaves the key alone.
     *
     * @dataProvider keyStoreRefusals
     */
    public function testAWaitPastTheTimeoutAppliesTheFailureModeAndKeepsTheKey(string $code, int $wait): void
    {
        $this->configure();
        WpStub::answer(503, ['blad' => ['kod' => $code, 'ponow_za_s' => $wait]]);
        $id = $this->post('Komentarz, którego czas oczekiwania się kończy.');
        // The retry runs late, with less than the wait left before the time-out.
        $this->now += Settings::DEFAULT_TIMEOUT_MIN * 60 - $wait;
        WpStub::answer(503, ['blad' => ['kod' => $code, 'ponow_za_s' => $wait]]);
        $this->runDueRetries();

        self::assertSame(Meta::UNASSESSED, $this->field($id, Meta::STATUS));
        self::assertSame('0', $this->field($id, 'comment_approved'), 'fail-closed: held');
        self::assertSame($code, $this->field($id, Meta::ERROR), 'the reason is the gateway\'s code');
        self::assertNull($this->plugin->log->lastConfigError());
        self::assertSame(self::KEY, WpStub::$options[Settings::KEY_OPTION]);
    }

    /**
     * The admin notices and the log say the code and that the plugin waits; no configuration
     * error is shown.
     */
    private function assertTheAdministratorSeesAWaitAndNoInvalidKey(string $code): void
    {
        WpStub::$currentUser = 1;
        WpStub::$userCaps[1] = ['manage_options'];
        $screen = new CommentsScreen($this->plugin->wp, $this->plugin->settings, $this->plugin->log);
        ob_start();
        $screen->renderNotices();
        $notices = (string)ob_get_clean();

        $pause = $this->plugin->log->pausedUntil();
        self::assertNotNull($pause);
        self::assertStringContainsString($code, $notices);
        self::assertStringContainsString(esc_html(CommentsScreen::pauseMessage($pause)), $notices);
        self::assertStringNotContainsString('notice-error', $notices);
        $entries = $this->plugin->log->entries();
        self::assertSame([503, $code], [$entries[0]['http'] ?? null, $entries[0]['code'] ?? null]);
    }

    /** Runs the one-off events that fell due. */
    private function runDueRetries(): void
    {
        $due = array_filter(WpStub::$events, function (array $event): bool {
            return $event['recurrence'] === null && $event['at'] <= $this->now;
        });
        WpStub::$events = array_values(array_diff_key(WpStub::$events, $due));
        foreach ($due as $event) {
            do_action($event['hook'], ...$event['args']);
        }
    }
}
