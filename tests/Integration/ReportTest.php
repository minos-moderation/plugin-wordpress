<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Integration;

use Minos\WordPress\Admin\ReportsScreen;
use Minos\WordPress\Consent;
use Minos\WordPress\Log;
use Minos\WordPress\Meta;
use Minos\WordPress\Platform;
use Minos\WordPress\Plugin;
use Minos\WordPress\ReportQueue;
use Minos\WordPress\ReportSender;
use Minos\WordPress\Settings;

/**
 * Shared rules R1-R7 on a real WordPress, against the mock gateway: what WordPress's own
 * functions do to a comment and which hooks they fire, the queue as options in the real
 * database, and the settings saved through `update_option`.
 */
final class ReportTest extends IntegrationTestCase
{
    /** @var int A moderator (an editor). */
    private $moderator = 0;

    /** @var array<int,array{0:string,1:array<string,mixed>}> Requests to the report routes: path, body. */
    private $reported = [];

    public function set_up()
    {
        parent::set_up();
        $this->moderator = self::factory()->user->create(['role' => 'editor']);
        add_action('http_api_debug', function ($response, $context, $class, $args, $url): void {
            $path = (string)parse_url((string)$url, PHP_URL_PATH);
            if (in_array($path, [ReportSender::REPORT_PATH, ReportSender::WITHDRAWAL_PATH], true)) {
                $this->reported[] = [$path, json_decode((string)$args['body'], true)];
            }
        }, 10, 5);
    }

    public function testRestoringABlockedCommentReachesTheReviewAndTheConsentSwitchedOffEmptiesIt(): void
    {
        $this->startGateway(['report_consent' => true]);
        $id = $this->assessed('zablokowane', "Komentarz z ukośnikiem \\ i 'cudzysłowem'.");

        self::assertTrue(wp_set_comment_status($id, 'approve'));
        do_action(ReportSender::HOOK);

        self::assertSame([ReportSender::REPORT_PATH], array_column($this->reported, 0));
        $body = $this->reported[0][1];
        self::assertSame(['wp:' . $id, 'zablokowane', 'bezpieczne', 'forum_adult', true],
            [$body['id'], $body['zwrocona']['kwalifikacja'], $body['poprawna']['kwalifikacja'], $body['profil'], $body['zgoda']]);
        self::assertSame($this->sent[0]['elementy'][0]['tekst'], $body['tekst'], 'the text that was assessed');
        self::assertSame(['wp:' . $id => $body['tekst']], $this->review());
        self::assertSame([], self::optionsLike(ReportQueue::REPORT_PREFIX));

        update_option(Settings::OPTION, ['report_consent' => false] + get_option(Settings::OPTION));
        do_action(ReportSender::HOOK);

        self::assertSame([ReportSender::WITHDRAWAL_PATH, ['wszystkie' => true]], $this->reported[1]);
        self::assertSame([], $this->review());
        self::assertSame([], self::optionsLike(ReportQueue::RELAYED_PREFIX));
        self::assertNull(self::stored($id, Meta::RELAYED));
    }

    public function testWithoutTheConsentNoTextIsStoredOrSent(): void
    {
        $this->startGateway();
        $id = $this->assessed('zablokowane', 'Komentarz, który zostaje na stronie.');
        wp_set_comment_status($id, 'approve');
        $rows = self::optionsLike(ReportQueue::REPORT_PREFIX);
        self::assertCount(1, $rows);
        self::assertStringNotContainsString('zostaje na stronie', implode('', $rows));

        do_action(ReportSender::HOOK);

        self::assertArrayNotHasKey('tekst', $this->reported[0][1]);
        self::assertSame([], $this->review());
    }

    /**
     * @return array<string,array{0:callable}> How a moderator takes a comment away.
     */
    public static function hidings(): array
    {
        return [
            'unapproved'          => [static function (int $id): void {
                wp_set_comment_status($id, 'hold');
            }],
            'spammed'             => [static function (int $id): void {
                wp_spam_comment($id);
            }],
            'trashed'             => [static function (int $id): void {
                wp_trash_comment($id);
            }],
            'deleted for good'    => [static function (int $id): void {
                wp_delete_comment($id, true);
            }],
            'on the edit screen'  => [static function (int $id): void {
                wp_update_comment(['comment_ID' => $id, 'comment_approved' => 'trash']);
            }],
        ];
    }

    /**
     * @dataProvider hidings
     */
    public function testEveryWayToHideACommentIsOneReport(callable $hide): void
    {
        $this->startGateway();
        $id = $this->assessed('bezpieczne', 'Komentarz przepuszczony przez bramę.');
        self::assertSame('1', self::row($id)['comment_approved']);

        $hide($id);

        self::assertCount(1, self::optionsLike(ReportQueue::REPORT_PREFIX));
        // It goes on to the end of its life: still one decision.
        if (get_comment($id) !== null) {
            wp_trash_comment($id);
            wp_delete_comment($id, true);
        }
        self::assertCount(1, self::optionsLike(ReportQueue::REPORT_PREFIX));
        do_action(ReportSender::HOOK);
        self::assertSame(['wp:' . $id], array_column(array_column($this->reported, 1), 'id'));
    }

