<?php

declare(strict_types=1);

namespace ReBuji\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @author shimomo
 */
final class BootstrapTest extends TestCase
{
    #[Test]
    public function leavesOutWhatGitTellsAHookAboutTheRepository(): void
    {
        // Run from a hook or from git rebase --exec, the tests would otherwise run their git commands on this repository.
        $code = 'require ' . var_export(__DIR__ . '/bootstrap.php', true) . '; echo json_encode([getenv("GIT_DIR"), getenv("GIT_INDEX_FILE"), getenv("REBUJI_X")]);';
        exec('env GIT_DIR=/nowhere/.git GIT_INDEX_FILE=/nowhere/index REBUJI_X=1 ' . escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg($code), $output, $status);

        $this->assertSame([0, ['[false,false,"1"]']], [$status, $output]);
        $this->assertSame([], array_values(array_filter(array_keys(getenv()), static fn(string $name): bool => str_starts_with($name, 'GIT_'))));
    }
}
