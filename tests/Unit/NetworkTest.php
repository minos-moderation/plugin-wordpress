<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Unit;

use Minos\WordPress\Consent;
use Minos\WordPress\Log;
use Minos\WordPress\Platform;
use Minos\WordPress\Plugin;
use Minos\WordPress\ReportSender;
use Minos\WordPress\Settings;
use Minos\WordPress\Uninstaller;
use WpStub;

/**
 * Shared rule R7 on a multisite network: `uninstall.php` and a network-wide deactivation run
 * once, for every site, and each site has a key of its own that only it can withdraw with.
 */
final class NetworkTest extends ReportTestCase
{
    /** The network's administrator; each site has another. */
    private const NETWORK_ADMIN = 'siec@example.invalid';

    protected function setUp(): void
    {
        parent::setUp();
        WpStub::$networkOptions['admin_email'] = self::NETWORK_ADMIN;
    }

    public function testDeletingThePluginWithdrawsInEverySiteAndCleansEverySite(): void
    {
        $this->sites([1 => 1, 2 => 1, 3 => 2]);
        self::withdrawn();
        self::withdrawn();
        self::withdrawn();

        Uninstaller::run($this->plugin->wp);

        self::assertSame([self::key(1), self::key(2), self::key(3)], self::keysOfTheWithdrawals(),
            'the files go from every network');
        self::assertSame([], WpStub::$mails);
        self::assertSame('', $this->serverLog());
        foreach ([1, 2, 3] as $site) {
            self::assertSame(['admin_email'], array_keys($this->optionsOf($site)), "site {$site}");
        }
        self::assertSame([1, []], [WpStub::$site, WpStub::$switched], 'back in the site it began in');
    }

    /** Shared rule R7: the runs of every site end before the first withdrawal is sent. */
    public function testNoSiteHasARunScheduledWhileARemovalAsksTheGateway(): void
    {
        $this->sites([1 => 1, 2 => 1]);
        $sites = [1, 2];
        foreach ($sites as $site) {
            switch_to_blog($site);
            $this->plugin->reportSender->ensureScheduled();
            restore_current_blog();
        }
        $scheduled = [];
        add_filter('pre_http_request', static function ($answer) use ($sites, &$scheduled) {
            foreach ($sites as $site) {
                switch_to_blog($site);
                $scheduled[] = wp_next_scheduled(ReportSender::HOOK);
                restore_current_blog();
            }
            return $answer;
        });
        self::withdrawn();
        self::withdrawn();

        Uninstaller::run($this->plugin->wp);

        self::assertSame([false, false, false, false], $scheduled);
    }

    public function testASiteWhoseWithdrawalIsNotConfirmedIsNamedToTheNetworksAdministrator(): void
    {
        $this->sites([1 => 1, 2 => 1, 3 => 1]);
        self::withdrawn();
        self::refusal(502, 'wycofanie_nieudane');
        self::withdrawn();

        Uninstaller::run($this->plugin->wp);

        self::assertCount(3, WpStub::$requests);
        self::assertCount(1, WpStub::$mails, 'one e-mail, not one a site');
        [$to, , $text] = WpStub::$mails[0];
        self::assertSame(self::NETWORK_ADMIN, $to);
        self::assertStringContainsString('https://site2.example/', $text);
        self::assertStringNotContainsString('https://site1.example/', $text);
        self::assertStringNotContainsString('https://site3.example/', $text);
        self::assertStringNotContainsString('wgb2b_', $text);
        self::assertStringContainsString('sites: 1', $this->serverLog());
        self::assertSame(['admin_email'], array_keys($this->optionsOf(2)));
    }

    /** A gateway that does not answer: the total is bounded, and every site is still cleaned. */
    public function testTheWithdrawalsTakeABoundedTotalTimeAndTheRestIsToldAndCleaned(): void
    {
        $this->sites([1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1]);
        $began = $this->now;
        add_filter('pre_http_request', function ($answer, $args) {
            $this->now += min(9, $args['timeout']);
            WpStub::networkFailure();
            return $answer;
        }, 10, 2);

        Uninstaller::run($this->plugin->wp);

        self::assertSame([10, 10, 10, 3], array_map(static function (array $request): int {
            return $request['args']['timeout'];
        }, WpStub::$requests), 'the last one gets what is left');
        self::assertSame(Consent::TOTAL_S, $this->now - $began);
        foreach ([1, 2, 3, 4, 5] as $site) {
            self::assertStringContainsString("https://site{$site}.example/", WpStub::$mails[0][2]);
            self::assertSame(['admin_email'], array_keys($this->optionsOf($site)), "site {$site}");
        }
    }