    public function testUndoingATrashReportsNothingAndDeletingThePostNeither(): void
    {
        $this->startGateway(['blocked_mode' => Settings::BLOCKED_SPAM]);
        $spam = $this->assessed('zablokowane', 'Komentarz oznaczony przez wtyczkę jako spam.');
        self::assertSame('spam', self::row($spam)['comment_approved']);
        wp_unspam_comment($spam);
        self::assertSame('0', self::row($spam)['comment_approved']);
        self::assertSame([], self::optionsLike(ReportQueue::REPORT_PREFIX), 'back in the queue: not decided yet');

        $this->assessed('bezpieczne', 'Komentarz, który zniknie z wpisem.');
        wp_delete_post($this->postId, true);
        self::assertSame([], self::optionsLike(ReportQueue::REPORT_PREFIX));
    }

    public function testThePostsAuthorIsNoModerator(): void
    {
        $this->startGateway();
        $id = $this->assessed('bezpieczne', 'Komentarz pod wpisem autora.');
        wp_set_current_user($this->authorId);
        self::assertTrue(current_user_can('edit_comment', $id), 'the author may hide it');

        wp_trash_comment($id);

        self::assertSame([], self::optionsLike(ReportQueue::REPORT_PREFIX));
    }

    /** Shared rule R3: another request switched the consent off in the database. */
    public function testTheConsentIsReadFromTheDatabaseWhenTheReportGoes(): void
    {
        global $wpdb;
        $this->startGateway(['report_consent' => true]);
        $id = $this->assessed('zablokowane', 'Komentarz, dla którego cofnięto zgodę.');
        wp_set_comment_status($id, 'approve');
        self::assertTrue(get_option(Settings::OPTION)['report_consent']);
        $wpdb->update($wpdb->options,
            ['option_value' => serialize(['report_consent' => false] + get_option(Settings::OPTION))],
            ['option_name' => Settings::OPTION]);
        self::assertTrue(get_option(Settings::OPTION)['report_consent'], 'the scenario: WordPress still answers from its cache');

        do_action(ReportSender::HOOK);

        self::assertArrayNotHasKey('tekst', $this->reported[0][1]);
        self::assertSame([], $this->review());
    }

    /**
     * What the queue rests on, in the real database: of two writers one creates a row, one
     * changes it, and none brings back a row that is gone.
     */
    public function testARowIsWrittenOnlyAsItWasRead(): void
    {
        $wp = new Platform();
        $name = ReportQueue::REPORT_PREFIX . '1_0_1';
        $first = ['rev' => 'a1', 'text' => "Zażółć 'gęślą' \\ jaźń %s 😀"];
        self::assertTrue($wp->insertOption($name, $first));
        self::assertFalse($wp->insertOption($name, ['rev' => 'b2']), 'there is one');
        self::assertSame($first, $wp->storedOption($name));
        self::assertSame([$name => $first], $wp->storedOptions(ReportQueue::REPORT_PREFIX));

        self::assertSame($first, get_option($name), 'WordPress has a copy of it');
        self::assertTrue($wp->swapOption($name, $first, ['rev' => 'c3', 'text' => '']));
        self::assertSame('', get_option($name)['text'], 'the copy went');
        self::assertFalse($wp->swapOption($name, $first, ['rev' => 'd4']), 'read before the change');
        self::assertFalse($wp->deleteOptionIf($name, $first));
        self::assertSame(['rev' => 'c3', 'text' => ''], $wp->storedOption($name));
        self::assertTrue($wp->deleteOptionIf($name, ['rev' => 'c3', 'text' => '']));
        self::assertFalse($wp->swapOption($name, ['rev' => 'c3', 'text' => ''], ['rev' => 'e5']));
        self::assertNull($wp->storedOption($name));
    }

