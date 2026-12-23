<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Platform;
use Minos\WordPress\Plugin;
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

    /** @var string PHP's own error log during a test. */
    private $errorLog = '';

    /** @var string The setting before. */
    private $errorLogBefore = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->errorLog = (string)tempnam(sys_get_temp_dir(), 'minos-log');
        $this->errorLogBefore = (string)ini_set('error_log', $this->errorLog);
        WpStub::$userCaps[self::MODERATOR] = ['moderate_comments'];
        WpStub::$userCaps[self::ADMINISTRATOR] = ['moderate_comments', 'manage_options'];
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->errorLogBefore);
        unlink($this->errorLog);
        parent::tearDown();
    }

    /** What the plugin wrote to PHP's own error log. */
    protected function serverLog(): string
    {
        return (string)file_get_contents($this->errorLog);
    }

    /**
     * With the consent on, a comment whose text the gateway relayed.
     *
     * @return int The comment.
     */
    protected function relay(): int
    {
        $this->configure(['report_consent' => true]);
        $id = $this->restored('Komentarz przekazany do sprawdzenia.');
        self::counted('przekazane');
        $this->runReports();
        self::assertNotSame([], $this->plugin->reports->relayed(), 'the scenario: the text left the forum');
        WpStub::$requests = [];
        return $id;
    }

    /** The plugin in another process: the same database, nothing else in common. */
    protected function otherProcess(): Plugin
    {
        return new Plugin(new Platform(WpStub::$clock));
    }

    /**
     * Has another process do something while the gateway is asked, once: inside the next request
     * to a route, before it is answered.
     *
     * @param string   $path  The route.
     * @param callable $other What it does.
     */
    protected function during(string $path, callable $other): void
    {
        $done = false;
        add_filter('pre_http_request', static function ($answer, $args, $url) use ($path, $other, &$done) {
            if (!$done && substr($url, -strlen($path)) === $path) {
                $done = true;
                $other();
            }
            return $answer;
        }, 10, 3);
    }

    /**
     * Has another process do something right before a statement of the plugin reaches the
     * database, once.
     *
     * @param string   $statement `SELECT`, `INSERT`, `UPDATE` or `DELETE` and the option.
     * @param callable $other     What it does.
     */
    protected function before(string $statement, callable $other): void
    {
        $done = false;
        add_filter('query', static function ($query) use ($statement, $other, &$done) {
            if (!$done && $query === $statement) {
                $done = true;
                $other();
            }
            return $query;
        });
    }

    /**
     * Every text of a comment that left the forum in a report, in order.
     *
     * @return array<int,string>
     */
    protected static function textsSent(): array
    {
        return array_values(array_filter(array_column(self::sentTo(ReportSender::REPORT_PATH), 'tekst')));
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
