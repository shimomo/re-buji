<?php

declare(strict_types=1);

namespace ReBuji\Http;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Behind the proxy overlay (compose.proxy.yaml), the proxy speaks HTTPS to the browser and passes plain HTTP to the
 * app; this makes such a request https again, so URLs built from it (the status URL, the setup's own URL) say https.
 * Only REBUJI_HTTPS with Docker's environment settings asks for it, as for the session cookie's Secure flag.
 *
 * @author shimomo
 */
final class ProxiedHttps implements MiddlewareInterface
{
    public function __construct(private readonly bool $behindProxy)
    {
        //
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $uri = $request->getUri();

        if ($this->behindProxy && $uri->getScheme() === 'http') {
            // The port as http showed it: null for 80, which https would otherwise show as a port of its own (:80).
            $request = $request->withUri($uri->withScheme('https')->withPort($uri->getPort()), true);
        }

        return $handler->handle($request);
    }
}
