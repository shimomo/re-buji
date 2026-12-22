<?php

declare(strict_types=1);

namespace ReBuji\Tests\Support;

use RuntimeException;

/**
 * A port of this machine that refuses every connection at once: held by a socket that never listens, so the system gives
 * it to no other process that asks for a free one while this object lives.
 *
 * @author shimomo
 */
final class ClosedPort
{
    /** @var resource */
    private $socket;

    public function __construct()
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage, STREAM_SERVER_BIND);

        if ($socket === false) {
            throw new RuntimeException('Cannot take a port: ' . $errorMessage);
        }

        $this->socket = $socket;
    }

    public function port(): int
    {
        $name = (string) stream_socket_get_name($this->socket, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
