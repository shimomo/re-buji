<?php

declare(strict_types=1);

namespace ReBuji\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Tests\Support\TemporaryDirectory;
use ReBuji\Tests\Support\WarningPhp;
use ReBuji\Version;

/**
 * bin/release.sh refuses to tag or publish unless main is clean, pushed and carries the version, and the tag is new.
 * Each case runs the script in a throwaway clone with a local bare repository as origin; every refusal comes before
 * the build, so no composer or network is needed. Where it goes on to build and publish, the build, gpg and gh are
 * stand-ins, and this machine's git settings (a signing key) are left out.
 *
 * @author shimomo
 */
final class ReleaseScriptTest extends TestCase
{
    /** What the stand-in for the build puts in the zip. */
    private const string ZIP = "zip\n";

    private const string INSTALL = "#!/bin/sh\n";

    #[Test]
    public function refusesABranchOtherThanMain(): void
    {
        $this->inClone(function (string $work): void {
            self::git($work, 'switch -q -c topic');

            $this->assertRefused($work, 'check ' . Version::CURRENT, '/^release from main, not topic$/m');
        });
    }

    #[Test]
    public function refusesAnUncleanTree(): void
    {
        $this->inClone(function (string $work): void {
            file_put_contents($work . '/src/Forgotten.php', "<?php\n");

            $this->assertRefused($work, 'check ' . Version::CURRENT, '/^the working tree is not clean; commit or remove these first:$/m');
        });
    }

    #[Test]
    public function refusesMainThatIsNotOnOrigin(): void
    {
        $this->inClone(function (string $work): void {
            self::git($work, 'commit -q --allow-empty -m two');

            $this->assertRefused($work, 'check ' . Version::CURRENT, '/^main is not the same as origin\/main; pull or push first$/m');
        });
    }

    #[Test]
    public function refusesAVersionTheCodeDoesNotCarry(): void
    {
        $this->inClone(function (string $work): void {
            $this->assertRefused($work, 'check 9.9.9', '/^src\/Version\.php says \S+, not 9\.9\.9; change it in a pull request first$/m');
        });
    }

    #[Test]
    public function refusesATagThatIsAlreadyOnOrigin(): void
    {
        $this->inClone(function (string $work): void {
            // Pushed from elsewhere: the local clone has not fetched it.
            self::git($work, 'tag v' . Version::CURRENT);
            self::git($work, 'push -q origin v' . Version::CURRENT);
            self::git($work, 'tag -d v' . Version::CURRENT);

            $this->assertRefused($work, 'check ' . Version::CURRENT, '/^tag v\S+ already exists; bump the version$/m');
        });
    }

    #[Test]
    public function refusesToPublishWithoutNotes(): void
    {
        $this->inClone(function (string $work): void {
            $this->assertRefused($work, 'publish ' . Version::CURRENT . ' missing.md', '/^release notes not found or empty: missing\.md$/m');
        });
    }

    #[Test]
    public function refusesToReleaseWithoutTheInstallScript(): void
    {
        $this->inClone(function (string $work): void {
            $this->assertRefused($work, 'check ' . Version::CURRENT, '/^bin\/install\.sh not found; it is uploaded with the zip$/m');
        });
    }

    #[Test]
    public function checksWithoutLettingAnythingOut(): void
    {
        $this->inClone(function (string $work): void {
            [$status, $output, $asked] = self::release($work, 'check ' . Version::CURRENT);

            $this->assertSame(0, $status, $output);
            $this->assertMatchesRegularExpression('/^sha256 ' . hash('sha256', self::ZIP) . '$/m', $output);
            $this->assertMatchesRegularExpression('/^install\.sh sha256 ' . hash('sha256', self::INSTALL) . '$/m', $output);
            $this->assertStringContainsString('ready: run bin/release.sh publish ' . Version::CURRENT . ' NOTES_FILE', $output);
            $this->assertSame([], $asked);
            $this->assertSame('', self::git($work, 'tag'));
            $this->assertSame('', self::git($work, 'ls-remote --tags origin'));
        }, true);
    }

