<?php

declare(strict_types=1);

namespace Minos\WordPress;

defined('ABSPATH') || exit;

/**
 * The administrator's settings, read into known values.
 *
 * Everything but the two secrets lives in one option ({@see OPTION}). The API key and the
 * webhook secret live in options of their own, created non-autoloaded, and are shown back
 * only as a prefix ({@see prefix}). A stored value that is not one of the known choices
 * reads as the default, so a damaged option never produces a mode nobody chose.
 */
final class Settings
{
    /** The option with every setting but the secrets. */
    public const OPTION = 'minos_moderation_settings';

    /** The option with the gateway key (`wgb2b_…`). */
    public const KEY_OPTION = 'minos_moderation_api_key';

    /** The option with the webhook secret. */
    public const SECRET_OPTION = 'minos_moderation_webhook_secret';

    /** The option with the moment the plugin began to be deactivated or deleted ({@see leaving}). */
    public const LEAVING_OPTION = 'minos_moderation_leaving';

    /** Seconds {@see leaving} lasts: far longer than any run that had started. */
    public const LEAVING_S = 3600;

    /** The production gateway. */
    public const DEFAULT_GATEWAY = 'https://gateway.wergiliusz.app';

    /** The profiles a forum key may ask for; the first is the default. */
    public const PROFILES = ['forum_adult', 'forum_teen'];

    /** A comment without a verdict is published (when WordPress itself would publish it). */
    public const FAIL_OPEN = 'fail-open';

    /** A comment without a verdict stays held for manual moderation. */
    public const FAIL_CLOSED = 'fail-closed';

    /** `ocenzurowane`: publish the masked text. */
    public const CENSORED_PUBLISH = 'publish';

    /** `ocenzurowane` or `zablokowane`: hold for manual moderation. */
    public const HOLD = 'hold';

    /** `zablokowane`: mark as spam. */
    public const BLOCKED_SPAM = 'spam';

    /** The receive timeout: the gateway's 15-minute TTL plus a grace period. */
    public const DEFAULT_TIMEOUT_MIN = 20;

    /**
     * The shortest and longest receive timeout the settings accept, in minutes. Never
     * shorter than the gateway's delivery window plus the grace, so a working gateway's
     * verdict arrives before the failure mode.
     */
    public const MIN_TIMEOUT_MIN = 20;
    public const MAX_TIMEOUT_MIN = 1440;

    /** @var Platform */
    private $wp;

    /**
     * @param Platform $wp The WordPress adapter.
     */
    public function __construct(Platform $wp)
    {
        $this->wp = $wp;
    }

    /**
     * The defaults of a fresh installation. The plugin starts switched off (shared rule
     * F8): it holds no comment until the administrator switches it on.
     *
     * @return array<string,mixed> Setting name → value.
     */
    public static function defaults(): array
    {
        return [
            'enabled'        => false,
            'gateway_url'    => self::DEFAULT_GATEWAY,
            'profile'        => self::PROFILES[0],
            'failure_mode'   => self::FAIL_CLOSED,
            'timeout_min'    => self::DEFAULT_TIMEOUT_MIN,
            'censored_mode'  => self::CENSORED_PUBLISH,
            'blocked_mode'   => self::HOLD,
            'notice_enabled' => true,
            'notice_text'    => '',
            // Shared rule R3: only a person switches it on, never an install or an update.
            'report_consent' => false,
        ];
    }

    /**
     * The default privacy notice shown under the comment form: what the plugin sends (the
     * text, the link count and domains, the first-comment signal; never the author's name,
     * e-mail or IP address) and how long the service may hold the text, as Minos's privacy
     * policy states it. It makes no claim that the text is never kept: it waits in the
     * gateway's queue, and a fragment may stay in the error log.
     *
     * @return string Polish plain text.
     */
    public static function defaultNotice(): string
    {
        return __('Komentarze są automatycznie sprawdzane przez usługę Minos. Do oceny przesyłamy tekst komentarza (najwyżej 3000 znaków), liczbę linków i ich domeny oraz informację, czy to pierwszy komentarz autora — nigdy imienia, adresu e-mail ani adresu IP. Tekst czeka na ocenę w kolejce usługi najwyżej 30 minut, a gdy ocena się nie powiedzie, jego fragment może pozostać w zaszyfrowanym dzienniku błędów do 72 godzin. Szczegóły w polityce prywatności tej strony.', 'minos-moderation');
    }

