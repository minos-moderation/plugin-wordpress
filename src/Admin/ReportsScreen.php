<?php

declare(strict_types=1);

namespace Minos\WordPress\Admin;

use Minos\WordPress\Consent;
use Minos\WordPress\Log;
use Minos\WordPress\Meta;
use Minos\WordPress\Platform;
use Minos\WordPress\ReportQueue;
use Minos\WordPress\Settings;

defined('ABSPATH') || exit;

/**
 * What the admin shows about reports of wrong verdicts and the consent: the notices for the
 * administrator (shared rules R4, R6), the lines of the settings page, and the action in the
 * comments list that takes one comment's text back from the review.
 */
final class ReportsScreen
{
    /** The `admin-post.php` action, and the start of its nonce's name. */
    public const ACTION = 'minos_moderation_withdraw';

    /** @var Platform */
    private $wp;

    /** @var Settings */
    private $settings;

    /** @var ReportQueue */
    private $queue;

    /** @var Consent */
    private $consent;

    /** @var Log */
    private $log;

    /**
     * @param Platform    $wp       The WordPress adapter.
     * @param Settings    $settings The settings.
     * @param ReportQueue $queue    What waits.
     * @param Consent     $consent  What takes a text back.
     * @param Log         $log      The administrator's log.
     */
    public function __construct(Platform $wp, Settings $settings, ReportQueue $queue, Consent $consent, Log $log)
    {
        $this->wp = $wp;
        $this->settings = $settings;
        $this->queue = $queue;
        $this->consent = $consent;
        $this->log = $log;
    }

    /**
     * Hooks the notices and the action into the admin.
     *
     * @return void
     */
    public function register(): void
    {
        add_action('admin_notices', [$this, 'renderNotices']);
        add_filter('comment_row_actions', [$this, 'addAction'], 10, 2);
        add_action('admin_post_' . self::ACTION, [$this, 'handleAction']);
    }

    /**
     * `admin_notices` action, on every admin screen, for the administrator: a report the
     * gateway refused, and a withdrawal that failed, waits for another key or ended without a
     * confirmation, with its code and what is left to do (shared rule R6).
     *
     * @return void
     */
    public function renderNotices(): void
    {
        if (!$this->wp->currentUserCan('manage_options')) {
            return;
        }
        $error = $this->log->lastReportError();
        if ($error !== null) {
            self::notice(__('Minos: brama odrzuciła zgłoszenie błędnego werdyktu i nie będzie ono ponawiane.', 'minos-moderation')
                . ' ' . CommentsScreen::errorAdvice($error['http'] ?? null, $error['code'] ?? null));
        }
        $ended = $this->log->lastWithdrawalEnded();
        if ($ended !== null) {
            self::notice(sprintf(__('Minos: wycofanie zgody na przekazywanie tekstów zakończyło się %s bez potwierdzenia bramy: przez 30 dni brama nie rozpoznawała klucza, pod którym je przekazano, albo wtyczka nie miała już tego klucza. Teksty komentarzy przekazane pod tamtym kluczem zostaną u recenzentów do końca ich okresu przechowywania, chyba że operator usługi Minos usunie je ręcznie — poproś go o to.', 'minos-moderation'),
                wp_date('Y-m-d', (int)$ended['time'])) . self::code((string)($ended['code'] ?? '')));
        }
        $current = $this->settings->fingerprint();
        $messages = [];
        foreach ($this->queue->withdrawals() as $row) {
            if (($row['open'] ?? false) !== true) {
                continue;
            }
            if (ReportQueue::isHopeless($row)) {
                $messages['hopeless'] = __('Minos: brama nie rozpoznaje klucza API, pod którym przekazano teksty komentarzy do sprawdzenia przez człowieka, więc wtyczka nie może ich wycofać. Poproś operatora usługi Minos o wycofanie zgłoszeń tego klucza.', 'minos-moderation')
                    . (($row['key'] ?? '') === $current ? ' ' . __('Klucz w Ustawienia → Minos możesz zmienić już teraz.', 'minos-moderation') : '')
                    . self::code(ReportQueue::UNKNOWN_KEY);
            } elseif (($row['key'] ?? '') !== $current) {
                $messages['key'] = __('Minos: wycofanie zgody na przekazywanie tekstów czeka na klucz API, pod którym je przekazano — inny klucz ich nie wycofa. Przywróć poprzedni klucz w Ustawienia → Minos albo poproś operatora usługi Minos o wycofanie zgłoszeń tamtego klucza.', 'minos-moderation')
                    . self::code(Log::WITHDRAWAL_WAITS_FOR_KEY);
            } elseif (is_int($row['http'] ?? null) && $row['http'] >= 300 && $row['http'] < 500
                && $row['http'] !== 408 && $row['http'] !== 429) {
                $messages['refused'] = __('Minos: brama odrzuciła wycofanie zgody na przekazywanie tekstów, więc przekazane teksty nadal są u recenzentów. Wtyczka ponawia wycofanie co godzinę; popraw ustawienia albo poproś operatora usługi Minos o wycofanie zgłoszeń.', 'minos-moderation')
                    . ' ' . CommentsScreen::errorAdvice($row['http'], (string)($row['code'] ?? ''))
                    . self::code((string)($row['code'] ?? ''));
            } elseif ((string)($row['code'] ?? '') !== '') {
                $messages['failed'] = __('Minos: brama nie potwierdziła jeszcze wycofania zgody na przekazywanie tekstów, więc przekazane teksty mogą nadal być u recenzentów. Wtyczka ponawia je sama. Do czasu potwierdzenia nie zmieniaj ani nie unieważniaj klucza API i nie usuwaj wtyczki.', 'minos-moderation')
                    . self::code((string)$row['code']);
            }
        }
        foreach ($messages as $message) {
            self::notice($message);
        }
    }

