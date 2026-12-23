<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\EndToEnd;

use Minos\WordPress\Log;
use Minos\WordPress\Meta;
use Minos\WordPress\Platform;
use Minos\WordPress\Plugin;
use Minos\WordPress\ReportQueue;
use Minos\WordPress\ReportSender;
use Minos\WordPress\Settings;
use Minos\WordPress\Submission;
use Minos\WordPress\Sweeper;
use Minos\WordPress\Uninstaller;
use PHPUnit\Framework\TestCase;
use WpStub;

/**
 * The plugin against the mock gateway of `minos-moderation/client-php`, over real HTTP.
 *
 * This process posts comments through the plugin's hooks; `wp_remote_post` sends them to
 * the mock's API on PHP's built-in server. The mock's worker then delivers the verdicts,
 * signed, to a second built-in server that runs the plugin's receiver on the same stubbed
 * site state (`fixtures/site.php`). The verdicts come from the mock's `[minos:…]` markers:
 * no comment here is real.
 */
final class EndToEndTest extends TestCase
{
    /** The key and the secret the mock is started with; test values only. */
    private const KEY = 'wgb2b_e2e_klucz_000000000000000000';
    private const SECRET = 'e2e-sekret-webhooka-0123456789abcdef';

    /** @var array<int,array{0:resource,1:int}> Started servers and their ports. */
    private $servers = [];

    /** @var string */
    private $dir;

    /** @var string|null The refusal the mock is asked for (`X-Minos-Mock-Error`). */
    private $force;

    /** @var array<string,mixed> The mock's last answer to a report or a withdrawal. */
    private $lastBody = [];

    protected function setUp(): void
    {
        WpStub::reset();
        $this->dir = sys_get_temp_dir() . '/minos-wp-e2e-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/mock', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as [$server, $port]) {
            proc_terminate($server);
            proc_close($server);
            // A server that outlives its test is a leak.
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            self::assertFalse($socket, "the server on port {$port} is still running");
        }
        foreach ([$this->dir . '/mock', $this->dir] as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
        WpStub::reset();
    }

    public function testCommentsGoToTheMockAndTheSignedVerdictsAreApplied(): void
    {
        [$mock, $state, $env] = $this->start([]);

        $ids = [
            'safe'      => WpStub::postComment(['comment_content' => 'Uprzejmy komentarz testowy.']),
            'blocked'   => WpStub::postComment(['comment_content' => 'Testowy <b>atak</b> [minos:blokuj] [minos:kategoria=nekanie]']),
            'censored'  => WpStub::postComment(['comment_content' => 'To jest [[paskudny]] komentarz [minos:cenzuruj]']),
            'none'      => WpStub::postComment(['comment_content' => 'Komentarz bez werdyktu [minos:nieocenione]']),
            'support'   => WpStub::postComment(['comment_content' => 'Komentarz testowy [minos:kategoria=samookaleczenie]']),
            'twice'     => WpStub::postComment(['comment_content' => 'Doręczony dwa razy [minos:dwa-razy]']),
            'forged'    => WpStub::postComment(['comment_content' => 'Podrobiony podpis [minos:zly-podpis]']),
            'stale'     => WpStub::postComment(['comment_content' => 'Stary podpis [minos:stary-podpis]']),
        ];
        foreach ($ids as $name => $id) {
            self::assertNotSame('', WpStub::$meta[$id][Meta::SUBMITTED_AT] ?? '', "{$name}: the mock did not accept it");
        }
        self::assertCount(count($ids), WpStub::$requests);
        WpStub::save($state);

        // Two passes: the second delivers the repeat of `dwa-razy`.
        $this->worker($mock, $env);
        $this->worker($mock, $env);
        WpStub::load($state);

        $approved = static function (int $id): string {
            return WpStub::$comments[$id]['comment_approved'];
        };
        $status = static function (int $id): ?string {
            return WpStub::$meta[$id][Meta::STATUS] ?? null;
        };
        self::assertSame(['1', 'bezpieczne'], [$approved($ids['safe']), $status($ids['safe'])]);
        self::assertSame(['0', 'zablokowane'], [$approved($ids['blocked']), $status($ids['blocked'])]);
        self::assertSame('nekanie', WpStub::$meta[$ids['blocked']][Meta::CATEGORIES]);
        $this->assertTheMaskIsPublishedOnlyWhenItFits($ids['censored'], 'To jest [[paskudny]] komentarz [minos:cenzuruj]');
        self::assertSame(['0', Meta::UNASSESSED], [$approved($ids['none']), $status($ids['none'])]);
        self::assertSame('1', WpStub::$meta[$ids['support']][Meta::SUPPORT]);
        self::assertSame(['1', 'bezpieczne'], [$approved($ids['twice']), $status($ids['twice'])]);
        self::assertCount(1, array_filter(WpStub::$statusChanges, static function (array $change) use ($ids): bool {
            return $change[0] === $ids['twice'];
        }), 'the repeated delivery changed nothing');
        foreach (['forged', 'stale'] as $name) {
            self::assertSame(['0', Meta::PENDING], [$approved($ids[$name]), $status($ids[$name])], $name);
        }

        // Every delivery reached the receiver: 8 first attempts and the repeat; the two bad
        // signatures were refused (the mock retries them later).
        $answers = array_count_values(file($state . '.log', FILE_IGNORE_NEW_LINES) ?: []);
        self::assertSame(['200' => 7, '401' => 2], $answers);
    }