    /**
     * Every setting, normalised.
     *
     * @return array<string,mixed> Setting name → a known value.
     */
    public function all(): array
    {
        $stored = $this->wp->option(self::OPTION, []);
        return self::normalise(is_array($stored) ? $stored : []);
    }

    /**
     * Reads raw values into known ones; anything unknown becomes the default.
     *
     * @param array<string,mixed> $raw The stored or submitted values.
     * @return array<string,mixed> Setting name → a known value.
     */
    public static function normalise(array $raw): array
    {
        $defaults = self::defaults();
        $pick = static function (string $name, array $allowed) use ($raw, $defaults) {
            $value = $raw[$name] ?? null;
            return in_array($value, $allowed, true) ? $value : $defaults[$name];
        };
        $url = is_string($raw['gateway_url'] ?? null) ? trim($raw['gateway_url']) : '';
        $timeout = $raw['timeout_min'] ?? null;
        $timeout = is_numeric($timeout) ? (int)$timeout : self::DEFAULT_TIMEOUT_MIN;

        return [
            'enabled'        => ($raw['enabled'] ?? false) === true,
            'gateway_url'    => self::validGatewayUrl($url) ? rtrim($url, '/') : self::DEFAULT_GATEWAY,
            'profile'        => $pick('profile', self::PROFILES),
            'failure_mode'   => $pick('failure_mode', [self::FAIL_OPEN, self::FAIL_CLOSED]),
            'timeout_min'    => max(self::MIN_TIMEOUT_MIN, min(self::MAX_TIMEOUT_MIN, $timeout)),
            'censored_mode'  => $pick('censored_mode', [self::CENSORED_PUBLISH, self::HOLD]),
            'blocked_mode'   => $pick('blocked_mode', [self::HOLD, self::BLOCKED_SPAM]),
            'notice_enabled' => ($raw['notice_enabled'] ?? true) === true,
            'notice_text'    => is_string($raw['notice_text'] ?? null) ? $raw['notice_text'] : '',
            'report_consent' => ($raw['report_consent'] ?? false) === true,
        ];
    }

    /**
     * Whether the plugin can submit comments and check verdicts: switched on, with a key
     * and a webhook secret the settings form would accept. Switched on without them, it
     * still holds new comments, and gives each the failure mode at once (shared rule
     * F8); the gateway's address is always usable, since an unusable one reads as the
     * default ({@see normalise}).
     *
     * @return bool The answer.
     */
    public function isActive(): bool
    {
        return $this->all()['enabled'] && $this->usable();
    }

    /**
     * Whether the stored key and webhook secret pass the checks the settings form applies.
     *
     * @return bool The answer.
     */
    public function usable(): bool
    {
        return self::validKey($this->apiKey()) && self::validSecret($this->webhookSecret());
    }

    /**
     * Whether the forum consents to hand a comment's text to human review with the report of
     * a wrong verdict (shared rule R3).
     *
     * @return bool The answer.
     */
    public function consent(): bool
    {
        return $this->all()['report_consent'];
    }

    /**
     * {@see consent} as the database holds it now, past every cache, whatever this request
     * read before: a text must not leave on a consent another request has withdrawn since.
     * Another plugin's filter on the option may still refuse it, never give it. There is none
     * while the plugin is being deactivated or deleted ({@see leaving}).
     *
     * @return bool The answer.
     * @throws \RuntimeException When the database did not answer: that is no withdrawal.
     */
    public function consentNow(): bool
    {
        $stored = $this->wp->storedOption(self::OPTION);
        $this->refresh();
        return self::normalise(is_array($stored) ? $stored : [])['report_consent'] && $this->consent() && !$this->leaving();
    }

    /**
     * Whether the plugin is being deactivated or deleted, or was a moment ago: WordPress counts
     * it as active until its deactivation hook has waited for the gateway (and deletes it while
     * it is active in single sites of a network), and a run of WP-Cron that had started goes on
     * after that. No text may leave then, nor be stored: the withdrawal has gone, and no later
     * run follows it. It ends by itself after {@see LEAVING_S}, so a deactivation that broke
     * off, or a restored backup, does not stop the reports for good.
     *
     * @return bool The answer.
     * @throws \RuntimeException When the database did not answer.
     */
    public function leaving(): bool
    {
        return (int)$this->wp->storedOption(self::LEAVING_OPTION) > $this->wp->now() - self::LEAVING_S;
    }

