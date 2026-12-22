<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Integration;

use Minos\WordPress\Log;
use Minos\WordPress\Meta;
use Minos\WordPress\Settings;
use Minos\WordPress\Submission;
use Minos\WordPress\Sweeper;

/**
 * Shared rule F11 on a real WordPress, against the mock gateway: a key-store `503` leaves the
 * comment pending and the key stored, and the same key sends it after the wait.
 */
final class KeyStoreTest extends IntegrationTestCase
{
    public function testAKeyStore503IsWaitedOutAndTheSameKeySendsTheCommentAgain(): void
    {
        $this->startGateway();
        $forced = static function (array $args): array {
            $args['headers']['X-Minos-Mock-Error'] = 'klucz_odtwarzany';
            return $args;
        };
        add_filter('http_request_args', $forced);
        $before = time();
        $id = $this->post('Komentarz w czasie odtwarzania klucza.');

        self::assertSame(Meta::PENDING, self::stored($id, Meta::STATUS));
        self::assertSame('0', self::row($id)['comment_approved']);
        self::assertGreaterThanOrEqual($before + 300, (int)self::stored($id, Meta::RETRY_AT));
        self::assertSame(self::KEY, get_option(Settings::KEY_OPTION));
        self::assertNull(get_option(Log::CONFIG_ERROR_OPTION, null), 'no configuration error');
        self::assertSame('klucz_odtwarzany', get_option(Log::PAUSE_OPTION)['code'] ?? null);

        remove_filter('http_request_args', $forced);
        // The wait has passed: the pause and the retry are due.
        self::age($id, 301);
        $pause = get_option(Log::PAUSE_OPTION);
        update_option(Log::PAUSE_OPTION, ['until' => (int)$pause['until'] - 301] + $pause);
        do_action(Sweeper::HOOK);

        self::assertCount(2, $this->sent);
        self::assertSame(['wp:' . $id], array_column($this->sent[1]['elementy'], 'id'));
        self::assertNotNull(self::stored($id, Meta::SUBMITTED_AT), 'the mock took it');
        self::assertNull(self::stored($id, Meta::RETRY_AT));
    }
}
