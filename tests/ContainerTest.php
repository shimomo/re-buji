<?php

declare(strict_types=1);

namespace ReBuji\Tests;

use DateTimeImmutable;
use JmaXml\Feed\FeedType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use ReBuji\Config\Config;
use ReBuji\Config\Environment;
use ReBuji\Container;
use ReBuji\Database\Database;
use ReBuji\Feed\FeedJob;
use ReBuji\Http\NativeSession;
use ReBuji\Http\ProxiedHttps;
use ReBuji\Http\Session;
use ReBuji\Mail\MailSender;
use ReBuji\Mail\SmtpMailSender;
use ReBuji\Paths;
use ReBuji\Tests\Support\FakeJmaServer;
use ReBuji\Tests\Support\FrozenClock;
use ReBuji\Tests\Support\TemporaryDirectory;
use ReBuji\Tests\Support\TestApp;
use ReflectionProperty;

/**
 * @author shimomo
 */
final class ContainerTest extends TestCase
{
    #[Test]
    public function givesCronLongerThanAPageToWaitOnTheMailServer(): void
    {
        [, , $root] = TestApp::installed();

        try {
            $page = Container::build(new Paths($root))->get(MailSender::class);
            $cron = Container::forCron(new Paths($root))->get(MailSender::class);

            $this->assertInstanceOf(SmtpMailSender::class, $page);
            $this->assertInstanceOf(SmtpMailSender::class, $cron);
            $this->assertSame(15, $page->timeoutSeconds);
            $this->assertSame(60, $cron->timeoutSeconds);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function trustsRebujiHttpsOnlyInDocker(): void
    {
        $this->assertTrue(self::secureSession(['REBUJI_ENV_CONFIG' => '1', 'REBUJI_HTTPS' => '1']));
        $this->assertFalse(self::secureSession(['REBUJI_HTTPS' => '1']));
        $this->assertFalse(self::secureSession(['REBUJI_ENV_CONFIG' => '1']));
    }

    #[Test]
    public function scopesTheSessionCookieToTheBasePath(): void
    {
        // '/re-buji/', not '/re-buji': the cookie must not also go to /re-buji-old or the like.
        $this->assertSame('/re-buji/', self::cookiePath('/re-buji'));
        $this->assertSame('/', self::cookiePath(''));
    }

    /**
     * The path the session cookie is given, for a copy at $basePath.
     */
    private static function cookiePath(string $basePath): string
    {
        $root = TemporaryDirectory::create();

        try {
            $session = Container::build(new Paths($root), ['basePath' => $basePath])->get(Session::class);
            assert($session instanceof NativeSession);

            return (string) (new ReflectionProperty(NativeSession::class, 'cookiePath'))->getValue($session);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function treatsRequestsAsHttpsOnlyBehindTheDockerProxy(): void
    {
        $this->assertTrue(self::proxiedHttps(['REBUJI_ENV_CONFIG' => '1', 'REBUJI_HTTPS' => '1']));
        $this->assertFalse(self::proxiedHttps(['REBUJI_HTTPS' => '1']));
        $this->assertFalse(self::proxiedHttps(['REBUJI_ENV_CONFIG' => '1']));
    }

    /**
     * Whether the app treats plain HTTP requests as https.
     *
     * @param array<string, string> $vars
     */
    private static function proxiedHttps(array $vars): bool
    {
        $root = TemporaryDirectory::create();

        try {
            $middleware = Container::build(new Paths($root), [Environment::class => new Environment($vars)])->get(ProxiedHttps::class);
            assert($middleware instanceof ProxiedHttps);

            return (bool) (new ReflectionProperty(ProxiedHttps::class, 'behindProxy'))->getValue($middleware);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    /**
     * Whether the session cookie is marked Secure, on a plain HTTP request.
     *
     * @param array<string, string> $vars
     */
    private static function secureSession(array $vars): bool
    {
        $root = TemporaryDirectory::create();
        $https = $_SERVER['HTTPS'] ?? null;
        unset($_SERVER['HTTPS']);

        try {
            $session = Container::build(new Paths($root), [Environment::class => new Environment($vars)])->get(Session::class);
            assert($session instanceof NativeSession);

            return (bool) (new ReflectionProperty(NativeSession::class, 'secure'))->getValue($session);
        } finally {
            if ($https !== null) {
                $_SERVER['HTTPS'] = $https;
            }

            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function savesWhatTheFeedClientSawThroughTheFeedJob(): void
    {
        $server = new FakeJmaServer();
        $now = new DateTimeImmutable('2009-08-10T20:12:00Z');
        [, $container, $root] = TestApp::installed([ClientInterface::class => $server, ClockInterface::class => new FrozenClock($now)]);

        try {
            $entry = [['url' => FakeJmaServer::telegramUrl('20090810200900', 'VXSE51')]];
            $server->serve(FeedType::EarthquakeVolcano->highFrequencyUrl(), FakeJmaServer::feed('2009-08-10T20:12:00Z', $entry));
            $server->serve(FeedType::EarthquakeVolcano->longTermUrl(), FakeJmaServer::feed('2009-08-10T20:12:00Z', $entry));
            $job = $container->get(FeedJob::class);
            $db = $container->get(Database::class);
            $this->assertInstanceOf(FeedJob::class, $job);
            $this->assertInstanceOf(Database::class, $db);

            // The first run returns no telegram and only marks the one it saw.
            $job->run($now);

            $this->assertSame(2, (int) $db->fetchValue('SELECT COUNT(*) FROM feed_states'));
            $this->assertSame(1, (int) $db->fetchValue('SELECT COUNT(*) FROM feed_seen'));
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function readsTheDatabaseFromTheEnvironment(): void
    {
        $root = TestApp::root(new Config(['installed_at' => '2026-01-01 00:00:00']));

        try {
            $container = Container::build(new Paths($root), [Environment::class => new Environment(['REBUJI_ENV_CONFIG' => '1'])]);

            $this->assertInstanceOf(Database::class, $container->get(Database::class));
            $this->assertFileExists($root . '/storage/database.sqlite');
        } finally {
            TemporaryDirectory::remove($root);
        }
    }
}