    public function testCommentsHeldDuringThePauseOfAFullQueueGoToTheMockInOneRequest(): void
    {
        // The mock's queue takes two comments; the third is refused with `kolejka_pelna`.
        $offset = 0;
        [$mock, $state, $env] = $this->start(['MINOS_MOCK_QUEUE_MAX' => '2'], static function () use (&$offset): int {
            return time() + $offset;
        });
        $ids = [];
        foreach (['Pierwszy', 'Drugi', 'Trzeci', 'Czwarty'] as $word) {
            $ids[] = WpStub::postComment(['comment_content' => $word . ' komentarz testowy w kolejce.']);
        }

        self::assertCount(3, WpStub::$requests, 'the fourth waited for the pause the third was refused with');
        self::assertSame(429, $this->lastAnswerStatus($ids[2]));
        foreach ([$ids[2], $ids[3]] as $id) {
            self::assertSame(Meta::PENDING, WpStub::$meta[$id][Meta::STATUS]);
            self::assertArrayNotHasKey(Meta::SUBMITTED_AT, WpStub::$meta[$id]);
        }

        // The mock delivers the first two, which empties its queue; the pause then ends.
        WpStub::save($state);
        $this->worker($mock, $env);
        WpStub::load($state);
        $offset = 61;
        foreach (WpStub::$events as $event) {
            if ($event['hook'] === Submission::HOOK_RETRY && $event['at'] <= time() + $offset) {
                do_action($event['hook'], ...$event['args']);
            }
        }

        self::assertCount(4, WpStub::$requests, 'one more request for both');
        $last = json_decode(WpStub::$requests[3]['args']['body'], true)['elementy'];
        $sent = array_column($last, 'id');
        sort($sent, SORT_NATURAL);
        self::assertSame(['wp:' . $ids[2], 'wp:' . $ids[3]], $sent);
        foreach ([$ids[2], $ids[3]] as $id) {
            self::assertNotSame('', WpStub::$meta[$id][Meta::SUBMITTED_AT] ?? '', 'the mock took it: in `przyjete`');
        }

        WpStub::save($state);
        $this->worker($mock, $env);
        WpStub::load($state);
        foreach ($ids as $id) {
            self::assertSame(['1', 'bezpieczne'], [WpStub::$comments[$id]['comment_approved'], WpStub::$meta[$id][Meta::STATUS] ?? null]);
        }
    }

