<?php

declare(strict_types=1);

namespace ReBuji\Tests\Feed;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Database\Migrations;
use ReBuji\Database\Migrator;
use ReBuji\Feed\FailedTelegrams;
use ReBuji\SystemState;
use ReBuji\Tests\Support\FrozenClock;
use ReBuji\Tests\Support\TestDatabase;

/**
 * @author shimomo
 */
final class FailedTelegramsTest extends TestCase
{
    #[Test]
    public function keepsAReasonThatIsNotUtf8(): void
    {
        $state = self::state();

        (new FailedTelegrams($state))->add(FailedTelegrams::READ, '震源・震度に関する情報', 'https://example.com/broken.xml', "XML を読めません：\xff\xfe", new DateTimeImmutable('2026-11-18T00:00:00Z'));

        $reason = self::reasons($state)[0];
        $this->assertStringStartsWith('XML を読めません：', $reason);
        $this->assertTrue(mb_check_encoding($reason, 'UTF-8'));
    }

    #[Test]
    public function cutsALongReason(): void
    {
        $state = self::state();

        (new FailedTelegrams($state))->add(FailedTelegrams::READ, '震源・震度に関する情報', 'https://example.com/broken.xml', str_repeat('あ', 1000), new DateTimeImmutable('2026-11-18T00:00:00Z'));

        $this->assertSame(200, mb_strlen(self::reasons($state)[0]));
    }

    #[Test]
    public function listsWhatWasAddedOldestFirst(): void
    {
        $failed = new FailedTelegrams(self::state());

        $failed->add(FailedTelegrams::FETCH, '震度速報', 'https://example.com/a.xml', 'HTTP 404', new DateTimeImmutable('2026-11-05T03:05:00Z'));
        $failed->add(FailedTelegrams::READ, '震源・震度に関する情報', 'https://example.com/b.xml', 'not a JMA telegram', new DateTimeImmutable('2026-11-05T03:06:00Z'));

        $this->assertSame([
            ['kind' => 'fetch', 'title' => '震度速報', 'url' => 'https://example.com/a.xml', 'reason' => 'HTTP 404', 'at' => '2026-11-05T03:05:00Z'],
            ['kind' => 'read', 'title' => '震源・震度に関する情報', 'url' => 'https://example.com/b.xml', 'reason' => 'not a JMA telegram', 'at' => '2026-11-05T03:06:00Z'],
        ], $failed->entries());
    }

    #[Test]
    public function keepsTheNewestTen(): void
    {
        $failed = new FailedTelegrams(self::state());

        foreach (range(1, 11) as $n) {
            $failed->add(FailedTelegrams::FETCH, '震度速報', 'https://example.com/' . $n . '.xml', 'HTTP 404', new DateTimeImmutable('2026-11-05T03:00:00Z'));
        }

        $this->assertSame(10, FailedTelegrams::KEPT);
        $this->assertSame(array_map(static fn(int $n): string => 'https://example.com/' . $n . '.xml', range(2, 11)), array_column($failed->entries(), 'url'));
    }

    #[Test]
    public function readsWhatAnOlderVersionWrote(): void
    {
        $state = self::state();
        // Kinds were not kept before v0.1; and whatever else is in the list is not an entry.
        $state->set('feed.failed_telegrams', json_encode([
            ['title' => '震度速報', 'url' => 'https://example.com/a.xml', 'reason' => 'HTTP 404', 'at' => '2026-11-05T03:05:00Z'],
            'broken',
            ['title' => 7],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame([
            ['kind' => '', 'title' => '震度速報', 'url' => 'https://example.com/a.xml', 'reason' => 'HTTP 404', 'at' => '2026-11-05T03:05:00Z'],
            ['kind' => '', 'title' => '', 'url' => '', 'reason' => '', 'at' => ''],
        ], (new FailedTelegrams($state))->entries());

        $state->set('feed.failed_telegrams', 'not json');
        $this->assertSame([], (new FailedTelegrams($state))->entries());
    }

    #[Test]
    public function forgetsThemAllOnceCleared(): void
    {
        $state = self::state();
        $failed = new FailedTelegrams($state);
        $failed->add(FailedTelegrams::FETCH, '震度速報', 'https://example.com/a.xml', 'HTTP 404', new DateTimeImmutable('2026-11-05T03:05:00Z'));

        $failed->clear();

        $this->assertSame([], $failed->entries());
        $this->assertSame('', $state->get('feed.failed_telegrams'));
    }

    private static function state(): SystemState
    {
        $db = TestDatabase::open('sqlite');
        $clock = new FrozenClock();
        (new Migrator($db, Migrations::all(), $clock))->migrate();

        return new SystemState($db, $clock);
    }

    /**
     * @return list<string>
     */
    private static function reasons(SystemState $state): array
    {
        /** @var list<array{reason: string}> $entries */
        $entries = json_decode((string) $state->get('feed.failed_telegrams'), true, flags: JSON_THROW_ON_ERROR);

        return array_column($entries, 'reason');
    }
}
