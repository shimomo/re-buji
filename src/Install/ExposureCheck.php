<?php

declare(strict_types=1);

namespace ReBuji\Install;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use ReBuji\Paths;

/**
 * Requests private files through the copy's own URL. They are protected only if every one is refused (403) or missing
 * (404); any other answer, including a redirect or a server error, counts as exposed.
 *
 * A 404 proves nothing on its own, since a wrong URL or another server answers 404 too. So the check first asks the URL
 * for a random value it has just written to storage/ (/install/probe/{nonce}); unless that comes back, no file is
 * judged.
 *
 * @author shimomo
 */
final class ExposureCheck
{
    /**
     * Relative to the package root. They exist once the database step has run (vendor and src always do).
     */
    public const array PATHS = [
        'storage/config.php',
        'storage/database.sqlite',
        'storage/install-key.txt',
        'src/Version.php',
        'vendor/composer/installed.json',
        'bin/cron.php',
    ];

    public const string PROBE_FILE = 'install-probe.txt';

    private const string UNWRITABLE = '確かめるためのファイルを storage に書けません';

    public function __construct(private readonly ClientInterface $http, private readonly RequestFactoryInterface $requests, private readonly Paths $paths)
    {
        //
    }

    /**
     * @param string $publicUrl where the app answers; the probe goes here
     * @param ?string $packageUrl where the package root is served, when that is not $publicUrl
     * @param list<string> $files relative to the package root
     */
    public function check(string $publicUrl, ?string $packageUrl = null, array $files = self::PATHS): ExposureResult
    {
        $base = rtrim($packageUrl ?? $publicUrl, '/');
        $urls = array_map(static fn(string $file): string => $base . '/' . $file, $files);
        $probeFailure = $this->probe(rtrim($publicUrl, '/'));

        if ($probeFailure !== null) {
            return new ExposureResult([], $urls, [], $probeFailure);
        }

        return $this->files($base, $files);
    }

    /**
     * Requests the files under $base and judges them, without asking for the probe first.
     *
     * @param string $base where the package root is served
     * @param list<string> $files relative to the package root
     */
    public function files(string $base, array $files = self::PATHS): ExposureResult
    {
        $base = rtrim($base, '/');
        $exposed = [];
        $unreachable = [];
        $statuses = [];
        $locations = [];

        foreach ($files as $file) {
            $url = $base . '/' . $file;

            try {
                $response = $this->http->sendRequest($this->requests->createRequest('GET', $url));
            } catch (ClientExceptionInterface) {
                $unreachable[] = $url;

                continue;
            }

            $status = $response->getStatusCode();
            $statuses[$url] = $status;
            $location = self::location($response);

            // A redirect still stops the setup: where it leads may show the file, which is not followed.
            if ($location !== null) {
                $locations[$url] = $location;
            }

            if ($status !== 403 && $status !== 404) {
                $exposed[] = $url;
            }
        }

        return new ExposureResult($exposed, $unreachable, $statuses, null, $locations);
    }

    /**
     * The messages for the files the web could read.
     *
     * @return list<string>
     */
    public static function exposedErrors(ExposureResult $result): array
    {
        $errors = array_map(
            static fn(string $url): string => isset($result->locations[$url])
                ? 'ウェブから見えていないかを確かめられません（転送されました）：' . $url . '（状態 ' . ($result->statuses[$url] ?? 0) . '、転送先：' . $result->locations[$url] . '）'
                : 'ウェブから見えています：' . $url . '（状態 ' . ($result->statuses[$url] ?? 0) . '）',
            $result->exposed,
        );
        $errors[] = 'このサーバーでは .htaccess が効いていない可能性があります。サーバーの設定を確かめるか、公開ディレクトリの外に本体を置き、public/ の中身だけを公開する方法（docs/install.md）を使ってください。';

        return $errors;
    }

    /**
     * Asks the public URL for the console's probe: whether it reaches this copy, and what the web side of it sees.
     */
    public function reach(string $publicUrl): ProbeAnswer
    {
        try {
            $asked = $this->ask($publicUrl, '?from=console');
        } catch (ClientExceptionInterface $e) {
            return ProbeAnswer::unreachable($e->getMessage());
        }

        if ($asked === null) {
            return ProbeAnswer::unreachable(self::UNWRITABLE);
        }

        [$nonce, $response] = $asked;
        $status = $response->getStatusCode();
        $location = self::location($response);

        if ($location !== null) {
            return ProbeAnswer::redirected($location);
        }

        if ($status !== 200) {
            $detail = '状態 ' . $status;

            // Only a line of plain text is worth saying; another server's page is not even read.
            if (str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/plain')) {
                $line = trim(explode("\n", trim((string) $response->getBody()))[0]);

                if ($line !== '') {
                    $detail .= '：' . mb_substr($line, 0, 200);
                }
            }

            return ProbeAnswer::refused($detail);
        }

        $web = WebSide::fromAnswer((string) $response->getBody(), $nonce);

        return $web === null ? ProbeAnswer::refused('別の内容（状態 200）') : ProbeAnswer::reached($web);
    }

    /**
     * Returns why the URL did not reach this copy, or null when it did.
     */
    private function probe(string $publicUrl): ?string
    {
        try {
            $asked = $this->ask($publicUrl, '');
        } catch (ClientExceptionInterface $e) {
            return '接続できません：' . $e->getMessage();
        }

        if ($asked === null) {
            return self::UNWRITABLE;
        }

        [$nonce, $response] = $asked;
        $status = $response->getStatusCode();
        $location = self::location($response);

        // Where it was sent, so the person can type that URL (the screen cannot change the host, so it does not follow).
        if ($location !== null) {
            return '状態 ' . $status . '。転送先：' . ProbeRedirect::target($location, $publicUrl);
        }

        if ($status !== 200) {
            return '状態 ' . $status;
        }

        return hash_equals($nonce, trim((string) $response->getBody())) ? null : '別の内容（状態 200）';
    }

    /**
     * Writes a new nonce to storage/ for the probe, asks the public URL for it and removes the file again.
     *
     * @param string $query after the probe's path: '?from=console', or '' for the nonce alone
     *
     * @return array{string, ResponseInterface}|null the nonce and the answer, or null when the file cannot be written
     *
     * @throws ClientExceptionInterface when the request cannot be sent
     */
    private function ask(string $publicUrl, string $query): ?array
    {
        $nonce = bin2hex(random_bytes(16));
        $file = $this->paths->storage(self::PROBE_FILE);

        if (@file_put_contents($file, $nonce) === false) {
            return null;
        }

        try {
            return [$nonce, $this->http->sendRequest($this->requests->createRequest('GET', rtrim($publicUrl, '/') . '/install/probe/' . $nonce . $query))];
        } finally {
            @unlink($file);
        }
    }

    /**
     * Where the answer redirects, or null when it is not a redirect that names a place.
     */
    private static function location(ResponseInterface $response): ?string
    {
        $location = $response->getHeaderLine('Location');

        return in_array($response->getStatusCode(), [301, 302, 303, 307, 308], true) && $location !== '' ? $location : null;
    }
}
