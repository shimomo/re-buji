<?php

declare(strict_types=1);

namespace ReBuji\Tests\Http;

use Nyholm\Psr7\Response;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReBuji\Http\ProxiedHttps;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Uri;

/**
 * @author shimomo
 */
final class ProxiedHttpsTest extends TestCase
{
    #[Test]
    public function makesARequestHttpsOnlyBehindTheProxy(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://anpi.example.jp/re-buji/');

        $this->assertSame('https://anpi.example.jp/re-buji/', self::seen(new ProxiedHttps(true), $request));
        $this->assertSame('http://anpi.example.jp/re-buji/', self::seen(new ProxiedHttps(false), $request));
    }

    #[Test]
    public function dropsThePortThePlainRequestCameOn(): void
    {
        $factory = new ServerRequestFactory();
        // As Slim builds a request from the server's globals: the port is SERVER_PORT (80 here) when Host has none.
        $standard = new Uri('http', 'anpi.example.jp', 80, '/re-buji/');
        $other = new Uri('http', 'anpi.example.jp', 8443, '/re-buji/');

        $this->assertSame('https://anpi.example.jp/re-buji/', self::seen(new ProxiedHttps(true), $factory->createServerRequest('GET', $standard)));
        $this->assertSame('https://anpi.example.jp:8443/re-buji/', self::seen(new ProxiedHttps(true), $factory->createServerRequest('GET', $other)));
    }

    /**
     * The URI of the request the next handler is given.
     */
    private static function seen(ProxiedHttps $middleware, ServerRequestInterface $request): string
    {
        $handler = new class () implements RequestHandlerInterface {
            public string $uri = '';

            #[Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->uri = (string) $request->getUri();

                return new Response();
            }
        };
        $middleware->process($request, $handler);

        return $handler->uri;
    }
}
