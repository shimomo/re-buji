<?php

declare(strict_types=1);

namespace ReBuji\Tests\Install;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Config\ConfigFile;
use ReBuji\Container;
use ReBuji\Database\Database;
use ReBuji\Install\InstallContext;
use ReBuji\Install\SetupTestMail;
use ReBuji\Install\StepResult;
use ReBuji\Install\Steps\DatabaseStep;
use ReBuji\Paths;
use ReBuji\SystemState;
use ReBuji\Tests\Support\FrozenClock;
use ReBuji\Tests\Support\TemporaryDirectory;
use ReBuji\Tests\Support\TestApp;

/**
 * @author shimomo
 */
final class SetupTestMailTest extends TestCase
{
    #[Test]
    public function saysByWhatItsReplyIsLookedFor(): void
    {
        $root = TestApp::root();

        try {
            $paths = new Paths($root);
            $clock = new FrozenClock();
            $context = InstallContext::forConsole($paths, new ConfigFile($paths->storage('config.php')), Container::build($paths), 'https://example.jp/re-buji');
            $this->assertEquals(StepResult::done(), (new DatabaseStep($clock))->submit($context, ['driver' => 'sqlite']));

            // Before the mail step there is nothing to look for, and no older mail is to be read.
            $sent = SetupTestMail::of($context, $clock);
            $this->assertEquals([$clock->now(), '', ''], [$sent->since, $sent->messageId, $sent->number]);

            (new SystemState(Database::fromConfig($context->config(), $paths), $clock))->set('imap.since', '2026-11-04T01:02:03Z');
            $context->putDraft('mail.test_message_id', 'abc@example.jp');
            $context->putDraft('mail.test_number', '1234abcd');

            $sent = SetupTestMail::of($context, $clock);
            $this->assertEquals([new DateTimeImmutable('2026-11-04T01:02:03Z'), 'abc@example.jp', '1234abcd'], [$sent->since, $sent->messageId, $sent->number]);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }
}
