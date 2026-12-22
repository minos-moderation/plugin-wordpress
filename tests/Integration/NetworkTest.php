<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Integration;

use Minos\WordPress\Platform;
use Minos\WordPress\ReportQueue;
use Minos\WordPress\ReportSender;
use Minos\WordPress\Settings;

/**
 * Shared rule R7 on a real multisite network: each site withdraws under its own key, and each
 * is cleaned. WordPress's test library installs a network when `WP_MULTISITE=1` is set
 * (`docs/development.md`); without it these tests are skipped. The gateway's answers are made
 * here: the mock knows one key, and these sites have one each.
 */
final class NetworkTest extends IntegrationTestCase
{
    /** @var array<int,array{0:string,1:string}> Withdrawals sent: the key, the body. */
    private $withdrawn = [];

    /** @var array<string,int> Key → the status of its answer; `200` for any other. */
    private $answers = [];

    public function set_up()
    {
        parent::set_up();
        if (!is_multisite()) {
            self::markTestSkipped('run with WP_MULTISITE=1');
        }
        add_filter('pre_http_request', function ($answer, $args, $url) {
            if (substr((string)$url, -strlen(ReportSender::WITHDRAWAL_PATH)) !== ReportSender::WITHDRAWAL_PATH) {
                return $answer;
            }
            $key = $args['headers']['X-Gateway-Key'];
            $this->withdrawn[] = [$key, $args['body']];
            $status = $this->answers[$key] ?? 200;
            return ['headers' => [], 'cookies' => [], 'filename' => null, 'response' => ['code' => $status, 'message' => ''],
                'body' => (string)json_encode($status === 200 ? ['wycofano' => true] : ['blad' => ['kod' => 'wycofanie_nieudane']])];
        }, 10, 3);
    }

    public function testDeletingThePluginWithdrawsInEverySiteAndCleansEverySite(): void
    {
        $sites = $this->sites();
        $this->answers[self::key($sites[1])] = 502;

        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'minos-moderation/minos-moderation.php');
        }
        $log = (string)tempnam(sys_get_temp_dir(), 'minos-log');
        $before = (string)ini_set('error_log', $log);
        include dirname(__DIR__, 2) . '/uninstall.php';
        ini_set('error_log', $before);

        self::assertSame(array_map([self::class, 'key'], $sites), array_column($this->withdrawn, 0));
        self::assertSame(['{"wszystkie":true}'], array_values(array_unique(array_column($this->withdrawn, 1))));
        foreach ($sites as $site) {
            self::assertSame([], self::optionsOf($site), "site {$site}");
        }
        self::assertSame($sites[0], get_current_blog_id());
        $mails = array_values(array_filter(self::mails(), static function (array $mail): bool {
            return $mail[1] === 'Minos: nie potwierdzono wycofania zgody';
        }));
        self::assertCount(1, $mails);
        self::assertSame(get_site_option('admin_email'), $mails[0][0]);
        self::assertStringContainsString(get_home_url($sites[1], '/'), $mails[0][2]);
        self::assertStringNotContainsString(get_home_url($sites[2], '/'), $mails[0][2]);
        self::assertStringContainsString('sites: 1', (string)file_get_contents($log));
        unlink($log);
    }

    public function testDeactivatingForTheNetworkWithdrawsInEverySiteAndKeepsWhatIsNotConfirmed(): void
    {
        $sites = $this->sites();
        $this->answers[self::key($sites[1])] = 502;
        $file = plugin_basename(dirname(__DIR__, 2) . '/minos-moderation.php');

        do_action('deactivate_' . $file, true);

        self::assertCount(3, $this->withdrawn);
        foreach ($sites as $i => $site) {
            switch_to_blog($site);
            self::assertSame([], self::events(ReportSender::HOOK), "site {$site}");
            self::assertTrue((new Settings(new Platform()))->leaving(), "site {$site}");
            self::assertCount($i === 1 ? 1 : 0, (new ReportQueue(new Platform()))->relayed(), "site {$site}");
            restore_current_blog();
        }

        do_action('activate_' . $file, true);
        switch_to_blog($sites[1]);
        self::assertFalse((new Settings(new Platform()))->leaving());
        restore_current_blog();
    }

    /**
     * Three sites, each with a key and a text that left under it.
     *
     * @return array<int,int> Their ids; the first is the current one.
     */
    private function sites(): array
    {
        $sites = [get_current_blog_id(), self::factory()->blog->create(), self::factory()->blog->create()];
        foreach ($sites as $site) {
            switch_to_blog($site);
            $this->configure(['report_consent' => true]);
            update_option(Settings::KEY_OPTION, self::key($site));
            (new ReportQueue(new Platform()))->markRelayed(Settings::fingerprintOf(self::key($site)), 'minos_moderation_report_1_0_1');
            wp_schedule_event(time(), 'hourly', ReportSender::HOOK);
            restore_current_blog();
        }
        return $sites;
    }

    private static function key(int $site): string
    {
        return 'wgb2b_integracja_witryna_' . $site;
    }

    /**
     * The plugin's options in a site, read past every cache.
     *
     * @return array<int,string> Their names.
     */
    private static function optionsOf(int $site): array
    {
        global $wpdb;
        switch_to_blog($site);
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like('minos_moderation') . '%'));
        restore_current_blog();
        return $names;
    }
}