    /**
     * The next run and a deactivation inside the first run's request: one report a decision,
     * and no text once it was withdrawn.
     */
    public function testWhatHappensDuringARunCounts(): void
    {
        $this->startGateway(['report_consent' => true]);
        $first = $this->assessed('zablokowane', 'Pierwszy komentarz testowy.');
        $second = $this->assessed('zablokowane', 'Drugi komentarz testowy.');
        $third = $this->assessed('zablokowane', 'Trzeci komentarz testowy.');
        foreach ([$first, $second] as $id) {
            wp_set_comment_status($id, 'approve');
        }
        $request = 0;
        add_filter('pre_http_request', function ($answer, $args, $url) use (&$request, $third) {
            if (substr((string)$url, -strlen(ReportSender::REPORT_PATH)) === ReportSender::REPORT_PATH && ++$request === 1) {
                (new Plugin(new Platform()))->reportSender->run();
                wp_set_comment_status($third, 'approve');
                do_action('deactivate_' . plugin_basename(dirname(__DIR__, 2) . '/minos-moderation.php'), false);
            }
            return $answer;
        }, 10, 3);

        do_action(ReportSender::HOOK);

        $sent = array_column(array_filter($this->reported, static function (array $entry): bool {
            return $entry[0] === ReportSender::REPORT_PATH;
        }), 1);
        $ids = array_column($sent, 'id');
        sort($ids);
        self::assertSame(['wp:' . $first, 'wp:' . $second], $ids, 'each once, and the third waits');
        self::assertSame([], $this->review(), 'also the text that was on its way during the deactivation');
        self::assertSame([], self::optionsLike(ReportQueue::RELAYED_PREFIX));
        $waiting = self::optionsLike(ReportQueue::REPORT_PREFIX);
        self::assertCount(1, $waiting);
        self::assertStringNotContainsString('Trzeci', implode('', $waiting));
        self::assertSame([], self::events(ReportSender::HOOK));
    }

    /** Shared rule R6: a restored backup, an import. */
    public function testAConsentOffInTheDatabaseOnlyIsWithdrawn(): void
    {
        global $wpdb;
        $this->startGateway(['report_consent' => true]);
        $id = $this->assessed('zablokowane', 'Komentarz przekazany do sprawdzenia.');
        wp_set_comment_status($id, 'approve');
        do_action(ReportSender::HOOK);
        self::assertCount(1, $this->review());
        $wpdb->update($wpdb->options,
            ['option_value' => serialize(['report_consent' => false] + get_option(Settings::OPTION))],
            ['option_name' => Settings::OPTION]);

        do_action(ReportSender::HOOK);

        self::assertSame([], $this->review());
    }

