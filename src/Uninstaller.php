<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * Removes everything the plugin stored, when it is deleted (`uninstall.php`), after it took
 * back the consent to hand texts to human review while the key is still there (shared rule
 * R7, {@see Consent::beforeUninstall}): one request, at most
 * {@see ReportSender::TIMEOUT_S} seconds, and the removal goes on whatever the answer.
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
        Log::CONFIG_ERROR_OPTION, Log::PAUSE_OPTION, Log::REPORTING_OPTION, Upgrade::OPTION,
    ];

    /**
     * Withdraws the consent, then deletes the options, the comment meta and the scheduled
     * events.
     *
     * @param Platform $wp The WordPress adapter.
     * @return void
     */
    public static function run(Platform $wp): void
    {
        (new Plugin($wp))->consent->beforeUninstall();
        foreach (self::OPTIONS as $option) {
            $wp->deleteOption($option);
        }
        foreach (ReportQueue::PREFIXES as $prefix) {
            foreach ($wp->optionNames($prefix) as $option) {
                $wp->deleteOption($option);
            }
        }
        foreach (Meta::ALL as $key) {
            $wp->deleteMetaEverywhere($key);
        }
        foreach (Plugin::cronHooks() as $hook) {
            $wp->unscheduleAll($hook);
        }
    }
}
