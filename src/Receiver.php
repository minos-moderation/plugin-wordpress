<?php

declare(strict_types=1);

namespace Minos\WordPress;

use Minos\Client\Signature;
use Minos\Client\WebhookPayload;

defined('ABSPATH') || exit;

/**
 * The webhook the gateway delivers verdicts to: `POST /wp-json/minos/v1/webhook`.
 *
 * The route is public (`permission_callback` is `__return_true`) because the signature IS
 * the authentication. While moderation is switched off the route answers `404` and reads
 * nothing: the plugin does nothing, and the gateway retries within its delivery window.
 * Otherwise the contract's receiving checklist, in order:
 * 1. the raw body, as the bytes arrived (`WP_REST_Request::get_body()` is `php://input`),
 *    never the re-encoded parameters;
 * 2. `X-Wergiliusz-Podpis` verified by the bundled `Signature::check`, with a secret that
 *    passes the same check as saving it (`Settings::validSecret`) — `401` otherwise, without
 *    the reason, and the gateway retries. The reason is counted for the administrator
 *    ({@see Log::rejected}), without the body or the header;
 * 3. `WebhookPayload::parse` — `400` for a body that is not a payload; an id the verdict can
 *    no longer change (unknown, handled already — deliveries repeat —, decided by a person,
 *    or another revision than the comment's current one) gets `200` and nothing else but
 *    its `wsparcie`, which is still a signal for the moderators (shared rule A7,
 *    {@see Outcome::supportAfterDecision}; once, whatever the repeats);
 * 4. the verdict applied ({@see Outcome}) — only while the comment still reads as the text
 *    that was sent; a comment edited since is held for its next revision instead, which
 *    WP-Cron sends (the webhook itself never calls the gateway);
 * 5. `200` once the verdict is applied and stored: the moderator's e-mail goes to WP-Cron.
 *    Publishing a comment (`wp_set_comment_status`) still mails the post's author from
 *    WordPress core within this request; that e-mail is core's own and is not moved. When
 *    applying fails with an exception (another plugin's hook, or a meta write the database
 *    refused, {@see Platform::setMeta}), `500`: the comment still waits, so the gateway's
 *    next delivery of the verdict is applied, not dropped as a repeat (shared rule F10).
 */
final class Receiver
{
    /** The REST namespace. */
    public const REST_NAMESPACE = 'minos/v1';

    /** The route inside it. */
    public const ROUTE = '/webhook';

    /** The item id the plugin sends: `wp:<comment id>`, then `wp:<comment id>.<revision>`. */
    private const ID = '/^wp:([1-9][0-9]{0,17})(?:\.([1-9][0-9]{0,8}))?\z/';

    /** @var Platform */
    private $wp;

    /** @var Settings */
    private $settings;

    /** @var Outcome */
    private $outcome;

    /** @var Submission */
    private $submission;

    /** @var Log */
    private $log;

    /**
     * @param Platform   $wp         The WordPress adapter.
     * @param Settings   $settings   The settings.
     * @param Outcome    $outcome    What applies a verdict.
     * @param Submission $submission What sends an edited comment again.
     * @param Log        $log        The administrator's log.
     */
    public function __construct(Platform $wp, Settings $settings, Outcome $outcome, Submission $submission, Log $log)
    {
        $this->wp = $wp;
        $this->settings = $settings;
        $this->outcome = $outcome;
        $this->submission = $submission;
        $this->log = $log;
    }

    /**
     * The webhook's URL, to register with the key.
     *
     * @return string The URL.
     */
    public function url(): string
    {
        return $this->wp->restUrl(self::REST_NAMESPACE . self::ROUTE);
    }

    /**
     * Handles one delivery.
     *
     * @param \WP_REST_Request $request The request.
     * @return \WP_REST_Response `200`, `400`, `401`, `404` or `500`, without a body worth reading.
     */
    public function handle($request): \WP_REST_Response
    {
        if (!$this->settings->all()['enabled']) {
            return $this->wp->response(404);
        }
        $body = (string)$request->get_body();
        $header = $request->get_header(Signature::HEADER);
        $secret = $this->settings->webhookSecret();
        // The same check as saving the secret: one written straight into the option (too
        // short, empty, with spaces) authenticates nothing.
        if (!Settings::validSecret($secret)) {
            return $this->wp->response(401);
        }
        $header = is_string($header) ? $header : '';
        $now = $this->wp->now();
        $reason = Signature::check($secret, $header, $body, $now);
        $this->note($reason, $secret, $header, $body, $now);
        if ($reason !== Signature::OK) {
            return $this->wp->response(401);
        }
        $payload = WebhookPayload::parse($body);
        if ($payload === null) {
            return $this->wp->response(400);
        }
        if (preg_match(self::ID, $payload['id'], $match) === 1) {
            $id = (int)$match[1];
            $revision = (int)($match[2] ?? 0);
            if ($this->outcome->awaitsVerdict($id, $revision)) {
                if (!$this->apply($id, $revision, $payload)) {
                    return $this->wp->response(500);
                }
            } elseif ($payload['wsparcie'] === true && !$this->supportOnly($id, $revision)) {
                return $this->wp->response(500);
            }
        }
        return $this->wp->response(200);
    }

