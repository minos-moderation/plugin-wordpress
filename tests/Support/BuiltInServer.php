<?php

declare(strict_types=1);

namespace Minos\WordPress\Tests\Support;

/**
 * PHP's built-in server on a free port, for the mock gateway and the stand-in sites.
 *
 * A port that answers proves nothing: another test run may have taken it a moment before, and
 * would then get this run's deliveries. The server itself says when it listens, and exits when
 * the port is taken, so only its own word counts.
 */
final class BuiltInServer
{
    /**
     * Starts the server and waits until it says that it listens.
     *
     * @param string               $docroot The document root.
     * @param string|null          $router  A router script in it.
     * @param array<string,string> $env     Variables for the server.
     * @param string               $log     An existing directory for the server's output.
     * @param (callable():int)|null $port   Picks a port to try; a random one by default.
     * @return array{0:resource,1:int} The process and its port.
     * @throws \RuntimeException When none of five ports would do.
     */
    public static function start(string $docroot, ?string $router, array $env, string $log, ?callable $port = null): array
    {
        for ($try = 0; $try < 5; $try++) {
            $at = $port !== null ? $port() : random_int(20000, 40000);
            $command = [PHP_BINARY, '-S', "127.0.0.1:{$at}", '-t', $docroot];
            if ($router !== null) {
                $command[] = $docroot . '/' . $router;
            }
            $output = $log . '/server-' . $at . '-' . bin2hex(random_bytes(4)) . '.log';
            // An array, not a string: a string runs through `sh -c`, and terminating the
            // shell would leave PHP's server running.
            $server = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', $output, 'w']],
                $pipes, null, getenv() + $env);
            if (!is_resource($server)) {
                throw new \RuntimeException('the built-in server was not started');
            }
            for ($wait = 0; $wait < 100; $wait++) {
                if (strpos((string)file_get_contents($output), "(http://127.0.0.1:{$at}) started") !== false) {
                    return [$server, $at];
                }
                if (!proc_get_status($server)['running']) {
                    break; // the port is taken
                }
                usleep(50000);
            }
            proc_terminate($server);
            proc_close($server);
        }
        throw new \RuntimeException('the built-in server did not start');
    }
}
