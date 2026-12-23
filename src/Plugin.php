<?php

declare(strict_types=1);

namespace Minos\WordPress;

use Minos\WordPress\Admin\CommentsScreen;
use Minos\WordPress\Admin\ReportsScreen;
use Minos\WordPress\Admin\SettingsPage;

defined('ABSPATH') || exit;

/**
 * Builds the plugin's objects and hooks them into WordPress. WordPress glue: nothing here
 * decides anything.
 */
final class Plugin
{
    /** The text domain. */
    public const TEXT_DOMAIN = 'minos-moderation';

    /**
     * Late, so the site's own rules and other plugins (spam filters) decide first; the
     * plugin holds only what they would publish or hold, never what they refused.
     */
    public const HOLD_PRIORITY = 999;

    /** Early, so the comment is marked pending before WordPress's own notifications run. */
    public const SUBMIT_PRIORITY = 5;

    /** @var Platform */
    public $wp;

    /** @var Settings */
    public $settings;

    /** @var Log */
    public $log;

    /** @var Outcome */
    public $outcome;

    /** @var Submission */
    public $submission;

    /** @var Receiver */
    public $receiver;

    /** @var Sweeper */
    public $sweeper;

    /** @var Notice */
    public $notice;

    /** @var Retention */
    public $retention;

    /** @var Stats */
    public $stats;

    /** @var ReportQueue */
    public $reports;

    /** @var ReportSender */
    public $reportSender;

    /** @var Consent */
    public $consent;

    /** @var Decisions */
    public $decisions;

    /**
     * Builds the objects.
     *
     * @param Platform $wp The WordPress adapter (tests give it a fixed clock).
     */
    public function __construct(Platform $wp)
    {
        $this->wp = $wp;
        $this->settings = new Settings($wp);
        $this->log = new Log($wp);
        $this->outcome = new Outcome($wp, $this->settings, $this->log);
        $this->submission = new Submission($wp, $this->settings, $this->outcome, $this->log);
        $this->receiver = new Receiver($wp, $this->settings, $this->outcome, $this->submission, $this->log);
        $this->sweeper = new Sweeper($wp, $this->submission, $this->outcome, $this->settings);
        $this->notice = new Notice($wp, $this->settings);
        $this->retention = new Retention($wp, $this->log);
        $this->stats = new Stats($wp);
        $this->reports = new ReportQueue($wp);
        $this->reportSender = new ReportSender($wp, $this->settings, $this->reports, $this->log);
        $this->consent = new Consent($wp, $this->settings, $this->reports, $this->reportSender, $this->log);
        $this->decisions = new Decisions($wp, $this->settings, $this->outcome, $this->reports, $this->log);
    }

    /**
     * Starts the plugin. Called once, when the main plugin file loads.
     *
     * @param string $file The main plugin file.
     * @return void
     */
    public static function boot(string $file): void
    {
        (new self(new Platform()))->hook($file);
    }