    /**
     * Shared rule A7 over HTTP: the timeout held two comments (fail-closed) and a moderator
     * approved them before the mock's late verdicts came, one of them with `wsparcie` and
     * delivered twice. Both stay published; only the one with the cue carries it, once,
     * with the note that it came after the decision.
     */
    public function testALateSupportCueAfterAModeratorsApprovalIsRecordedOnceOverHttp(): void
    {
        $offset = 0;
        [$mock, $state, $env] = $this->start([], static function () use (&$offset): int {
            return time() + $offset;
        });
        $support = WpStub::postComment(['comment_content' => 'Komentarz testowy [minos:blokuj] [minos:kategoria=samookaleczenie] [minos:dwa-razy]']);
        $plain = WpStub::postComment(['comment_content' => 'Komentarz testowy [minos:blokuj] [minos:kategoria=nekanie]']);
        $offset = Settings::DEFAULT_TIMEOUT_MIN * 60 + 60;
        do_action(Sweeper::HOOK);
        foreach ([$support, $plain] as $id) {
            self::assertSame(Meta::UNASSESSED, WpStub::$meta[$id][Meta::STATUS] ?? null, 'the timeout settled it');
            self::assertTrue(wp_set_comment_status($id, 'approve'));
        }
        $changes = WpStub::$statusChanges;
        WpStub::save($state);

        $this->worker($mock, $env);
        $this->worker($mock, $env);
        WpStub::load($state);

        $answers = array_count_values(file($state . '.log', FILE_IGNORE_NEW_LINES) ?: []);
        self::assertSame(['200' => 3], $answers, 'both verdicts and the repeat reached the receiver');
        self::assertSame($changes, WpStub::$statusChanges, 'the approvals stand');
        self::assertSame(['1', Meta::UNASSESSED, '1', '1'], [WpStub::$comments[$support]['comment_approved'],
            WpStub::$meta[$support][Meta::STATUS], WpStub::$meta[$support][Meta::SUPPORT] ?? null,
            WpStub::$meta[$support][Meta::SUPPORT_AFTER_DECISION] ?? null]);
        self::assertSame(['1', null, null], [WpStub::$comments[$plain]['comment_approved'],
            WpStub::$meta[$plain][Meta::SUPPORT] ?? null, WpStub::$meta[$plain][Meta::SUPPORT_AFTER_DECISION] ?? null]);
    }

    /**
     * @return array<string,array{0:string,1:int}> The mock's key-store `503`s and their waits.
     */
    public static function keyStoreRefusals(): array
    {
        return [
            'the key is being restored'       => ['klucz_odtwarzany', 300],
            'the key store is not reconciled' => ['magazyn_kluczy_nieuzgodniony', 300],
            'the key store is unavailable'    => ['magazyn_niedostepny', 30],
        ];
    }

    /**
     * Shared rule F11 over HTTP: the mock refuses with a key-store `503`; the comment waits,
     * goes again with the same key after the gateway's wait and gets its verdict.
     *
     * @dataProvider keyStoreRefusals
     */
    public function testAKeyStore503OfTheMockIsWaitedOutAndTheSameKeyIsAccepted(string $code, int $wait): void
    {
        $offset = 0;
        [$mock, $state, $env] = $this->start([], static function () use (&$offset): int {
            return time() + $offset;
        });
        $forced = true;
        add_filter('http_request_args', static function (array $args) use (&$forced, $code): array {
            if ($forced) {
                $args['headers']['X-Minos-Mock-Error'] = $code;
            }
            return $args;
        });
        $before = time();
        $id = WpStub::postComment(['comment_content' => 'Komentarz testowy w czasie awarii magazynu kluczy.']);

        self::assertSame(503, $this->lastAnswerStatus($id));
        self::assertSame(Meta::PENDING, WpStub::$meta[$id][Meta::STATUS]);
        self::assertGreaterThanOrEqual($before + $wait, (int)WpStub::$meta[$id][Meta::RETRY_AT]);
        self::assertLessThanOrEqual(time() + $wait, (int)WpStub::$meta[$id][Meta::RETRY_AT]);
        self::assertArrayNotHasKey(Log::CONFIG_ERROR_OPTION, WpStub::$options);
        self::assertSame(self::KEY, WpStub::$options[Settings::KEY_OPTION]);

        $forced = false;
        $offset = $wait + 1;
        do_action(Submission::HOOK_RETRY, $id);

        self::assertCount(2, WpStub::$requests);
        self::assertSame(self::KEY, WpStub::$requests[1]['args']['headers']['X-Gateway-Key']);
        self::assertNotSame('', WpStub::$meta[$id][Meta::SUBMITTED_AT] ?? '', 'the mock took it');
        WpStub::save($state);
        $this->worker($mock, $env);
        WpStub::load($state);
        self::assertSame(['1', 'bezpieczne'],
            [WpStub::$comments[$id]['comment_approved'], WpStub::$meta[$id][Meta::STATUS] ?? null]);
    }