    /**
     * Records for the administrator what the signature's check said. An accepted delivery
     * proves the secret and the clock, so it ends what was recorded. Whatever fails here
     * changes no answer.
     *
     * A header that is only too old, or too new, says "the clock" only when its MAC is right:
     * the gateway signed it. Any other may be anybody's.
     *
     * @param string $reason What `Signature::check` answered.
     * @param string $secret The webhook secret.
     * @param string $header The signature header.
     * @param string $body   The raw body.
     * @param int    $now    The moment of the check.
     * @return void
     */
    private function note(string $reason, string $secret, string $header, string $body, int $now): void
    {
        try {
            if ($reason === Signature::OK) {
                $this->log->clearRejected();
            } elseif ($reason !== Signature::STALE) {
                $this->log->rejected($reason);
            } elseif (Signature::check($secret, $header, $body, $now, PHP_INT_MAX) === Signature::OK) {
                $this->log->rejected($reason, self::skew($secret, $header, $body, $now));
            } else {
                $this->log->rejected(Signature::MISMATCH);
            }
        } catch (\Throwable $e) {
            // The database, or another plugin's hook: the count is lost, the answer stands.
        }
    }

    /**
     * The seconds between the signing moment and this server's clock: the smallest tolerance
     * at which the signature holds. Asked of the client, which alone reads the header.
     *
     * @param string $secret The webhook secret.
     * @param string $header A header whose MAC is right.
     * @param string $body   The raw body.
     * @param int    $now    This server's clock.
     * @return int Seconds.
     */
    private static function skew(string $secret, string $header, string $body, int $now): int
    {
        $refused = Signature::DEFAULT_TOLERANCE_S;
        $accepted = PHP_INT_MAX;
        while ($accepted - $refused > 1) {
            $middle = $refused + intdiv($accepted - $refused, 2);
            if (Signature::check($secret, $header, $body, $now, $middle) === Signature::OK) {
                $accepted = $middle;
            } else {
                $refused = $middle;
            }
        }
        return $accepted;
    }

    /**
     * Records the support cue of a verdict that no longer changes the comment.
     *
     * @param int $id       The comment.
     * @param int $revision The revision the verdict is for.
     * @return bool False when it failed with an exception: recorded by step and comment id,
     *     and the gateway's next delivery records the cue.
     */
    private function supportOnly(int $id, int $revision): bool
    {
        try {
            $this->outcome->supportAfterDecision($id, $revision);
        } catch (\Throwable $e) {
            $this->outcome->failed(Log::STEP_VERDICT, $id);
            return false;
        }
        return true;
    }

    /**
     * Applies a verdict to the text it is about, before anything else: a comment that no
     * longer reads as the text that was sent gets no verdict, and is sent again.
     *
     * @param int                 $id       A comment {@see Outcome::awaitsVerdict} accepts.
     * @param int                 $revision The revision the verdict is for.
     * @param array<string,mixed> $payload  The parsed payload.
     * @return bool False when it failed with an exception: recorded by step and comment id,
     *     never by its message.
     */
    private function apply(int $id, int $revision, array $payload): bool
    {
        try {
            if ($this->outcome->readsAsSent($id)) {
                $this->outcome->verdict($id, $payload);
                return true;
            }
            if (!$this->submission->reassessLater($id)) {
                // Sent from WP-Cron: the webhook answers at once and never calls the gateway.
                $this->outcome->abandon($id);
            }
            // The verdict was about another text, but its cue is about the person.
            if ($payload['wsparcie'] === true) {
                $this->outcome->supportAfterDecision($id, $revision);
            }
        } catch (\Throwable $e) {
            $this->outcome->failed(Log::STEP_VERDICT, $id);
            return false;
        }
        return true;
    }
}