    /**
     * Shared rule R7 has no condition: the record of a relayed text may be lost with a restored
     * backup. The sites that have one, or the consent, are asked first.
     */
    public function testASiteWithoutTheConsentOrARecordWithdrawsTooAfterTheOthers(): void
    {
        $this->sites([1 => 1, 2 => 1, 3 => 1, 4 => 1]);
        $this->withoutRecord(1, false);
        $this->withoutRecord(3, true);
        self::withdrawn();
        self::withdrawn();
        self::withdrawn();
        self::withdrawn();

        Uninstaller::run($this->plugin->wp);

        self::assertSame([self::key(2), self::key(3), self::key(4), self::key(1)], self::keysOfTheWithdrawals());
        self::assertSame(array_fill(0, 4, ['wszystkie' => true]), self::sentTo(ReportSender::WITHDRAWAL_PATH));
        self::assertSame([], WpStub::$mails);
        self::assertSame('', $this->serverLog());
        self::assertSame(['admin_email'], array_keys($this->optionsOf(1)));
    }

    public function testASiteWithoutARecordIsNamedWhenItsWithdrawalIsNotConfirmed(): void
    {
        $this->sites([1 => 1, 2 => 1, 3 => 1]);
        $this->withoutRecord(1, false);
        $this->withoutRecord(3, false);
        unset(WpStub::$sites[3]['data']['options'][Settings::KEY_OPTION]);
        self::withdrawn();
        WpStub::networkFailure();

        Uninstaller::run($this->plugin->wp);

        self::assertSame([self::key(2), self::key(1)], self::keysOfTheWithdrawals());
        self::assertCount(1, WpStub::$mails);
        self::assertStringContainsString('https://site1.example/', WpStub::$mails[0][2]);
        self::assertStringNotContainsString('https://site2.example/', WpStub::$mails[0][2]);
        self::assertStringNotContainsString('https://site3.example/', WpStub::$mails[0][2], 'without a key nothing can be withdrawn');
        self::assertStringContainsString('sites: 1', $this->serverLog());
    }

    /** The sites without a record get only the time the others leave, and one total holds for all. */
    public function testTheSitesWithARecordGetTheTimeFirst(): void
    {
        $this->sites([1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1]);
        $this->withoutRecord(1, false);
        $this->withoutRecord(2, false);
        $began = $this->now;
        add_filter('pre_http_request', function ($answer, $args) {
            $this->now += min(9, $args['timeout']);
            WpStub::networkFailure();
            return $answer;
        }, 10, 2);

        Uninstaller::run($this->plugin->wp);

        self::assertSame([self::key(3), self::key(4), self::key(5), self::key(1)], self::keysOfTheWithdrawals());
        self::assertSame(3, end(WpStub::$requests)['args']['timeout']);
        self::assertSame(Consent::TOTAL_S, $this->now - $began);
        foreach ([1, 2, 3, 4, 5] as $site) {
            self::assertStringContainsString("https://site{$site}.example/", WpStub::$mails[0][2]);
            self::assertSame(['admin_email'], array_keys($this->optionsOf($site)), "site {$site}");
        }
    }

