<?php

declare(strict_types=1);

namespace ReBuji\Tests;

use Closure;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Tests\Support\TemporaryDirectory;
use RuntimeException;

/**
 * @author shimomo
 */
final class PhpVersionTest extends TestCase
{
    #[Test]
    public function turnsAwayAPhpOlderThan83(): void
    {
        $check = require dirname(__DIR__) . '/src/php-version.php';
        $this->assertInstanceOf(Closure::class, $check);

        $this->assertSame('Re:無事 には PHP 8.3 以上が必要です（今は 8.2.29）。サーバーの管理画面で PHP の版を変えてください。', $check(80229, '8.2.29', false));
        $this->assertSame(
            'Re:無事 には PHP 8.3 以上が必要です（今は 5.6.40）。cron に登録したコマンドで、PHP 8.3 以上の php を指定してください（場所はサーバーによって違います。さくらのレンタルサーバでは /usr/local/php/8.3/bin/php）。',
            $check(50640, '5.6.40', true),
        );
        $this->assertNull($check(80300, '8.3.0', false));
        $this->assertNull($check(80300, '8.3.0', true));
        $this->assertNull($check(PHP_VERSION_ID, PHP_VERSION, true));
    }

    #[Test]
    public function answersTheTwoArgumentsOfAnOlderEntryPoint(): void
    {
        // v0.1.5's public/index.php and bin/cron.php pass two arguments. During an upgrade, or where public/index.php
        // was not copied again, they meet this file.
        $check = require dirname(__DIR__) . '/src/php-version.php';
        $this->assertInstanceOf(Closure::class, $check);

        $this->assertSame('Re:無事 には PHP 8.3 以上が必要です（今は 8.2.29）。サーバーの管理画面で PHP の版を変えてください。', $check(80229, '8.2.29'));
        $this->assertNull($check(PHP_VERSION_ID, PHP_VERSION));
    }

    #[Test]
    public function checksBeforeLoadingTheApp(): void
    {
        foreach (['public/index.php', 'bin/cron.php'] as $file) {
            $code = (string) file_get_contents(dirname(__DIR__) . '/' . $file);
            $check = strpos($code, '/src/php-version.php');
            $autoload = strpos($code, '/vendor/autoload.php');

            $this->assertNotFalse($check, $file);
            $this->assertNotFalse($autoload, $file);
            $this->assertLessThan($autoload, $check, $file);
        }
    }

    #[Test]
    public function tellsEachEntryPointItsOwnFix(): void
    {
        $root = TemporaryDirectory::create();
        $www = TemporaryDirectory::create();
        $app = dirname(__DIR__);

        try {
            mkdir($root . '/public');
            mkdir($root . '/bin');
            mkdir($root . '/src');
            copy($app . '/public/index.php', $root . '/public/index.php');
            copy($app . '/bin/cron.php', $root . '/bin/cron.php');
            // Turns away whatever PHP runs the test, and says which entry point asked.
            file_put_contents($root . '/src/php-version.php', "<?php\n\nreturn static fn(int \$versionId, string \$version, bool \$cron): string => \$cron ? '[cron]' : '[web]';\n");
            // Only public/ in the document root, pointing at the app with rebuji-root.php.
            copy($app . '/public/index.php', $www . '/index.php');
            file_put_contents($www . '/rebuji-root.php', "<?php return '" . $root . "';\n");

            $this->assertSame([0, '[web]'], self::runFile($root . '/public/index.php'));
            $this->assertSame([1, '[cron]'], self::runFile($root . '/bin/cron.php'));
            $this->assertSame([0, '[web]'], self::runFile($www . '/index.php'));
        } finally {
            TemporaryDirectory::remove($root);
            TemporaryDirectory::remove($www);
        }
    }

    #[Test]
    public function answersTheWebWithAPlain500(): void
    {
        $root = TemporaryDirectory::create();
        $server = null;

        try {
            mkdir($root . '/public');
            mkdir($root . '/src');
            copy(dirname(__DIR__) . '/public/index.php', $root . '/public/index.php');
            file_put_contents($root . '/src/php-version.php', "<?php\n\nreturn static fn(int \$versionId, string \$version, bool \$cron): string => 'PHP 8.3 以上が必要です';\n");
            [$server, $address] = self::serve($root . '/public');
            $page = fopen('http://' . $address . '/', 'r', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
            assert(is_resource($page));
            $body = stream_get_contents($page);
            $headers = stream_get_meta_data($page)['wrapper_data'] ?? null;
            $this->assertIsArray($headers);

            // 500, so no monitor or search engine takes it for the site; plain, so the words show without HTML.
            $this->assertStringContainsString(' 500 ', (string) $headers[0]);
            $this->assertContains('content-type: text/plain; charset=utf-8', array_map(static fn(mixed $header): string => strtolower((string) $header), $headers));
            $this->assertSame("PHP 8.3 以上が必要です\n", $body);
        } finally {
            if (is_resource($server)) {
                proc_terminate($server);
                proc_close($server);
            }

            TemporaryDirectory::remove($root);
        }
    }

    /**
     * PHP's own web server on $directory, and its address. Given port 0, PHP 8.3 does not say which port it took, so a
     * free one is looked up first; when another process takes it in between, another one is tried.
     *
     * @return array{resource, string}
     */
    private static function serve(string $directory): array
    {
        for ($try = 0; $try < 5; $try++) {
            $free = stream_socket_server('tcp://127.0.0.1:0');
            assert(is_resource($free));
            $address = (string) stream_socket_get_name($free, false);
            fclose($free);
            $server = proc_open([PHP_BINARY, '-S', $address, '-t', $directory], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
            assert(is_resource($server));
            $said = (string) fgets($pipes[2]);

            // It listens before it says so.
            if (str_contains($said, '(http://' . $address . ') started')) {
                return [$server, $address];
            }

            proc_terminate($server);
            proc_close($server);
        }

        throw new RuntimeException('PHP\'s web server did not start: ' . $said);
    }

    /**
     * Runs a file as its own PHP process, as cron (no REQUEST_METHOD) would.
     *
     * @return array{int, string} the exit code, and stdout and stderr together, trimmed
     */
    private static function runFile(string $file): array
    {
        $environment = array_filter(getenv(), static fn(int|string $key): bool => $key !== 'REQUEST_METHOD', ARRAY_FILTER_USE_KEY);
        $process = proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, dirname($file), $environment);
        assert(is_resource($process));
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), trim($output)];
    }
}
