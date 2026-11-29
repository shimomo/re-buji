<?php

declare(strict_types=1);

namespace ReBuji\Tests\Mail;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Tests\Support\QuakeWorld;

/**
 * @author shimomo
 */
final class MessageRepositoryTest extends TestCase
{
    #[Test]
    public function findsTheLastMailSentToAnAddressWithoutReadingEveryMail(): void
    {
        $world = new QuakeWorld('2009-08-10T20:12:00Z');
        $at = new DateTimeImmutable('2009-08-10T20:00:00Z');

        // Each quake adds a mail for everyone, and the table only grows.
        for ($i = 0; $i < 30; $i++) {
            $world->messages->record(null, 'test', 'other' . $i . '@example.com', 'm' . $i . '@example.co.jp', true, '', $at);
        }

        $world->messages->record(null, 'test', 'hanako@example.com', 'old@example.co.jp', true, '', $at);
        $world->messages->record(null, 'test', 'Hanako@Example.com', 'new@example.co.jp', true, '', $at->modify('+1 minute'));
        $world->messages->record(null, 'test', 'hanako@example.com', 'refused@example.co.jp', false, '550 refused', $at->modify('+2 minutes'));
        $found = null;

        $rows = $world->rowsReadDuring(static function () use ($world, &$found): void {
            $found = $world->messages->latestSentTo(' HANAKO@example.com ');
        });

        $this->assertSame($world->messages->findByMessageId('new@example.co.jp'), $found);
        $this->assertSame(1, $rows);
    }
}