    /**
     * WordPress deletes a plugin that is still active in single sites: while site 2's gateway is
     * asked, a moderator in site 1, already confirmed, decides, and site 1's WP-Cron runs.
     */
    public function testADecisionInAnotherSiteDuringTheRemovalSendsNoText(): void
    {
        $this->sites([1 => 1, 2 => 1]);
        $id = $this->assessed('zablokowane', 'Komentarz przywrócony podczas usuwania wtyczki.');
        $waiting = null;
        add_filter('pre_http_request', function ($answer, $args, $url) use ($id, &$waiting) {
            if (WpStub::$site === 2 && $waiting === null && substr($url, -strlen(ReportSender::WITHDRAWAL_PATH)) === ReportSender::WITHDRAWAL_PATH) {
                switch_to_blog(1);
                wp_set_comment_status($id, 'approve');
                $waiting = $this->otherProcess()->reports->reports();
                $this->otherProcess()->reportSender->run();
                restore_current_blog();
            }
            return $answer;
        }, 10, 3);
        self::withdrawn();
        self::withdrawn();

        Uninstaller::run($this->plugin->wp);

        self::assertIsArray($waiting);
        self::assertCount(1, $waiting, 'the scenario: the decision was one to report');
        self::assertSame([''], array_column($waiting, 'text'));
        self::assertSame([], self::sentTo(ReportSender::REPORT_PATH));
        self::assertSame([self::key(1), self::key(2)], self::keysOfTheWithdrawals());
        self::assertSame([], WpStub::$mails);
        self::assertSame(['admin_email'], array_keys($this->optionsOf(1)));
    }

    /** The same promise as a deactivation's: every site stops before the first request. */
    public function testEverySiteStopsItsTextsBeforeTheFirstRequestOfARemoval(): void
    {
        $this->sites([1 => 1, 2 => 1, 3 => 2]);
        $leaving = [];
        $this->during(ReportSender::WITHDRAWAL_PATH, function () use (&$leaving): void {
            foreach ([1, 2, 3] as $site) {
                switch_to_blog($site);
                $leaving[$site] = $this->plugin->settings->leaving();
                restore_current_blog();
            }
        });

        Uninstaller::run($this->plugin->wp);

        self::assertSame([1 => true, 2 => true, 3 => true], $leaving);
    }

    /**
     * A site that cannot record that it is leaving keeps no other from it: the sites after it
     * stop their texts too, before the first request, and it still withdraws. Its log says so.
     *
     * @dataProvider waysToLeave
     */
    public function testASiteThatCannotStopItsTextsKeepsNoOtherFromStopping(bool $deleted): void
    {
        $this->sites([1 => 1, 2 => 1, 3 => 1]);
        add_filter('query', static function ($query) {
            if (WpStub::$site === 2 && $query === 'INSERT ' . Settings::LEAVING_OPTION) {
                throw new \RuntimeException('sekret w wyjątku');
            }
            return $query;
        });
        $leaving = $codes = [];
        $this->during(ReportSender::WITHDRAWAL_PATH, function () use (&$leaving, &$codes): void {
            foreach ([1, 2, 3] as $site) {
                switch_to_blog($site);
                $leaving[$site] = $this->plugin->settings->leaving();
                $codes[$site] = array_column($this->plugin->log->entries(), 'code');
                restore_current_blog();
            }
        });
        self::withdrawn();
        self::withdrawn();
        self::withdrawn();

        if ($deleted) {
            Uninstaller::run($this->plugin->wp);
        } else {
            call_user_func(WpStub::$lifecycle['deactivate'], true);
        }

        self::assertSame([1 => true, 2 => false, 3 => true], $leaving);
        self::assertSame([1 => [], 2 => [Log::failureCode(Log::STEP_WITHDRAWAL)], 3 => []], $codes);
        self::assertSame([self::key(1), self::key(2), self::key(3)], self::keysOfTheWithdrawals());
        self::assertSame([], WpStub::$mails, 'every withdrawal was confirmed');
    }

    /** @return array<string,array{0:bool}> Whether the plugin is deleted, or deactivated for the network. */
    public static function waysToLeave(): array
    {
        return ['deleted' => [true], 'deactivated for the network' => [false]];
    }

    /** The list of the sites breaks off: those read are still asked, and the rest is told once. */
    public function testSitesThatCannotBeReadAreToldOnceAndStopNoOther(): void
    {
        $this->sites([1 => 1, 2 => 1]);
        $this->withoutRecord(1, false);
        self::withdrawn();
        self::withdrawn();
        $wp = new class (WpStub::$clock) extends Platform {
            public function eachSite(string $scope, callable $step): void
            {
                parent::eachSite($scope, $step);
                throw new \RuntimeException('sekret w wyjątku');
            }
        };

        (new Plugin($wp))->consent->beforeUninstall();

        self::assertSame([self::key(2), self::key(1)], self::keysOfTheWithdrawals());
        self::assertCount(1, WpStub::$mails);
        self::assertSame(1, substr_count(WpStub::$mails[0][2], 'pozostałe witryny'));
        self::assertStringNotContainsString('sekret', $this->serverLog() . WpStub::$mails[0][2]);
        self::assertStringContainsString('sites: 1', $this->serverLog());
    }