    /**
     * Shared rules R1-R3 and R6 over HTTP: without the consent the mock counts the report and
     * gets no text; with it the review holds the assessed text; the consent switched off
     * empties the review.
     */
    public function testTheTextReachesTheReviewOnlyWithTheConsentAndLeavesItWithTheConsent(): void
    {
        [$mock, $state, $env] = $this->start([]);
        $ids = $this->blockedComments(2, $mock, $env, $state);

        wp_set_comment_status($ids[0], 'approve');
        do_action(ReportSender::HOOK);
        self::assertSame(['zliczone' => true, 'przekazanie' => 'bez_tresci'], $this->lastBody);
        self::assertSame([], $this->review());

        $this->consent(true);
        wp_set_comment_status($ids[1], 'approve');
        do_action(ReportSender::HOOK);
        self::assertSame(['zliczone' => true, 'przekazanie' => 'przekazane'], $this->lastBody);
        self::assertSame(['wp:' . $ids[1] => 'Komentarz testowy 1 [minos:blokuj] [minos:kategoria=spam]'], $this->review());
        self::assertSame([], (new ReportQueue(new Platform()))->reports());

        $this->consent(false);
        do_action(ReportSender::HOOK);
        self::assertSame(['wycofano' => true], $this->lastBody);
        self::assertSame([], $this->review());
        self::assertSame([], (new ReportQueue(new Platform()))->relayed());
    }

    /**
     * @return array<string,array{0:string}> The mock's refusals of a report worth a resend.
     */
    public static function reportRefusals(): array
    {
        return ['the relay failed' => ['przekazanie_nieudane'], 'the pool is spent' => ['limit_zgloszen_klucza'],
            'the counters failed' => ['licznik_niedostepny'], 'the key is being restored' => ['klucz_odtwarzany']];
    }

    /**
     * Shared rule R4 over HTTP.
     *
     * @dataProvider reportRefusals
     */
    public function testAReportTheMockDidNotCountIsSentAgain(string $code): void
    {
        $offset = 0;
        [$mock, $state, $env] = $this->start([], static function () use (&$offset): int {
            return time() + $offset;
        });
        [$id] = $this->blockedComments(1, $mock, $env, $state);
        $this->consent(true);
        wp_set_comment_status($id, 'approve');
        $this->force = $code;
        do_action(ReportSender::HOOK);
        self::assertSame($code, $this->lastBody['blad']['kod'] ?? null);
        self::assertSame([], $this->review());

        $this->force = null;
        $offset = 3601;
        do_action(ReportSender::HOOK);
        self::assertSame(['wp:' . $id], array_keys($this->review()));
    }

    /**
     * @return array<string,array{0:string}> The mock's refusals of a withdrawal.
     */
    public static function withdrawalRefusals(): array
    {
        return ['the review did not confirm' => ['wycofanie_nieudane'], 'the relay is not configured' => ['wycofanie_niedostepne'],
            'the pool is spent' => ['limit_wycofan_klucza'], 'the key store is unavailable' => ['magazyn_niedostepny'],
            'an unknown key' => ['brak_klucza']];
    }

    /**
     * Shared rule R6 over HTTP, with moderation switched off (F3).
     *
     * @dataProvider withdrawalRefusals
     */
    public function testAWithdrawalTheMockRefusesIsKeptUntilItConfirms(string $code): void
    {
        $offset = 0;
        [$mock, $state, $env] = $this->start([], static function () use (&$offset): int {
            return time() + $offset;
        });
        [$id] = $this->blockedComments(1, $mock, $env, $state);
        $this->consent(true);
        wp_set_comment_status($id, 'approve');
        do_action(ReportSender::HOOK);
        self::assertCount(1, $this->review());
        update_option(Settings::OPTION, ['enabled' => false, 'report_consent' => false] + get_option(Settings::OPTION));

        $this->force = $code;
        do_action(ReportSender::HOOK);
        self::assertSame($code, $this->lastBody['blad']['kod'] ?? null);
        self::assertCount(1, $this->review(), 'the consent still stands at the review');

        $this->force = null;
        $offset = 3601;
        do_action(ReportSender::HOOK);
        self::assertSame([], $this->review());
    }