    #[Test]
    public function publishesASignedTagWithTheZipAndTheInstallScript(): void
    {
        $this->inClone(function (string $work): void {
            $notes = dirname($work) . '/notes.md';
            file_put_contents($notes, "変わったこと\n");
            $tag = 'v' . Version::CURRENT;

            [$status, $output, $asked] = self::release($work, 'publish ' . Version::CURRENT . ' ' . escapeshellarg($notes));

            $this->assertSame(0, $status, $output);
            $this->assertSame(
                'release create ' . $tag . ' ' . $work . '/build/re-buji-' . Version::CURRENT . '.zip ' . $work . '/bin/install.sh --verify-tag --title ' . $tag . ' --notes-file ' . $notes,
                $asked[0] ?? '',
            );
            $this->assertStringContainsString('released ' . $tag . ' (sha256 ' . hash('sha256', self::ZIP) . ', install.sh sha256 ' . hash('sha256', self::INSTALL) . '): https://example.test/' . $tag, $output);
            // Annotated and signed, and on origin: what gh is told to look for.
            $this->assertSame('tag', self::git(dirname($work) . '/origin.git', 'cat-file -t ' . $tag));
            $this->assertStringContainsString('BEGIN PGP SIGNATURE', self::git(dirname($work) . '/origin.git', 'cat-file tag ' . $tag));
        }, true);
    }

    #[Test]
    public function stopsWhenAnUploadedFileIsNotTheOneBuilt(): void
    {
        $wrong = 'sha256:' . str_repeat('0', 64);

        foreach (['ZIP_DIGEST' => 'zip', 'INSTALL_DIGEST' => 'install.sh'] as $variable => $file) {
            $this->inClone(function (string $work) use ($variable, $file, $wrong): void {
                $notes = dirname($work) . '/notes.md';
                file_put_contents($notes, "変わったこと\n");

                [$status, $output] = self::release($work, 'publish ' . Version::CURRENT . ' ' . escapeshellarg($notes), [$variable => $wrong]);

                $this->assertSame(1, $status, $output);
                $built = hash('sha256', $file === 'zip' ? self::ZIP : self::INSTALL);
                $this->assertStringContainsString('the uploaded ' . $file . ' is ' . $wrong . ', not sha256:' . $built . '; check the release by hand', $output);
                $this->assertStringNotContainsString('released v', $output);
            }, true);
        }
    }

    #[Test]
    public function readsTheVersionWithAPhpThatPrintsStartupWarnings(): void
    {
        $this->inClone(function (string $work): void {
            mkdir(dirname($work) . '/fake');
            WarningPhp::write(dirname($work) . '/fake/php');

            [$status, $output] = self::release($work, 'check ' . Version::CURRENT);

            $this->assertSame(0, $status, $output);
        }, true);
    }

    #[Test]
    public function publishesNothingWithoutASignature(): void
    {
        // gpg cannot sign, or what it signed does not hold.
        foreach (['sign' => false, 'verify' => true] as $step => $tagged) {
            $this->inClone(function (string $work) use ($step, $tagged): void {
                $notes = dirname($work) . '/notes.md';
                file_put_contents($notes, "変わったこと\n");
                $tag = 'v' . Version::CURRENT;

                [$status, $output, $asked] = self::release($work, 'publish ' . Version::CURRENT . ' ' . escapeshellarg($notes), ['GPG_FAILS' => $step]);

                $this->assertNotSame(0, $status, $output);
                // It came as far as the tag.
                $this->assertStringContainsString('install.sh sha256 ' . hash('sha256', self::INSTALL), $output);
                $this->assertSame($tagged, str_contains($output, 'tag ' . $tag . ' is not signed; fix gpg and delete the tag before trying again'), $output);
                $this->assertSame([], $asked);
                $this->assertSame($tagged ? $tag : '', self::git($work, 'tag'));
                $this->assertSame('', self::git($work, 'ls-remote --tags origin'));
            }, true);
        }
    }

    #[Test]
    public function explainsHowToRunIt(): void
    {
        $this->inClone(function (string $work): void {
            $this->assertRefused($work, 'tag ' . Version::CURRENT, '/^usage: bin\/release\.sh check VERSION \| bin\/release\.sh publish VERSION NOTES_FILE$/m');
        });
    }