    /**
     * Records that the deactivation or the removal begins, or that the plugin is active again.
     *
     * @param bool $leaving Whether it begins.
     * @return void
     * @throws \RuntimeException When it is not stored.
     */
    public function setLeaving(bool $leaving): void
    {
        $this->wp->deleteOption(self::LEAVING_OPTION);
        if ($leaving) {
            $this->wp->insertOption(self::LEAVING_OPTION, $this->wp->now());
        }
    }

    /**
     * Makes the next reads of the settings and the credentials see what another request stored
     * since this one read them: a run may take minutes.
     *
     * @return void
     */
    public function refresh(): void
    {
        $this->wp->forgetCachedOptions([self::OPTION, self::KEY_OPTION, self::SECRET_OPTION], true);
    }

    /**
     * The key's fingerprint: tells which key a text left under without storing the key again.
     *
     * @return string SHA-256, hex, or '' without a usable key.
     */
    public function fingerprint(): string
    {
        return self::fingerprintOf($this->apiKey());
    }

    /**
     * {@see fingerprint} of any key.
     *
     * @param string $key The key.
     * @return string SHA-256, hex, or '' for a value that is no key.
     */
    public static function fingerprintOf(string $key): string
    {
        return self::validKey($key) ? hash('sha256', $key) : '';
    }

    /**
     * The gateway key.
     *
     * @return string The key, or '' when none is set.
     */
    public function apiKey(): string
    {
        $key = $this->wp->option(self::KEY_OPTION, '');
        return is_string($key) ? $key : '';
    }

    /**
     * The webhook secret.
     *
     * @return string The secret, or '' when none is set.
     */
    public function webhookSecret(): string
    {
        $secret = $this->wp->option(self::SECRET_OPTION, '');
        return is_string($secret) ? $secret : '';
    }

    /**
     * The receive timeout.
     *
     * @return int Seconds.
     */
    public function timeoutS(): int
    {
        return (int)$this->all()['timeout_min'] * 60;
    }

    /**
     * The notice under the comment form.
     *
     * @return string Plain text; the default when the administrator left it empty, which
     *     then also says that a person may read the text while {@see consent} is on.
     */
    public function noticeText(): string
    {
        $text = trim((string)$this->all()['notice_text']);
        if ($text !== '') {
            return $text;
        }
        return self::defaultNotice() . ($this->consent() ? ' ' . self::consentNotice() : '');
    }

    /**
     * What the default notice adds while the forum hands texts to human review.
     *
     * @return string Polish plain text.
     */
    public static function consentNotice(): string
    {
        return __('Gdy moderator uzna automatyczną ocenę za błędną, tekst komentarza może zostać przekazany do sprawdzenia przez człowieka po stronie usługi Minos.', 'minos-moderation');
    }

    /**
     * Whether a URL may be the gateway: `https`, or plain `http` to this machine only (the
     * mock gateway in development), with a host and no credentials.
     *
     * @param string $url The URL.
     * @return bool The answer.
     */
    public static function validGatewayUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query'])
            || isset($parts['fragment'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        return $scheme === 'https'
            || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true));
    }

    /**
     * Whether a value looks like a gateway key.
     *
     * @param string $key The value.
     * @return bool The answer.
     */
    public static function validKey(string $key): bool
    {
        // `\z`, not `$`: a `$` also matches before a trailing newline.
        return (bool)preg_match('/^wgb2b_[A-Za-z0-9_-]{8,200}\z/', $key);
    }

    /**
     * Whether a value may be a webhook secret: 16–256 visible ASCII characters.
     *
     * @param string $secret The value.
     * @return bool The answer.
     */
    public static function validSecret(string $secret): bool
    {
        return (bool)preg_match('/^[\x21-\x7e]{16,256}\z/', $secret);
    }

    /**
     * What a page may show of a secret: its first characters.
     *
     * @param string $secret The key or the secret.
     * @param int    $length How many characters to show.
     * @return string The prefix and an ellipsis, or '' for an empty value.
     */
    public static function prefix(string $secret, int $length): string
    {
        if ($secret === '') {
            return '';
        }
        return substr($secret, 0, min($length, intdiv(strlen($secret), 2))) . '…';
    }
}