    public function testTheQueueIsNeverAutoloadedAndTheRunIsScheduled(): void
    {
        global $wpdb;
        $this->startGateway(['report_consent' => true]);
        $id = $this->assessed('zablokowane', 'Komentarz testowy.');
        wp_set_comment_status($id, 'approve');
        update_option(Settings::OPTION, ['report_consent' => false] + get_option(Settings::OPTION));

        $names = array_merge(array_keys(self::optionsLike(ReportQueue::REPORT_PREFIX)),
            array_keys(self::optionsLike(ReportQueue::WITHDRAWAL_PREFIX)));
        self::assertCount(2, $names);
        foreach ($names as $name) {
            // `no` before WordPress 6.6, `off` since.
            self::assertContains($wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name)),
                ['no', 'off'], $name);
        }
        self::assertNotSame([], self::events(ReportSender::HOOK));
    }

    public function testTheRowActionWithdrawsOneCommentsText(): void
    {
        require_once ABSPATH . 'wp-admin/includes/template.php';
        $this->startGateway(['report_consent' => true]);
        $first = $this->assessed('zablokowane', 'Pierwszy komentarz testowy.');
        $second = $this->assessed('zablokowane', 'Drugi komentarz testowy.');
        wp_set_comment_status($first, 'approve');
        wp_set_comment_status($second, 'approve');
        do_action(ReportSender::HOOK);
        self::assertCount(2, $this->review());
        $screen = self::screen();
        $link = $screen->addAction([], get_comment($first))[ReportsScreen::ACTION] ?? '';
        self::assertSame(1, preg_match('/href="([^"]+)"/', $link, $match));
        parse_str((string)parse_url(html_entity_decode($match[1]), PHP_URL_QUERY), $query);

        add_filter('wp_redirect', static function ($location): void {
            throw new \RuntimeException($location);
        });
        $_GET = $_REQUEST = $query;
        try {
            $screen->handleAction();
            self::fail('no redirect');
        } catch (\RuntimeException $e) {
            self::assertSame(admin_url('edit-comments.php'), $e->getMessage());
        } finally {
            $_GET = $_REQUEST = [];
        }
        do_action(ReportSender::HOOK);

        self::assertSame(['wp:' . $second], array_keys($this->review()));
    }

    /** Another process deletes the comment: what this one read before does not make it a mark. */
    public function testACommentDeletedByAnotherProcessGetsNoMark(): void
    {
        global $wpdb;
        $this->startGateway(['report_consent' => true]);
        foreach (['before the run' => false, 'during a refused request' => true] as $when => $during) {
            wp_set_current_user(0);
            $id = $this->assessed('zablokowane', 'Komentarz testowy, który zniknie: ' . $when . '.');
            wp_set_comment_status($id, 'approve');
            $delete = static function () use ($wpdb, $id): void {
                $wpdb->delete($wpdb->commentmeta, ['comment_id' => $id]);
                $wpdb->delete($wpdb->comments, ['comment_ID' => $id]);
            };
            if ($during) {
                do_action(ReportSender::HOOK);
                self::assertNotNull(self::stored($id, Meta::RELAYED), 'the scenario: an earlier handover');
                wp_set_comment_status($id, 'hold');
                wp_set_comment_status($id, 'approve');
            }
            self::assertNotNull(get_comment($id));
            self::assertNotSame('', get_comment_meta($id, Meta::STATUS, true), 'the scenario: read by this process');
            $asked = 0;
            $refuse = static function ($answer, $args, $url) use ($delete, $during, &$asked) {
                if (parse_url($url, PHP_URL_PATH) !== ReportSender::REPORT_PATH) {
                    return $answer;
                }
                $asked++;
                if ($during) {
                    $delete();
                }
                return ['headers' => [], 'cookies' => [], 'filename' => null, 'response' => ['code' => $during ? 403 : 200, 'message' => ''],
                    'body' => $during ? '{"blad":{"kod":"profil_niedozwolony","komunikat":"odmowa"}}' : '{"zliczone":true,"przekazanie":"przekazane"}'];
            };
            if (!$during) {
                $delete();
            }
            add_filter('pre_http_request', $refuse, 10, 3);
            do_action(ReportSender::HOOK);
            remove_filter('pre_http_request', $refuse, 10);

            self::assertSame(1, $asked, $when);
            self::assertNull(self::stored($id, Meta::RELAYED), $when);
        }
    }

    /** Shared rule R7: `uninstall.php` empties the review while the key is there. */
    public function testUninstallWithdrawsEverythingFirstAndTellsWhenItCouldNot(): void
    {
        $this->startGateway(['report_consent' => true]);
        $id = $this->assessed('zablokowane', 'Komentarz przekazany przed usunięciem wtyczki.');
        wp_set_comment_status($id, 'approve');
        do_action(ReportSender::HOOK);
        self::assertCount(1, $this->review());
        $settings = get_option(Settings::OPTION);
        $relayed = self::optionsLike(ReportQueue::RELAYED_PREFIX);

        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'minos-moderation/minos-moderation.php');
        }
        include dirname(__DIR__, 2) . '/uninstall.php';

        self::assertSame([], $this->review());
        self::assertSame([], self::optionsLike('minos_moderation'));
        self::assertNotContains('Minos: nie potwierdzono wycofania zgody', array_column(self::mails(), 1));

        // The same with a gateway that does not answer.
        update_option(Settings::KEY_OPTION, self::KEY);
        update_option(Settings::OPTION, ['gateway_url' => 'http://127.0.0.1:9'] + $settings);
        foreach ($relayed as $name => $value) {
            update_option($name, unserialize($value));
        }
        $log = (string)tempnam(sys_get_temp_dir(), 'minos-log');
        $before = (string)ini_set('error_log', $log);
        include dirname(__DIR__, 2) . '/uninstall.php';
        ini_set('error_log', $before);

        self::assertStringContainsString('did not confirm the withdrawal', (string)file_get_contents($log));
        unlink($log);
        self::assertSame([], self::optionsLike('minos_moderation'));
        self::assertContains('Minos: nie potwierdzono wycofania zgody', array_column(self::mails(), 1));
    }

    /**
     * A comment with a verdict, and the moderator signed in after it.
     */
    private function assessed(string $qualification, string $text): int
    {
        wp_set_current_user(0);
        $id = $this->post(wp_slash($text));
        self::assertSame(200, $this->serveSigned(self::verdict($id, $qualification)));
        self::assertSame($qualification, self::stored($id, Meta::STATUS));
        wp_set_current_user($this->moderator);
        return $id;
    }

    /**
     * What the mock's stand-in for the review holds.
     *
     * @return array<string,string> Item id → text.
     */
    private function review(): array
    {
        $file = $this->dir . '/mock/relayed.json';
        return is_file($file) ? (array)json_decode((string)file_get_contents($file), true) : [];
    }

    /**
     * Options by the start of their names, read past every cache.
     *
     * @return array<string,string> Name → stored value.
     */
    private static function optionsLike(string $prefix): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like($prefix) . '%'), ARRAY_A);
        return array_column($rows, 'option_value', 'option_name');
    }

    /** The admin's part, which the plugin hooks only in wp-admin. */
    private static function screen(): ReportsScreen
    {
        $wp = new Platform();
        $settings = new Settings($wp);
        $log = new Log($wp);
        $queue = new ReportQueue($wp);
        return new ReportsScreen($wp, $settings, $queue,
            new Consent($wp, $settings, $queue, new ReportSender($wp, $settings, $queue, $log), $log), $log);
    }
}