    /**
     * The lines of the settings page: what waits, and a text the review did not take.
     *
     * @param ReportQueue $queue What waits.
     * @param Log         $log   The administrator's log.
     * @return array<int,string> Polish texts.
     */
    public static function statusMessages(ReportQueue $queue, Log $log): array
    {
        $messages = [];
        $reports = count($queue->reports());
        if ($reports > 0) {
            $messages[] = sprintf(__('Zgłoszenia błędnych werdyktów czekające na wysłanie: %d.', 'minos-moderation'), $reports);
        }
        $open = count(array_filter($queue->withdrawals(), static function (array $row): bool {
            return ($row['open'] ?? false) === true;
        }));
        if ($open > 0) {
            $messages[] = sprintf(__('Wycofania zgody na przekazywanie tekstów czekające na potwierdzenie bramy: %d. Wtyczka ponawia je, także gdy moderacja jest wyłączona. Do czasu potwierdzenia nie unieważniaj klucza API i nie usuwaj wtyczki.', 'minos-moderation'), $open);
        }
        $lost = $log->lastTextLost();
        if ($lost !== null) {
            $messages[] = sprintf(__('Brama policzyła zgłoszenie błędnego werdyktu, ale przekazany z nim tekst komentarza nie został przyjęty do sprawdzenia i przepadł (ostatnio %s). Nie będzie wysyłany ponownie.', 'minos-moderation'), wp_date('Y-m-d H:i', $lost));
        }
        return $messages;
    }

    /**
     * `comment_row_actions` filter: a comment whose text went to the review can be taken out.
     *
     * @param mixed $actions The actions so far.
     * @param mixed $comment The `WP_Comment`.
     * @return mixed The actions with this one.
     */
    public function addAction($actions, $comment)
    {
        $id = is_object($comment) ? (int)($comment->comment_ID ?? 0) : 0;
        if (is_array($actions) && $id > 0 && $this->wp->currentUserCan('moderate_comments')
            && $this->wp->meta($id, Meta::RELAYED) !== '') {
            $url = wp_nonce_url(admin_url('admin-post.php?action=' . self::ACTION . '&c=' . $id), self::ACTION . '_' . $id);
            $actions[self::ACTION] = '<a href="' . esc_url($url) . '">'
                . esc_html__('Minos: wycofaj tekst ze sprawdzania', 'minos-moderation') . '</a>';
        }
        return $actions;
    }

    /**
     * `admin_post_…` action: queues the withdrawal of one comment's text (shared rule R6,
     * `id`), then goes back to the comments list.
     *
     * @return void
     */
    public function handleAction(): void
    {
        $id = isset($_GET['c']) && is_scalar($_GET['c']) ? (int)$_GET['c'] : 0;
        check_admin_referer(self::ACTION . '_' . $id);
        if (!$this->wp->currentUserCan('moderate_comments')) {
            wp_die(esc_html__('Nie możesz moderować komentarzy.', 'minos-moderation'), '', ['response' => 403]);
        }
        try {
            $this->consent->withdrawOne($id);
        } catch (\Throwable $e) {
            // The action stays in the list, so the moderator can ask again, and is told to.
            $this->log->failure(Log::STEP_WITHDRAWAL, $id);
            wp_die(esc_html__('Nie udało się zapisać wycofania tekstu tego komentarza ze sprawdzania. Tekst nadal może być u recenzentów: wróć do listy komentarzy i spróbuj ponownie.', 'minos-moderation'), '', ['response' => 500]);
        }
        wp_safe_redirect(admin_url('edit-comments.php'));
        exit;
    }

    /**
     * The code a message ends with, for the operator.
     *
     * @param string $code The gateway's code or the plugin's own.
     * @return string Polish text.
     */
    private static function code(string $code): string
    {
        return ' ' . sprintf(__('Kod: %s.', 'minos-moderation'), $code);
    }

    /**
     * Prints an error notice.
     *
     * @param string $text The text.
     * @return void
     */
    private static function notice(string $text): void
    {
        printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($text));
    }
}
