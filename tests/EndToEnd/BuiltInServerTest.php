<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\EndToEnd;

use Minos\WordPress\Tests\Support\BuiltInServer;
use PHPUnit\Framework\TestCase;

/** The harness of the tests over HTTP talks to the server it started, and to no other. */
final class BuiltInServerTest extends TestCase
{
    public function testAPortAStrangerListensOnIsLeftForAnother(): void
    {
        $stranger = stream_socket_server('tcp://127.0.0.1:0');
        $free = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($stranger);
        self::assertIsResource($free);
        $ports = [self::port($stranger), self::port($free)];
        fclose($free);
        $dir = sys_get_temp_dir() . '/minos-wp-server-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $tried = 0;
        try {
            [$server, $port] = BuiltInServer::start($dir, null, [], $dir, static function () use ($ports, &$tried): int {
                return $ports[min($tried++, 1)];
            });
            proc_terminate($server);
            proc_close($server);
        } finally {
            fclose($stranger);
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }

        self::assertSame($ports[1], $port);
        self::assertSame(2, $tried);
    }

    /** @param resource $socket */
    private static function port($socket): int
    {
        return (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
    }
}