    /** Shared rule R7 over HTTP: the review is empty before the key and the queue go. */
    public function testDeletingThePluginEmptiesTheReview(): void
    {
        [$mock, $state, $env] = $this->start([]);
        [$id] = $this->blockedComments(1, $mock, $env, $state);
        $this->consent(true);
        wp_set_comment_status($id, 'approve');
        do_action(ReportSender::HOOK);
        self::assertCount(1, $this->review());

        Uninstaller::run(new Platform());

        self::assertSame([], $this->review());
        self::assertSame([], WpStub::$options);
        self::assertSame([], WpStub::$mails);
    }

    /**
     * Comments the mock blocked, with a moderator signed in after it. Every request after
     * that is seen: the mock's last answer, and the refusal a test forces.
     *
     * @param int                  $count How many.
     * @param string               $mock  The mock's directory.
     * @param array<string,string> $env   The mock's variables.
     * @param string               $state The site's state file.
     * @return array<int,int> The comments.
     */
    private function blockedComments(int $count, string $mock, array $env, string $state): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = WpStub::postComment(['comment_content' => "Komentarz testowy {$i} [minos:blokuj] [minos:kategoria=spam]"]);
        }
        WpStub::save($state);
        $this->worker($mock, $env);
        WpStub::load($state);
        foreach ($ids as $id) {
            self::assertSame('zablokowane', WpStub::$meta[$id][Meta::STATUS] ?? null);
        }
        WpStub::$userCaps[7] = ['moderate_comments'];
        WpStub::$currentUser = 7;
        add_filter('http_request_args', function (array $args): array {
            if ($this->force !== null) {
                $args['headers']['X-Minos-Mock-Error'] = $this->force;
            }
            return $args;
        });
        add_filter('http_response', function (array $response): array {
            $this->lastBody = (array)json_decode($response['body'], true);
            return $response;
        });
        return $ids;
    }

    /** Switches the consent as the settings form does: through `update_option`. */
    private function consent(bool $on): void
    {
        update_option(Settings::OPTION, ['report_consent' => $on] + get_option(Settings::OPTION));
        self::assertSame($on, get_option(Settings::OPTION)['report_consent']);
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
     * Starts the stand-in site and the mock gateway, and hooks the plugin into this process
     * with the mock as its gateway.
     *
     * @param array<string,string> $mockEnv More variables for the mock.
     * @param callable|null        $clock   The plugin's clock in this process (`time()`).
     * @return array{0:string,1:string,2:array<string,string>} The mock's directory, the site
     *     state file and the mock's variables.
     */
    private function start(array $mockEnv, ?callable $clock = null): array
    {
        $mock = self::mockDirectory();
        $state = $this->dir . '/state.json';
        $sitePort = $this->serve(__DIR__ . '/fixtures', 'site.php', ['MINOS_SITE_STATE' => $state]);
        $env = $mockEnv + [
            'MINOS_MOCK_WEBHOOK_URL'    => "http://127.0.0.1:{$sitePort}/wp-json/minos/v1/webhook",
            'MINOS_MOCK_WEBHOOK_SECRET' => self::SECRET,
            'MINOS_MOCK_KEY'            => self::KEY,
            'MINOS_MOCK_DATA_DIR'       => $this->dir . '/mock',
            'MINOS_MOCK_DELAY_S'        => '0',
        ];
        $mockPort = $this->serve($mock . '/public', null, $env);

        WpStub::$options[Settings::OPTION] = ['enabled' => true, 'gateway_url' => "http://127.0.0.1:{$mockPort}",
            'failure_mode' => Settings::FAIL_CLOSED, 'blocked_mode' => Settings::HOLD] + Settings::defaults();
        WpStub::$options[Settings::KEY_OPTION] = self::KEY;
        WpStub::$options[Settings::SECRET_OPTION] = self::SECRET;
        WpStub::$network = true;
        (new Plugin(new Platform($clock)))->hook(__DIR__ . '/../../minos-moderation.php');
        return [$mock, $state, $env];
    }

    /**
     * The HTTP status the plugin logged for a comment's last failed request.
     *
     * @param int $id The comment.
     * @return int|null The status.
     */
    private function lastAnswerStatus(int $id): ?int
    {
        $status = null;
        foreach (WpStub::$options[Log::OPTION] ?? [] as $entry) {
            if (($entry['comment'] ?? null) === $id) {
                $status = $entry['http'];
            }
        }
        return $status;
    }

    /**
     * The masked comment, as a property of what was sent: published only as the sent text
     * with characters turned into `█` (the same length, nothing else changed); a masked text
     * of any other shape holds the comment, with the mask kept for the moderator. Which of
     * the two happens depends on the mock the client library bundles.
     *
     * @param int    $id       The comment.
     * @param string $original Its content.
     */
    private function assertTheMaskIsPublishedOnlyWhenItFits(int $id, string $original): void
    {
        $sent = null;
        foreach (WpStub::$requests as $request) {
            foreach (json_decode($request['args']['body'], true)['elementy'] as $item) {
                if ($item['id'] === 'wp:' . $id) {
                    $sent = $item['tekst'];
                }
            }
        }
        self::assertIsString($sent, 'the censored comment was sent');
        self::assertSame('ocenzurowane', WpStub::$meta[$id][Meta::STATUS] ?? null);
        $content = WpStub::$comments[$id]['comment_content'];
        if (WpStub::$comments[$id]['comment_approved'] === '1') {
            $published = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            self::assertSame(mb_strlen($sent, 'UTF-8'), mb_strlen($published, 'UTF-8'));
            self::assertTrue(self::onlyMasked($sent, $published), $published);
            self::assertNotSame($sent, $published, 'something was masked');
            self::assertSame($original, WpStub::$meta[$id][Meta::ORIGINAL]);
            return;
        }
        $mask = WpStub::$meta[$id][Meta::MASKED] ?? null;
        self::assertIsString($mask, 'a held censored comment keeps the mask');
        self::assertFalse(self::onlyMasked($sent, $mask), 'held although the mask fits: ' . $mask);
        self::assertSame('0', WpStub::$comments[$id]['comment_approved']);
        self::assertSame($original, $content);
    }

    /**
     * Whether a text is the sent text with some characters turned into `█`, and nothing else
     * changed (the test's own reading, independent of the plugin's).
     */
    private static function onlyMasked(string $sent, string $masked): bool
    {
        $a = preg_split('//u', $sent, -1, PREG_SPLIT_NO_EMPTY);
        $b = preg_split('//u', $masked, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($a) || !is_array($b) || count($a) !== count($b)) {
            return false;
        }
        foreach ($b as $i => $char) {
            if ($char !== $a[$i] && $char !== '█') {
                return false;
            }
        }
        return true;
    }

    /**
     * The mock gateway bundled with the client library. It is part of the dependency, so a
     * missing one is a broken install, not a reason to skip.
     */
    private static function mockDirectory(): string
    {
        $dir = __DIR__ . '/../../vendor/minos-moderation/client-php/mock-gateway';
        self::assertFileExists($dir . '/public/index.php', 'run composer install');
        self::assertFileExists($dir . '/bin/worker.php', 'run composer install');
        return $dir;
    }

    /**
     * One pass of the mock's delivery worker.
     *
     * @param array<string,string> $env The mock's variables.
     */
    private function worker(string $mock, array $env): void
    {
        $process = proc_open([PHP_BINARY, $mock . '/bin/worker.php', '--once'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv() + $env);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string)$output);
    }

    /**
     * Starts PHP's built-in server and waits until it answers.
     *
     * @param array<string,string> $env Variables for the server.
     * @return int The port.
     */
    private function serve(string $docroot, ?string $router, array $env): int
    {
        for ($try = 0; $try < 5; $try++) {
            $port = random_int(20000, 40000);
            $command = [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $docroot];
            if ($router !== null) {
                $command[] = $docroot . '/' . $router;
            }
            // An array, not a string: a string runs through `sh -c`, and terminating the
            // shell would leave PHP's server running.
            $server = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes, null, getenv() + $env);
            self::assertIsResource($server);
            for ($wait = 0; $wait < 50; $wait++) {
                $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
                if ($socket !== false) {
                    fclose($socket);
                    $this->servers[] = [$server, $port];
                    return $port;
                }
                usleep(100000);
            }
            proc_terminate($server);
            proc_close($server);
        }
        self::fail('the built-in server did not start');
    }
}