    /** The same for the whole removal, whose first pass stops the runs. */
    public function testARemovalWhoseListOfSitesBreaksOffStillWithdrawsAndTells(): void
    {
        $this->sites([1 => 1, 2 => 1]);
        self::withdrawn();
        self::withdrawn();
        $wp = new class (WpStub::$clock) extends Platform {
            public function eachSite(string $scope, callable $step): void
            {
                parent::eachSite($scope, $step);
                throw new \RuntimeException('sekret w wyjątku');
            }
        };

        try {
            Uninstaller::run($wp);
        } catch (\RuntimeException $e) {
            // The last pass, which deletes: WordPress keeps the plugin, to be deleted again.
        }

        self::assertSame([self::key(1), self::key(2)], self::keysOfTheWithdrawals());
        self::assertCount(1, WpStub::$mails);
        self::assertStringNotContainsString('sekret', $this->serverLog() . WpStub::$mails[0][2]);
    }

    /** Shared rule F6: a site whose runs cannot be stopped keeps no other from stopping. */
    public function testASiteWhoseRunsCannotBeStoppedStopsNoOther(): void
    {
        $this->sites([1 => 1, 2 => 1]);
        switch_to_blog(2);
        $this->plugin->reportSender->ensureScheduled();
        restore_current_blog();
        $scheduled = [];
        add_filter('pre_http_request', static function ($answer) use (&$scheduled) {
            switch_to_blog(2);
            $scheduled[] = wp_next_scheduled(ReportSender::HOOK);
            restore_current_blog();
            return $answer;
        });
        self::withdrawn();
        self::withdrawn();
        $wp = new class (WpStub::$clock) extends Platform {
            public function unscheduleAll(string $hook): void
            {
                if (WpStub::$site === 1 && WpStub::$requests === []) {
                    throw new \RuntimeException('sekret w wyjątku');
                }
                parent::unscheduleAll($hook);
            }
        };

        Uninstaller::run($wp);

        self::assertSame([false, false], $scheduled);
        self::assertStringContainsString('were not stopped', $this->serverLog());
        self::assertStringNotContainsString('sekret', $this->serverLog());
    }

    /** Shared rule F6: a site whose tables fail stops no other, and is named. */
    public function testASiteThatFailsStopsNoOther(): void
    {
        $this->sites([1 => 1, 2 => 1, 3 => 1]);
        add_filter('query', static function ($query) {
            if (WpStub::$site === 2) {
                throw new \RuntimeException('sekret w wyjątku');
            }
            return $query;
        });
        self::withdrawn();
        self::withdrawn();

        Uninstaller::run($this->plugin->wp);

        self::assertSame([self::key(1), self::key(3)], self::keysOfTheWithdrawals());
        self::assertStringContainsString('https://site2.example/', WpStub::$mails[0][2]);
        self::assertSame(['admin_email'], array_keys($this->optionsOf(3)));
        self::assertStringContainsString('data of https://site2.example/', $this->serverLog());
        self::assertStringNotContainsString('sekret', $this->serverLog() . WpStub::$mails[0][2]);
    }

    public function testDeactivatingForTheNetworkWithdrawsInItsSitesOnly(): void
    {
        $this->sites([1 => 1, 2 => 1, 3 => 2]);
        self::withdrawn();
        WpStub::networkFailure();

        call_user_func(WpStub::$lifecycle['deactivate'], true);

        self::assertSame([self::key(1), self::key(2)], self::keysOfTheWithdrawals());
        self::assertSame(self::NETWORK_ADMIN, WpStub::$mails[0][0]);
        self::assertStringContainsString('https://site2.example/', WpStub::$mails[0][2]);
        self::assertStringNotContainsString('https://site1.example/', WpStub::$mails[0][2]);
        self::assertContains(Log::WITHDRAWAL_UNCONFIRMED, array_column($this->optionsOf(2)[Log::OPTION], 'code'));
        self::assertArrayNotHasKey(Log::OPTION, $this->optionsOf(1));
        self::assertArrayNotHasKey(Settings::LEAVING_OPTION, $this->optionsOf(3), 'another network keeps the plugin');
        self::assertArrayHasKey(Settings::KEY_OPTION, $this->optionsOf(2), 'a deactivation deletes nothing');

        // Kept in site 2, and sent once the plugin is active again there.
        call_user_func(WpStub::$lifecycle['activate'], true);
        self::assertArrayNotHasKey(Settings::LEAVING_OPTION, $this->optionsOf(1));
        WpStub::enter(2);
        self::assertFalse($this->plugin->settings->leaving());
        self::assertCount(1, $this->open());
        $this->now += 60;
        self::withdrawn();
        $this->runReports();
        self::assertSame([], $this->open());
        self::assertSame(self::key(2), end(WpStub::$requests)['args']['headers']['X-Gateway-Key']);
    }

