<?php

declare(strict_types=1);

namespace ReBuji\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Tests\Support\TemporaryDirectory;
use ZipArchive;

/**
 * bin/install.sh is what a user downloads alone and runs in an SSH session. Every case runs it with Linux's sh (dash) in
 * an empty environment and a throwaway HOME whose name holds a space; nothing here reaches GitHub, and the zips are
 * built here. The copy's bin/console is a stub that prints the arguments it was handed. What runs is a copy of the script
 * that looks for the hosts' php below the temporary directory, so the ones this machine has decide nothing.
 *
 * @author shimomo
 */
final class InstallScriptTest extends TestCase
{
    #[Test]
    public function explainsBothLayoutsWithoutAPlace(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            [$status, $output] = $this->install($home, []);

            $this->assertSame(2, $status, $output);
            $this->assertStringContainsString('置き方を選んで、--public か --root を渡してください。', $output);
            $this->assertStringContainsString('  sh install.sh --public ~/www/anpi', $output);
            $this->assertStringContainsString('  sh install.sh --root ~/www/re-buji', $output);
            $this->assertDirectoryDoesNotExist($home . '/re-buji');
        });
    }

    #[Test]
    public function refusesAnInstalledRoot(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            self::copyOfRelease($home . '/re-buji');
            file_put_contents($home . '/re-buji/storage/config.php', "<?php\n\nreturn array (\n  'installed_at' => '2026-11-24T00:00:00Z',\n);\n");

            [$status, $output] = $this->install($home, ['--root', $home . '/re-buji']);

            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString($home . '/re-buji は設置を終えた Re:無事 です。上げるときは sh ' . $home . '/re-buji/bin/upgrade.sh を流してください。', $output);
        });
    }

    #[Test]
    public function refusesARootWithOtherFiles(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            mkdir($home . '/re-buji');
            file_put_contents($home . '/re-buji/notes.txt', 'x');

            [$status, $output] = $this->install($home, ['--root', $home . '/re-buji']);

            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString($home . '/re-buji は空ではありません（notes.txt）。', $output);
        });
    }

    #[Test]
    public function refusesAPublicDirectoryWithOtherFiles(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            mkdir($home . '/www/anpi', 0777, true);
            file_put_contents($home . '/www/anpi/index.html', 'x');

            [$status, $output] = $this->install($home, ['--public', $home . '/www/anpi']);

            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString('にほかのファイルがあります（index.html）', $output);
            $this->assertDirectoryDoesNotExist($home . '/re-buji');
        });
    }

    #[Test]
    public function refusesOverlappingPlaces(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            mkdir($home . '/www');

            [$status, $output] = $this->install($home, ['--root', $home . '/www/re-buji', '--public', $home . '/www/re-buji/public']);

            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString('重なっています', $output);
        });
    }

    #[Test]
    public function refusesPlacesInsideEachOtherWhenBothParentsAreThere(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            mkdir($home . '/www');

            foreach ([['www', 'www/anpi'], ['www/re-buji', 'www'], ['www/anpi', 'www/anpi']] as [$root, $public]) {
                [$status, $output] = $this->install($home, ['--root', $home . '/' . $root, '--public', $home . '/' . $public]);

                $this->assertSame(1, $status, $output);
                $this->assertStringContainsString('--root（' . $home . '/' . $root . '）と --public（' . $home . '/' . $public . '）が重なっています。別の場所にしてください。', $output);
            }

            $this->assertSame(['.', '..'], self::names($home . '/www'));
        });
    }

    #[Test]
    public function explainsHowToRunItWhenAnArgumentIsWrong(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            foreach ([['--root'], ['--public'], ['--url'], ['--config'], ['--version'], ['--zip'], ['--force'], ['re-buji'], ['-h'], ['--help']] as $arguments) {
                [$status, $output] = $this->install($home, $arguments);

                $this->assertSame(2, $status, $output);
                $this->assertSame('使い方：sh install.sh [--public DIR] [--root DIR] [--url URL] [--config FILE] [--version X.Y.Z] [--zip FILE]', $output);
            }
        });
    }

    #[Test]
    public function refusesAMissingParentAndAMissingConfig(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            [$status, $output] = $this->install($home, ['--root', $home . '/nowhere/re-buji']);

            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString($home . '/nowhere/re-buji の親のディレクトリがありません。', $output);

            [$status, $output] = $this->install($home, ['--root', $home . '/re-buji', '--config', $tmp . '/missing.env']);

            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString('設定ファイルがありません：' . $tmp . '/missing.env', $output);
            $this->assertDirectoryDoesNotExist($home . '/re-buji');
        });
    }

    #[Test]
    public function refusesAPhpOlderThan83AndDocker(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            file_put_contents($tmp . '/old-php', "#!/bin/sh\nexit 1\n");
            chmod($tmp . '/old-php', 0755);

            [$status, $output] = $this->install($home, ['--root', $home . '/re-buji'], ['PHP' => $tmp . '/old-php']);

            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString('は 8.3 以上のコマンドラインの php ではありません。', $output);

            [$status, $output] = $this->install($home, ['--root', $home . '/re-buji'], ['REBUJI_ENV_CONFIG' => '1']);

            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString('Docker では使いません', $output);
        });
    }

    #[Test]
    public function saysWhyWhenNoPhpIsFound(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            mkdir($tmp . '/empty-bin');
            symlink('/bin/sh', $tmp . '/empty-bin/sh');

            [$status, $output] = $this->install($home, ['--root', $home . '/re-buji'], ['PHP' => null, 'PATH' => $tmp . '/empty-bin']);

            $this->assertSame(1, $status, $output);
            // Nothing after it: it stops there.
            $this->assertSame('8.3 以上のコマンドラインの php が見つかりません。env PHP=/path/to/php sh install.sh … のように、php を渡してください。', $output);
        });
    }

    #[Test]
    public function picksTheNewestPhpWhereTheHostsKeepThem(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            self::copyOfRelease($home . '/re-buji');
            // The one on PATH is asked first, but a newer one kept elsewhere wins; one that is too old says nothing.
            self::phpThatSaysItIs('80301', $tmp . '/bin/php');
            self::phpThatSaysItIs('', $tmp . '/host/usr/local/php/8.2/bin/php');
            self::phpThatSaysItIs('80406', $tmp . '/host/usr/local/php/8.4/bin/php');
            $path = ['PHP' => null, 'PATH' => $tmp . '/bin:/usr/bin:/bin'];

            // Each place in turn has the newest.
            foreach (['usr/local/php/8.4' => 0, 'usr/bin/php8.5' => 80501, 'opt/alt/php85' => 80502] as $place => $id) {
                $php = $tmp . '/host/' . $place . match ($place) {
                    'usr/local/php/8.4' => '/bin/php',
                    'usr/bin/php8.5' => '',
                    default => '/usr/bin/php',
                };
                $id === 0 || self::phpThatSaysItIs((string) $id, $php);

                [$status, $output] = $this->install($home, ['--root', $home . '/re-buji'], $path);

                $this->assertSame(0, $status, $output);
                $this->assertStringContainsString('php：' . $php . '（', $output);
                $this->assertStringContainsString('"--php=' . $php . '"]', $output);
            }
        });
    }

    #[Test]
    public function saysWhyWhenHomeIsUnset(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            [$status, $output] = $this->install($home, ['--public', $tmp . '/anpi'], ['HOME' => null]);

            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString('HOME が設定されていないので、本体の場所を決められません。--root で渡してください。', $output);
            $this->assertStringNotContainsString('parameter not set', $output);
        });
    }

    #[Test]
    public function unpacksAZipAndHandsOverToTheConsole(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            mkdir($tmp . '/bin');
            symlink(PHP_BINARY, $tmp . '/bin/php');
            mkdir($home . '/www');
            file_put_contents($tmp . '/rebuji.env', "REBUJI_DB_DRIVER=sqlite\n");
            self::zipOfRelease($tmp . '/re-buji-9.9.9.zip', true);

            [$status, $output] = $this->install($home, [
                '--zip', $tmp . '/re-buji-9.9.9.zip',
                '--public', $home . '/www/anpi',
                '--url', 'https://example.jp/anpi',
                '--config', $tmp . '/rebuji.env',
            ], ['PHP' => null, 'PATH' => $tmp . '/bin:/usr/bin:/bin']);

            $this->assertSame(0, $status, $output);
            $this->assertStringContainsString('php：' . $tmp . '/bin/php（' . PHP_VERSION . '）を使います', $output);
            $this->assertStringContainsString('zip を使います：', $output);
            $this->assertStringContainsString('✓ ' . $home . '/re-buji に展開しました', $output);
            $this->assertStringContainsString(json_encode([
                'install',
                '--public=' . $home . '/www/anpi',
                '--url=https://example.jp/anpi',
                '--config=' . $tmp . '/rebuji.env',
                '--php=' . $tmp . '/bin/php',
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $output);
            $this->assertFileExists($home . '/re-buji/src/Version.php');
            $this->assertSame([], self::leftovers($home));
        });
    }

    #[Test]
    public function takesValuesAfterAnEqualsSign(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            mkdir($home . '/www');
            mkdir($home . '/apps');
            file_put_contents($tmp . '/rebuji.env', "REBUJI_DB_DRIVER=sqlite\n");
            self::zipOfRelease($tmp . '/re-buji-9.9.9.zip', true);

            [$status, $output] = $this->install($home, [
                '--zip=' . $tmp . '/re-buji-9.9.9.zip',
                '--root=' . $home . '/apps/re-buji',
                '--public=' . $home . '/www/anpi',
                '--url=https://example.jp/anpi',
                '--config=' . $tmp . '/rebuji.env',
            ]);

            $this->assertSame(0, $status, $output);
            $this->assertStringContainsString(json_encode([
                'install',
                '--public=' . $home . '/www/anpi',
                '--url=https://example.jp/anpi',
                '--config=' . $tmp . '/rebuji.env',
                '--php=' . PHP_BINARY,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $output);
            $this->assertFileExists($home . '/apps/re-buji/src/Version.php');
        });
    }

    #[Test]
    public function takesAVersionWithOrWithoutItsV(): void
    {
        foreach ([[], ['--version', '9.9.9'], ['--version', 'v9.9.9'], ['--version=9.9.9'], ['--version=v9.9.9']] as $arguments) {
            $this->inHome(function (string $tmp, string $home) use ($arguments): void {
                mkdir($tmp . '/bin');
                self::zipOfRelease($tmp . '/re-buji-9.9.9.zip', true);
                self::fakeGitHub($tmp . '/bin/curl', $tmp . '/re-buji-9.9.9.zip');

                [$status, $output] = $this->install($home, ['--root', $home . '/re-buji', ...$arguments], ['PATH' => $tmp . '/bin:/usr/bin:/bin']);

                $this->assertSame(0, $status, $output);
                $this->assertStringContainsString('Re:無事 9.9.9 を ' . $home . '/re-buji に入れます。', $output);
                $asked = file($tmp . '/bin/curl.log', FILE_IGNORE_NEW_LINES);
                $this->assertSame([
                    'https://api.github.com/repos/shimomo/re-buji/releases/' . ($arguments === [] ? 'latest' : 'tags/v9.9.9'),
                    'https://github.com/shimomo/re-buji/releases/download/v9.9.9/re-buji-9.9.9.zip',
                ], $asked);
            });
        }
    }

    #[Test]
    public function acceptsAnEmptyRootAndAPublicDirectoryThatPointsAtIt(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            mkdir($home . '/re-buji');
            mkdir($home . '/anpi');
            file_put_contents($home . '/anpi/rebuji-root.php', "<?php\n\nreturn " . var_export($home . '/re-buji', true) . ";\n");
            self::zipOfRelease($tmp . '/re-buji-9.9.9.zip', true);

            [$status, $output] = $this->install($home, ['--zip', $tmp . '/re-buji-9.9.9.zip', '--public', $home . '/anpi']);

            $this->assertSame(0, $status, $output);
            $this->assertFileExists($home . '/re-buji/src/Version.php');
            $this->assertSame([], self::leftovers($home));
        });
    }

    #[Test]
    public function startsOverInThePublicDirectoryAfterTheCopyWasDeleted(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            $public = $home . '/www/anpi';
            mkdir($public . '/assets', 0777, true);
            file_put_contents($public . '/.htaccess', 'RewriteEngine On');
            file_put_contents($public . '/assets/app.css', 'body {}');
            file_put_contents($public . '/index.php', '<?php');
            self::zipOfRelease($tmp . '/re-buji-9.9.9.zip', true);

            // A copy that is not there either, but is not this one, is still another copy's.
            file_put_contents($public . '/rebuji-root.php', "<?php\n\nreturn " . var_export($home . '/other', true) . ";\n");
            [$status, $output] = $this->install($home, ['--zip', $tmp . '/re-buji-9.9.9.zip', '--public', $public]);

            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString($public . ' にほかのファイルがあります', $output);
            $this->assertDirectoryDoesNotExist($home . '/re-buji');

            file_put_contents($public . '/rebuji-root.php', "<?php\n\nreturn " . var_export($home . '/re-buji', true) . ";\n");
            [$status, $output] = $this->install($home, ['--zip', $tmp . '/re-buji-9.9.9.zip', '--public', $public]);

            $this->assertSame(0, $status, $output);
            $this->assertStringContainsString(json_encode(
                ['install', '--public=' . $public, '--php=' . PHP_BINARY],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ), $output);
            $this->assertFileExists($home . '/re-buji/src/Version.php');
            $this->assertSame([], self::leftovers($home));
        });
    }

    #[Test]
    public function stopsAtAVersionWithoutTheInstallCommand(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            mkdir($home . '/www');
            self::zipOfRelease($tmp . '/re-buji-9.9.9.zip', false);

            [$status, $output] = $this->install($home, ['--zip', $tmp . '/re-buji-9.9.9.zip', '--public', $home . '/www/anpi']);

            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString('Re:無事 9.9.9 は install.sh で入れられません。0.4.0 以降を選んでください。', $output);
            $this->assertDirectoryDoesNotExist($home . '/re-buji');
            $this->assertSame([], self::leftovers($home));
        });
    }

    #[Test]
    public function continuesACopyThatIsNotInstalledWithoutDownloading(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            self::copyOfRelease($home . '/re-buji');
            self::fakeGitHub($tmp . '/bin/curl', null);

            [$status, $output] = $this->install($home, ['--root', $home . '/re-buji'], ['PATH' => $tmp . '/bin:/usr/bin:/bin']);

            $this->assertSame(0, $status, $output);
            $this->assertStringContainsString($home . '/re-buji の Re:無事 9.9.9 の設定を続けます。', $output);
            $this->assertStringContainsString('["install","--php=', $output);
            $this->assertFileDoesNotExist($tmp . '/bin/curl.log');
        });
    }

    #[Test]
    public function continuesTheCopyInTheHomeDirectoryWithoutAPlace(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            self::copyOfRelease($home . '/re-buji');
            self::fakeGitHub($tmp . '/bin/curl', null);

            [$status, $output] = $this->install($home, [], ['PATH' => $tmp . '/bin:/usr/bin:/bin']);

            $this->assertSame(0, $status, $output);
            $this->assertStringContainsString('設定を続けます', $output);
            $this->assertStringContainsString('["install","--php=', $output);
            $this->assertFileDoesNotExist($tmp . '/bin/curl.log');
        });
    }

    #[Test]
    public function passesOnTheConsolesExitStatus(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            self::copyOfRelease($home . '/re-buji');
            file_put_contents($home . '/re-buji/bin/console', '<?php echo json_encode(array_slice($argv, 1), JSON_UNESCAPED_SLASHES), "\n"; exit(3);');

            [$status, $output] = $this->install($home, ['--root', $home . '/re-buji']);

            $this->assertSame(3, $status, $output);
            $this->assertStringContainsString('["install","--php=' . PHP_BINARY . '"]', $output);
        });
    }

    #[Test]
    public function picksAPhpThatPrintsStartupWarnings(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            mkdir($tmp . '/bin');
            self::warningPhp($tmp . '/bin/php');
            mkdir($home . '/www');
            self::zipOfRelease($tmp . '/re-buji-9.9.9.zip', true);

            [$status, $output] = $this->install(
                $home,
                ['--zip', $tmp . '/re-buji-9.9.9.zip', '--public', $home . '/www/anpi'],
                ['PHP' => null, 'PATH' => $tmp . '/bin:/usr/bin:/bin'],
            );

            $this->assertSame(0, $status, $output);
            $this->assertStringNotContainsString('Illegal number', $output);
            $this->assertStringContainsString('php：' . $tmp . '/bin/php（' . PHP_VERSION . '）を使います', $output);
            $this->assertStringContainsString('"--php=' . $tmp . '/bin/php"]', $output);
        });
    }

    #[Test]
    public function readsTheReleaseWithAPhpThatPrintsStartupWarnings(): void
    {
        $this->inHome(function (string $tmp, string $home): void {
            mkdir($tmp . '/bin');
            self::warningPhp($tmp . '/bin/php');
            mkdir($home . '/www');
            self::zipOfRelease($tmp . '/re-buji-9.9.9.zip', true);
            self::fakeGitHub($tmp . '/bin/curl', $tmp . '/re-buji-9.9.9.zip');

            [$status, $output] = $this->install(
                $home,
                ['--public', $home . '/www/anpi'],
                ['PHP' => $tmp . '/bin/php', 'PATH' => $tmp . '/bin:/usr/bin:/bin'],
            );

            $this->assertSame(0, $status, $output);
            $this->assertStringContainsString('Re:無事 9.9.9 を ' . $home . '/re-buji に入れます。', $output);
            $this->assertStringContainsString('✓ zip の sha256 を確かめました：' . (string) hash_file('sha256', $tmp . '/re-buji-9.9.9.zip'), $output);
            $this->assertStringContainsString('"--php=' . $tmp . '/bin/php"]', $output);
            $this->assertSame([], self::leftovers($home));
        });
    }

    #[Test]
    public function keepsTheZipCheckIdenticalToUpgradeShs(): void
    {
        $install = file_get_contents(dirname(__DIR__) . '/bin/install.sh');
        $upgrade = file_get_contents(dirname(__DIR__) . '/bin/upgrade.sh');
        $this->assertIsString($install);
        $this->assertIsString($upgrade);

        $pieces = [
            'the sha256 function' => '/^sha256\(\) \{\n.*?\n\}\n/ms',
            'the release lookup, the JSON parser and the version and URL checks' => '/^\s*curl -fsSL -H .*?releases\/download\/v\$latest\/re-buji-\$latest\.zip"\).*?\n\s*esac\n/ms',
            'the sha256 given by GitHub' => '/^\s*case "\$expected" in.*?\$\{#expected\}[^\n]*\n/ms',
            'the download and the comparison' => '/^\s*curl -fsSL --proto.*?\n\s*fi\n/ms',
        ];

        foreach ($pieces as $name => $pattern) {
            $this->assertSame(self::normalised($upgrade, $pattern), self::normalised($install, $pattern), $name . ' differs between bin/install.sh and bin/upgrade.sh');
            $this->assertNotSame('', self::normalised($install, $pattern), $name . ' was not found');
        }
    }

    /**
     * @param callable(string, string): void $test given the temporary directory (resolved) and a HOME that holds a space
     */
    private function inHome(callable $test): void
    {
        $tmp = TemporaryDirectory::create();

        try {
            $resolved = (string) realpath($tmp);
            $home = $resolved . '/my home';
            mkdir($home);
            $test($resolved, $home);
        } finally {
            TemporaryDirectory::remove($tmp);
        }
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string|null> $env over HOME, PATH and PHP (the php running the tests); null leaves one unset
     * @return array{int, string} the exit status and the output with stderr
     */
    private function install(string $home, array $arguments, array $env = []): array
    {
        $assignments = '';

        foreach ($env + ['HOME' => $home, 'PATH' => (string) getenv('PATH'), 'PHP' => PHP_BINARY] as $name => $value) {
            $assignments .= $value === null ? '' : ' ' . $name . '=' . escapeshellarg($value);
        }

        $tmp = dirname($home);
        $command = 'cd ' . escapeshellarg($tmp) . ' && env -i' . $assignments . ' sh ' . escapeshellarg($this->script($tmp));

        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        exec($command . ' 2>&1', $lines, $status);

        return [$status, implode("\n", $lines)];
    }

    /**
     * A copy of the script in $tmp that looks for the php of each host below $tmp/host.
     */
    private function script(string $tmp): string
    {
        $moved = preg_replace_callback(
            '/^    for candidate in .*?; do$/ms',
            static fn(array $places): string => str_replace([' /usr/', ' /opt/'], [' ' . $tmp . '/host/usr/', ' ' . $tmp . '/host/opt/'], $places[0]),
            (string) file_get_contents(dirname(__DIR__) . '/bin/install.sh'),
        );
        $this->assertIsString($moved);
        // One place for each /usr/local/php/*, /usr/bin/php8.x and /opt/alt/php8x the script names.
        $this->assertSame(7, substr_count($moved, ' ' . $tmp . '/host/'), 'bin/install.sh names its places another way');
        file_put_contents($tmp . '/install.sh', $moved);

        return $tmp . '/install.sh';
    }

    /**
     * @return array<string, string> the files of an unpacked release: path => content
     */
    private static function releaseFiles(bool $withInstallCommand): array
    {
        $files = [
            're-buji/bin/console' => '<?php echo json_encode(array_slice($argv, 1), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";',
            're-buji/src/Version.php' => "<?php\n\nfinal class Version\n{\n    public const CURRENT = '9.9.9';\n}\n",
            're-buji/storage/.htaccess' => "Require all denied\n",
        ];

        if ($withInstallCommand) {
            $files['re-buji/src/Console/InstallCommand.php'] = "<?php\n";
        }

        return $files;
    }

    private static function zipOfRelease(string $path, bool $withInstallCommand): void
    {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach (self::releaseFiles($withInstallCommand) as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();
    }

    private static function copyOfRelease(string $directory): void
    {
        foreach (self::releaseFiles(true) as $name => $content) {
            $file = $directory . substr($name, strlen('re-buji'));
            is_dir(dirname($file)) || mkdir(dirname($file), 0777, true);
            file_put_contents($file, $content);
        }
    }

    /**
     * A php whose php.ini shows startup errors (a library that will not load, a deprecated directive): it prints a
     * warning on stdout before anything else, unless it is run with -d display_errors=stderr.
     */
    private static function warningPhp(string $path): void
    {
        file_put_contents($path, "#!/bin/sh\n"
            . "for argument in \"\$@\"; do\n"
            . '    [ "$argument" != display_errors=stderr ] || exec ' . escapeshellarg(PHP_BINARY) . " \"\$@\"\n"
            . "done\n"
            . "echo\n"
            . "echo \"Warning: PHP Startup: Unable to load dynamic library 'missing.so' in Unknown on line 0\"\n"
            . 'exec ' . escapeshellarg(PHP_BINARY) . " \"\$@\"\n");
        chmod($path, 0755);
    }

    /**
     * A php that says it is version $id (nothing when it is too old), and otherwise is the one running the tests.
     */
    private static function phpThatSaysItIs(string $id, string $path): void
    {
        is_dir(dirname($path)) || mkdir(dirname($path), 0777, true);
        file_put_contents($path, "#!/bin/sh\n"
            . 'case "$*" in *PHP_VERSION_ID*) ' . ($id === '' ? 'exit 1' : 'echo ' . $id . '; exit 0') . " ;; esac\n"
            . 'exec ' . escapeshellarg(PHP_BINARY) . " \"\$@\"\n");
        chmod($path, 0755);
    }

    /**
     * A curl that stands in for GitHub: the release's JSON for the API (as the latest, or by its tag), and $zip for that
     * release's download URL. It writes each URL it is asked for to $path.log; without a $zip it answers none.
     */
    private static function fakeGitHub(string $path, ?string $zip): void
    {
        is_dir(dirname($path)) || mkdir(dirname($path));

        if ($zip === null) {
            file_put_contents($path, "#!/bin/sh\necho \"\$*\" >> " . escapeshellarg($path . '.log') . "\nexit 22\n");
            chmod($path, 0755);

            return;
        }

        $release = dirname($path) . '/release.json';
        file_put_contents($release, json_encode([
            'tag_name' => 'v9.9.9',
            'assets' => [[
                'name' => 're-buji-9.9.9.zip',
                'browser_download_url' => 'https://github.com/shimomo/re-buji/releases/download/v9.9.9/re-buji-9.9.9.zip',
                'digest' => 'sha256:' . (string) hash_file('sha256', $zip),
            ]],
        ], JSON_THROW_ON_ERROR));

        file_put_contents($path, "#!/bin/sh\n"
            . "out=\"\"\n"
            . "url=\"\"\n"
            . "while [ \$# -gt 0 ]; do\n"
            . "    case \"\$1\" in\n"
            . "        -o) out=\$2; shift 2 ;;\n"
            . "        -H|--proto|--proto-redir) shift 2 ;;\n"
            . "        -*) shift ;;\n"
            . "        *) url=\$1; shift ;;\n"
            . "    esac\n"
            . "done\n"
            . 'echo "$url" >> ' . escapeshellarg($path . '.log') . "\n"
            . "case \"\$url\" in\n"
            . '    https://api.github.com/repos/shimomo/re-buji/releases/latest|https://api.github.com/repos/shimomo/re-buji/releases/tags/v9.9.9) cat ' . escapeshellarg($release) . " > \"\$out\" ;;\n"
            . '    https://github.com/shimomo/re-buji/releases/download/v9.9.9/re-buji-9.9.9.zip) cat ' . escapeshellarg($zip) . " > \"\$out\" ;;\n"
            . "    *) exit 22 ;;\n"
            . "esac\n");
        chmod($path, 0755);
    }

    /**
     * @return list<string> what the script left in HOME's directory that is a work directory
     */
    private static function leftovers(string $home): array
    {
        return array_values(array_filter(
            array_merge(self::names($home), self::names(dirname($home))),
            static fn(string $name): bool => str_starts_with($name, '.re-buji-install-'),
        ));
    }

    /**
     * @return list<string>
     */
    private static function names(string $directory): array
    {
        $names = scandir($directory);

        return $names === false ? [] : $names;
    }

    /**
     * The text matching $pattern without comments, blank lines or indentation, and with the names install.sh gives
     * differently (zipurl, $archive) put back.
     *
     * @param non-empty-string $pattern
     */
    private static function normalised(string $script, string $pattern): string
    {
        if (preg_match($pattern, $script, $matches) !== 1) {
            return '';
        }

        $lines = [];

        foreach (explode("\n", $matches[0]) as $line) {
            $line = trim($line);

            if ($line !== '' && !str_starts_with($line, '#')) {
                $lines[] = str_replace('$archive', '$work/release.zip', str_replace('zipurl', 'url', $line));
            }
        }

        return implode("\n", $lines);
    }
}
