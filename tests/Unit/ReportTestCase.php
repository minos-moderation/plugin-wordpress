<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\ReportSender;
use Minos\WordPress\Settings;
use WpStub;

/**
 * Helpers for the rules R1-R7: comments with a verdict, a moderator at the screen, and the
 * requests that reached the two report routes. Invented comments only.
 */
abstract class ReportTestCase extends PluginTestCase
{
    /** The moderator who is signed in, and an administrator. */
    protected const MODERATOR = 7;
    protected const ADMINISTRATOR = 1;

    protected function setUp(): void
    {
        parent::setUp();
        WpStub::$userCaps[self::MODERATOR] = ['moderate_comments'];
        WpStub::$userCaps[self::ADMINISTRATOR] = ['moderate_comments', 'manage_options'];
    }

    /**
     * A comment with a verdict, and the moderator signed in after it.
     *
     * @param string              $qualification The verdict.
     * @param string              $text          The comment.
     * @param array<string,mixed> $extra         Payload fields over the defaults.
     * @return int The comment.
     */
    protected function assessed(string $qualification, string $text = 'Komentarz testowy do oceny.', array $extra = []): int
    {
        WpStub::$currentUser = 0;
        $id = $this->post($text);
        self::assertSame(200, $this->deliver(self::verdict($id, $qualification, $extra)));
        WpStub::$currentUser = self::MODERATOR;
        WpStub::$requests = [];
        return $id;
    }

    /**
     * A blocked comment a moderator restored: one report waits.
     *
     * @param string $text The comment.
     * @return int The comment.
     */
    protected function restored(string $text = 'Komentarz zablokowany niesłusznie.'): int
    {
        $id = $this->assessed('zablokowane', $text, ['kategorie' => ['spam']]);
        self::assertTrue(wp_set_comment_status($id, 'approve'));
        return $id;
    }

    /** One WP-Cron run of the reports, by nobody. */
    protected function runReports(): void
    {
        $user = WpStub::$currentUser;
        WpStub::$currentUser = 0;
        do_action(ReportSender::HOOK);
        WpStub::$currentUser = $user;
    }

    /**
     * What waits to be reported.
     *
     * @return array<int,array<string,mixed>> The reports, oldest first.
     */
    protected function waiting(): array
    {
        return array_values($this->plugin->reports->reports());
    }

    /**
     * The withdrawals not confirmed yet.
     *
     * @return array<int,array<string,mixed>>
     */
    protected function open(): array
    {
        return array_values(array_filter($this->plugin->reports->withdrawals(), static function (array $row): bool {
            return $row['open'] === true;
        }));
    }

    /**
     * The bodies sent to one route, in order.
     *
     * @param string $path The route.
     * @return array<int,array<string,mixed>>
     */
    protected static function sentTo(string $path): array
    {
        $bodies = [];
        foreach (WpStub::$requests as $request) {
            if (substr($request['url'], -strlen($path)) === $path) {
                $bodies[] = json_decode($request['args']['body'], true);
            }
        }
        return $bodies;
    }

    /** Saves the settings as the form does: every hook of `update_option` runs. */
    protected function save(array $change): void
    {
        update_option(Settings::OPTION, $change + $this->plugin->settings->all());
    }

    /** The gateway's `200` to a report, and to a withdrawal. */
    protected static function counted(string $relay = 'bez_tresci'): void
    {
        WpStub::answer(200, ['zliczone' => true, 'przekazanie' => $relay]);
    }

    protected static function withdrawn(): void
    {
        WpStub::answer(200, ['wycofano' => true]);
    }

    /**
     * A refusal of the gateway.
     *
     * @param int      $status The HTTP status.
     * @param string   $code   The `kod`.
     * @param int|null $wait   The `ponow_za_s`.
     */
    protected static function refusal(int $status, string $code, ?int $wait = null): void
    {
        WpStub::answer($status, ['blad' => ['kod' => $code, 'komunikat' => 'odmowa'] + ($wait === null ? [] : ['ponow_za_s' => $wait])]);
    }
}