    /** No site may send a text while the others' withdrawals are waited for. */
    public function testEverySiteStopsItsTextsBeforeTheFirstRequest(): void
    {
        $this->sites([1 => 1, 2 => 1]);
        $leaving = [];
        $this->during(ReportSender::WITHDRAWAL_PATH, function () use (&$leaving): void {
            foreach ([1, 2] as $site) {
                switch_to_blog($site);
                $leaving[$site] = [$this->plugin->settings->leaving(), self::events(ReportSender::HOOK)];
                restore_current_blog();
            }
        });

        call_user_func(WpStub::$lifecycle['deactivate'], true);

        self::assertSame([1 => [true, []], 2 => [true, []]], $leaving);
    }

    /** Deactivated in one site, by its own administrator. */
    public function testDeactivatingInOneSiteLeavesTheOthersAlone(): void
    {
        $this->sites([1 => 1, 2 => 1]);
        WpStub::networkFailure();

        call_user_func(WpStub::$lifecycle['deactivate'], false);

        self::assertSame([self::key(1)], self::keysOfTheWithdrawals());
        self::assertSame('admin1@example.invalid', WpStub::$mails[0][0]);
        self::assertArrayNotHasKey(Settings::LEAVING_OPTION, $this->optionsOf(2));
    }

    /**
     * A network where every site relayed a text under its own key, in site 1.
     *
     * @param array<int,int> $networks Site id → its network's id.
     */
    private function sites(array $networks): void
    {
        WpStub::network($networks);
        foreach (array_keys($networks) as $site) {
            WpStub::enter($site);
            $this->configure(['report_consent' => true]);
            WpStub::$options[Settings::KEY_OPTION] = self::key($site);
            WpStub::$options['admin_email'] = "admin{$site}@example.invalid";
            $this->plugin->reports->markRelayed(Settings::fingerprintOf(self::key($site)), 'minos_moderation_report_1_0_1');
            do_action('init');
            self::assertCount(1, $this->plugin->reports->relayed(), 'the scenario');
        }
        WpStub::enter(1);
        WpStub::$requests = [];
    }

    /** A site of {@see sites} as a backup from before its first relayed text leaves it. */
    private function withoutRecord(int $site, bool $consent): void
    {
        switch_to_blog($site);
        WpStub::$options = ['admin_email' => 'x@example.invalid', Settings::KEY_OPTION => self::key($site),
            Settings::OPTION => ['report_consent' => $consent] + Settings::defaults()];
        self::assertSame([], $this->plugin->reports->relayed(), 'the scenario');
        restore_current_blog();
    }

    private static function key(int $site): string
    {
        return 'wgb2b_testowy_klucz_witryny_' . $site;
    }

    /**
     * What a site stores.
     *
     * @return array<string,mixed> Its options.
     */
    private function optionsOf(int $site): array
    {
        switch_to_blog($site);
        $options = WpStub::$options;
        restore_current_blog();
        return $options;
    }

    /**
     * The key each withdrawal of everything went under, in order.
     *
     * @return array<int,string>
     */
    private static function keysOfTheWithdrawals(): array
    {
        self::assertSame(count(WpStub::$requests), count(self::sentTo(ReportSender::WITHDRAWAL_PATH)));
        return array_map(static function (array $request): string {
            return $request['args']['headers']['X-Gateway-Key'];
        }, WpStub::$requests);
    }
}