    /**
     * Hooks the objects into WordPress.
     *
     * @param string $file The main plugin file.
     * @return void
     */
    public function hook(string $file): void
    {
        $submission = $this->submission;
        $sweeper = $this->sweeper;
        $receiver = $this->receiver;
        $retention = $this->retention;
        $reportSender = $this->reportSender;
        $consent = $this->consent;
        $wp = $this->wp;

        add_filter('pre_comment_approved', [$submission, 'holdForAssessment'], self::HOLD_PRIORITY, 2);
        add_action('comment_post', [$submission, 'onCommentPost'], self::SUBMIT_PRIORITY, 2);
        add_action('rest_insert_comment', [$submission, 'onRestInsertComment'], self::SUBMIT_PRIORITY, 3);
        add_filter('notify_moderator', [$this->outcome, 'filterNotifyModerator'], 10, 2);
        // The support cue in the moderator's e-mail, never to the comment's author (shared
        // rule A7): the recipients last, so no later filter puts the author back.
        add_filter('comment_moderation_recipients', [$this->outcome, 'filterModerationRecipients'], PHP_INT_MAX, 2);
        add_filter('comment_moderation_text', [$this->outcome, 'filterModerationText'], 10, 2);
        // A person's status change after a fail-open publication stands; an edit of a
        // comment that was never assessed sends it again.
        add_action('transition_comment_status', [$this->outcome, 'onStatusChange'], 10, 3);
        add_action('edit_comment', [$submission, 'onEdit']);
        add_action(Submission::HOOK_RETRY, [$submission, 'retry']);
        add_action(Outcome::HOOK_NOTIFY, [$this->outcome, 'notify']);
        add_filter('cron_schedules', [Sweeper::class, 'addSchedule']);
        add_action(Sweeper::HOOK, [$sweeper, 'run']);
        add_action(Retention::HOOK, [$retention, 'run']);
        // Switching moderation on again sends what was waiting, with a fresh timeout.
        add_action('update_option_' . Settings::OPTION, [$submission, 'onSettingsSaved'], 10, 2);
        // Another key or secret ends the gateway's pause, which answered the old one.
        add_action('update_option_' . Settings::KEY_OPTION, [$submission, 'onCredentialsSaved'], 10, 2);
        add_action('update_option_' . Settings::SECRET_OPTION, [$submission, 'onCredentialsSaved'], 10, 2);
        // A moderator's decision against a verdict is reported (shared rules R1-R5), and the
        // consent to send its text is taken back when it is switched off (R6).
        add_action('transition_comment_status', [$this->decisions, 'onStatusChange'], 10, 3);
        add_action('delete_comment', [$this->decisions, 'onDelete']);
        add_action('before_delete_post', [$this->decisions, 'onPostDeletion']);
        add_action('delete_attachment', [$this->decisions, 'onPostDeletion']);
        add_action(ReportSender::HOOK, [$reportSender, 'run']);
        add_filter('pre_update_option_' . Settings::OPTION, [$consent, 'beforeSettingsSaved'], 10, 2);
        add_action('update_option_' . Settings::OPTION, [$consent, 'onSettingsSaved'], 10, 2);
        add_action('comment_form', [$this->notice, 'render']);
        add_action('rest_api_init', static function () use ($receiver): void {
            register_rest_route(Receiver::REST_NAMESPACE, Receiver::ROUTE, [
                'methods'             => 'POST',
                'callback'            => [$receiver, 'handle'],
                // The signature is the authentication: Receiver refuses an unsigned body.
                'permission_callback' => '__return_true',
            ]);
        });
        $upgrade = new Upgrade($wp);
        add_action('init', static function () use ($file, $sweeper, $upgrade, $retention, $reportSender): void {
            load_plugin_textdomain(self::TEXT_DOMAIN, false, dirname(plugin_basename($file)) . '/languages');
            // An update replaces the files without activating the plugin again.
            $upgrade->run();
            $sweeper->ensureScheduled();
            $retention->ensureScheduled();
            $reportSender->ensureScheduled();
        });

        $settings = $this->settings;
        register_activation_hook($file, static function ($networkWide = false) use ($wp, $settings, $sweeper, $upgrade, $retention, $reportSender): void {
            $wp->eachSite($networkWide ? Platform::NETWORK : Platform::THIS_SITE, static function () use ($settings): void {
                $settings->setLeaving(false);
            });
            // Created non-autoloaded, so the secrets are not loaded on every request.
            $wp->addOption(Settings::KEY_OPTION, '');
            $wp->addOption(Settings::SECRET_OPTION, '');
            $upgrade->run();
            $sweeper->ensureScheduled();
            $retention->ensureScheduled();
            $reportSender->ensureScheduled();
        });
        register_deactivation_hook($file, static function ($networkWide = false) use ($wp, $consent): void {
            $scope = $networkWide ? Platform::NETWORK : Platform::THIS_SITE;
            // Comments still waiting stay held for manual moderation.
            $stopCron = static function () use ($wp): void {
                foreach (self::cronHooks() as $hook) {
                    $wp->unscheduleAll($hook);
                }
            };
            $wp->eachSite($scope, $stopCron);
            // WP-Cron stops here, so the consent is taken back now if it can be (R7).
            $consent->beforeDeactivation($scope);
            // While the gateway was asked the plugin was still active, and any visit to the
            // site scheduled the runs again (`init`).
            $wp->eachSite($scope, $stopCron);
        });

        if (is_admin()) {
            (new SettingsPage($this->settings, $this->log, $receiver, $this->stats, $this->reports))->register();
            (new CommentsScreen($wp, $this->settings, $this->log))->register();
            (new ReportsScreen($wp, $this->settings, $this->reports, $consent, $this->log))->register();
        }
    }

    /**
     * The WP-Cron actions the plugin schedules.
     *
     * @return array<int,string> The actions.
     */
    public static function cronHooks(): array
    {
        return [Sweeper::HOOK, Submission::HOOK_RETRY, Outcome::HOOK_NOTIFY, Retention::HOOK, ReportSender::HOOK];
    }
}
