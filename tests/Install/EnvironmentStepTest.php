<?php

declare(strict_types=1);

namespace ReBuji\Tests\Install;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Config\ConfigFile;
use ReBuji\Container;
use ReBuji\Install\InstallContext;
use ReBuji\Install\StepResult;
use ReBuji\Install\Steps\EnvironmentStep;
use ReBuji\Paths;
use ReBuji\Tests\Support\TemporaryDirectory;

/**
 * @author shimomo
 */
final class EnvironmentStepTest extends TestCase
{
    #[Test]
    public function stopsWithoutMbstring(): void
    {
        $root = TemporaryDirectory::create();

        try {
            mkdir($root . '/storage');
            $paths = new Paths($root);
            $context = InstallContext::forConsole($paths, new ConfigFile($paths->storage('config.php')), Container::build($paths), 'https://example.jp/re-buji');
            $without = static fn(string $missing): EnvironmentStep => new EnvironmentStep(static fn(string $extension): bool => $extension !== $missing);

            // Without it, a reply in a phone's ISO-2022-JP may not be read.
            $this->assertEquals(StepResult::failed(['PHP の mbstring 拡張がありません。']), $without('mbstring')->submit($context, []));
            $this->assertSame(['PHP の mbstring 拡張がありません。'], $without('mbstring')->viewData($context)['problems']);
            $this->assertEquals(StepResult::failed(['PHP の PDO 拡張がありません。']), $without('pdo')->submit($context, []));
            // One of the two databases is enough, and a way to fetch the feed.
            $this->assertEquals(StepResult::done(), $without('pdo_mysql')->submit($context, []));
            $this->assertEquals(StepResult::done(), $without('pdo_sqlite')->submit($context, []));
            $this->assertEquals(StepResult::failed(['PHP の pdo_sqlite か pdo_mysql の拡張が必要です。']), (new EnvironmentStep(static fn(string $extension): bool => !str_starts_with($extension, 'pdo_')))->submit($context, []));
            $this->assertEquals(StepResult::done(), $without('none')->submit($context, []));
            // As the app builds it.
            $this->assertEquals(StepResult::done(), (new EnvironmentStep())->submit($context, []));
        } finally {
            TemporaryDirectory::remove($root);
        }
    }
}