    /**
     * @param callable(string): void $test
     * @param bool $withBuild also the install script, and a build that only writes ZIP
     */
    private function inClone(callable $test, bool $withBuild = false): void
    {
        $root = TemporaryDirectory::create();

        try {
            exec('git init -q --bare ' . escapeshellarg($root . '/origin.git') . ' 2>&1', $output, $status);
            $this->assertSame(0, $status, implode("\n", array_map(strval(...), $output)));
            $work = $root . '/work';
            mkdir($work . '/bin', 0777, true);
            mkdir($work . '/src');
            copy(dirname(__DIR__) . '/bin/release.sh', $work . '/bin/release.sh');
            chmod($work . '/bin/release.sh', 0755);
            copy(dirname(__DIR__) . '/src/Version.php', $work . '/src/Version.php');

            if ($withBuild) {
                file_put_contents($work . '/bin/install.sh', self::INSTALL);
                self::script($work . '/bin/build-release.sh', 'mkdir -p "$(dirname "$0")/../build"' . "\nprintf '" . trim(self::ZIP) . "\\n' > \"\$(dirname \"\$0\")/../build/re-buji-\$1.zip\"\n");
            }

            self::git($work, 'init -q -b main');
            self::git($work, 'add -A');
            self::git($work, 'commit -q -m one');
            self::git($work, 'remote add origin ' . escapeshellarg($root . '/origin.git'));
            self::git($work, 'push -q -u origin main');

            $test($work);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    private function assertRefused(string $work, string $arguments, string $pattern): void
    {
        $output = [];
        exec('cd ' . escapeshellarg($work) . ' && bin/release.sh ' . $arguments . ' 2>&1', $output, $status);
        $text = implode("\n", array_map(strval(...), $output));

        $this->assertSame(1, $status, $text);
        $this->assertMatchesRegularExpression($pattern, $text);
        $this->assertDirectoryDoesNotExist($work . '/build');
    }

    /**
     * Runs the script to its end: gpg and gh are stand-ins that sign and answer as the real ones do.
     *
     * @param array<string, string> $env ZIP_DIGEST or INSTALL_DIGEST: what GitHub says it got; GPG_FAILS: sign or verify
     *
     * @return array{int, string, list<string>} the exit status, the output with stderr, and what gh was asked, a line each
     */
    private static function release(string $work, string $arguments, array $env = []): array
    {
        $fake = dirname($work) . '/fake';
        is_dir($fake) || mkdir($fake);
        self::script($fake . '/gpg', <<<'SH'
            cat > /dev/null
            case " $* " in
                *" --verify "*) [ "${GPG_FAILS:-}" != verify ] || exit 1; printf '[GNUPG:] NEWSIG\n[GNUPG:] GOODSIG 0 t\n' ;;
                *) [ "${GPG_FAILS:-}" != sign ] || exit 2; printf -- '-----BEGIN PGP SIGNATURE-----\n\nx\n-----END PGP SIGNATURE-----\n'; echo "[GNUPG:] SIG_CREATED D" >&2 ;;
            esac

            SH);
        self::script($fake . '/gh', 'echo "$*" >> ' . escapeshellarg($fake . '/gh.log') . "\n" . <<<'SH'
            case "$*" in
                "release create "*) ;;
                *"--json url"*) echo "https://example.test/$3" ;;
                *'"install.sh"'*) echo "$INSTALL_DIGEST" ;;
                *) echo "$ZIP_DIGEST" ;;
            esac

            SH);

        foreach (['user.name t', 'user.email t@example.com', 'user.signingkey t', 'gpg.program ' . escapeshellarg($fake . '/gpg')] as $setting) {
            self::git($work, 'config ' . $setting);
        }

        $env += [
            'PATH' => $fake . ':' . (string) getenv('PATH'),
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'ZIP_DIGEST' => 'sha256:' . hash('sha256', self::ZIP),
            'INSTALL_DIGEST' => 'sha256:' . hash('sha256', self::INSTALL),
        ];
        $assignments = implode(' ', array_map(static fn(string $name, string $value): string => $name . '=' . escapeshellarg($value), array_keys($env), $env));
        exec('cd ' . escapeshellarg($work) . ' && env ' . $assignments . ' bin/release.sh ' . $arguments . ' 2>&1', $output, $status);
        $asked = is_file($fake . '/gh.log') ? file($fake . '/gh.log', FILE_IGNORE_NEW_LINES) : [];

        return [$status, implode("\n", $output), $asked === false ? [] : $asked];
    }

    private static function script(string $path, string $body): void
    {
        file_put_contents($path, "#!/bin/sh\n" . $body);
        chmod($path, 0755);
    }

    /**
     * @return string what git said
     */
    private static function git(string $work, string $command): string
    {
        exec('git -C ' . escapeshellarg($work) . ' -c user.name=t -c user.email=t@example.com -c commit.gpgsign=false -c tag.gpgsign=false ' . $command . ' 2>&1', $output, $status);
        $said = implode("\n", array_map(strval(...), $output));

        if ($status !== 0) {
            throw new \RuntimeException('git ' . $command . ' failed: ' . $said);
        }

        return $said;
    }
}
