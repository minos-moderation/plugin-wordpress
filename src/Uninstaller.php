<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * Removes everything the plugin stored, in every site of the installation, when it is deleted
 * (`uninstall.php`), after each took back the consent to hand texts to human review while its
 * key is still there (shared rule R7, {@see Consent::beforeUninstall}): all within
 * {@see Consent::TOTAL_S} seconds, and the removal goes on whatever the answers.
 *
 * The comments stay as they are: a comment published in its masked form stays masked (its
 * original goes with the plugin's meta), and a comment still waiting stays held for manual
 * moderation.
 */
final class Uninstaller
{
    /** Every option the plugin writes. */
    public const OPTIONS = [
        Settings::OPTION, Settings::KEY_OPTION, Settings::SECRET_OPTION, Log::OPTION,
        Log::CONFIG_ERROR_OPTION, Log::PAUSE_OPTION, Log::REPORTING_OPTION, Log::REJECTED_OPTION,
        Upgrade::OPTION,
        Settings::LEAVING_OPTION,
    ];

    /**
     * Withdraws the consent in every site, and only then deletes: a removal the server cuts off
     * for taking too long has told about the withdrawals already, and goes on where it stopped
     * when the administrator deletes the plugin again.
     *
     * @param Platform $wp The WordPress adapter.
     * @return void
     */
    public static function run(Platform $wp): void
    {
        // The runs first (shared rule R7): WordPress deletes a plugin that is still active in
        // single sites of a network, where WP-Cron goes on.
        try {
            $wp->eachSite(Platform::EVERY_SITE, static function () use ($wp): void {
                try {
                    self::stopCron($wp);
                } catch (\Throwable $e) {
                    $wp->serverLog('Minos: the scheduled runs of ' . $wp->siteUrl() . ' were not stopped.');
                }
            });
        } catch (\Throwable $e) {
            // The list of the sites broke off: the withdrawals and the e-mail still have to go.
            $wp->serverLog('Minos: the scheduled runs of some sites were not stopped.');
        }
        (new Plugin($wp))->consent->beforeUninstall();
        $wp->eachSite(Platform::EVERY_SITE, static function () use ($wp): void {
            try {
                self::removeSite($wp);
            } catch (\Throwable $e) {
                // One site stops no other. The address of its site is all the log may hold.
                $wp->serverLog('Minos: the data of ' . $wp->siteUrl() . ' was not removed.');
            }
        });
    }

    /**
     * Deletes the options, the comment meta and the scheduled events of the current site.
     *
     * @param Platform $wp The WordPress adapter.
     * @return void
     */
    private static function removeSite(Platform $wp): void
    {
        foreach (self::OPTIONS as $option) {
            $wp->deleteOption($option);
        }
        foreach (ReportQueue::PREFIXES as $prefix) {
            foreach (array_keys($wp->storedOptions($prefix)) as $option) {
                $wp->deleteOption($option);
            }
        }
        foreach (Meta::ALL as $key) {
            $wp->deleteMetaEverywhere($key);
        }
        self::stopCron($wp);
    }

    /**
     * Ends the scheduled events of the current site.
     *
     * @param Platform $wp The WordPress adapter.
     * @return void
     */
    private static function stopCron(Platform $wp): void
    {
        foreach (Plugin::cronHooks() as $hook) {
            $wp->unscheduleAll($hook);
        }
    }
}
