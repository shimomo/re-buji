<?php

declare(strict_types=1);

namespace ReBuji\Tests\Feed;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Database\Database;
use ReBuji\Database\Migrations;
use ReBuji\Database\Migrator;
use ReBuji\Feed\TelegramRepository;
use ReBuji\Tests\Support\FrozenClock;
use ReBuji\Tests\Support\JmaSamples;
use ReBuji\Tests\Support\QuakeWorld;
use ReBuji\Tests\Support\TestDatabase;
use ReBuji\Time;

/**
 * @author shimomo
 */
final class TelegramRepositoryTest extends TestCase
{
    #[Test]
    #[DataProvider('drivers')]
    public function groupsUnprocessedTelegramsByEvent(string $driver): void
    {
        $telegrams = new TelegramRepository($this->migrated($driver));
        $at = new DateTimeImmutable('2009-08-10T20:12:00Z');
        JmaSamples::store($telegrams, $at, '32-35_07_01_100915_VXSE51.xml', '32-35_08_02_100915_VXSE51.xml', '32-35_07_05_100915_VXSE51.xml');

        $this->assertSame(['20090811050711', '20100705065610'], $telegrams->unprocessedEventIds());
        $this->assertCount(2, $telegrams->reportsOf('20090811050711'));

        $latest = $telegrams->latestOf('20090811050711', $at);
        $this->assertNotNull($latest);
        $this->assertSame('震度速報', $latest['title']);
        $this->assertEquals(new DateTimeImmutable('2009-08-11T05:11:00+09:00'), $latest['reportedAt']);
        // Up to an earlier report, that one is the latest.
        $this->assertEquals(new DateTimeImmutable('2009-08-11T05:09:00+09:00'), $telegrams->latestOf('20090811050711', new DateTimeImmutable('2009-08-11T05:10:00+09:00'))['reportedAt'] ?? null);
        $this->assertNull($telegrams->latestOf('19990101000000', $at));

        $telegrams->markProcessed('20090811050711', $at);

        $this->assertSame(['20100705065610'], $telegrams->unprocessedEventIds());
    }

    #[Test]
    #[DataProvider('drivers')]
    public function passesOverATelegramThatCannotBeReadReportedAtTheSameTime(string $driver): void
    {
        $db = $this->migrated($driver);
        $telegrams = new TelegramRepository($db);
        $at = new DateTimeImmutable('2009-08-10T20:12:00Z');
        $reportedAt = new DateTimeImmutable('2009-08-11T05:09:00+09:00');
        JmaSamples::store($telegrams, $at, '32-35_07_01_100915_VXSE51.xml');
        // Reported at the same time as the 震度速報 and stored after it (a larger id), but it cannot be read.
        $db->execute(
            'INSERT INTO telegrams (url, event_id, status, title, info_type, reported_at, received_at, processed_at, xml) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?)',
            ['https://example.com/broken.xml', '20090811050711', '通常', '震源・震度に関する情報', '発表', Time::format($reportedAt), Time::format($at), '<Report>'],
        );

        $latest = $telegrams->latestOf('20090811050711', $reportedAt);

        $this->assertSame('震度速報', $latest['title'] ?? null);
        $this->assertEquals($reportedAt, $latest['reportedAt'] ?? null);
    }

    #[Test]
    #[DataProvider('drivers')]
    public function takesTheLastReportedAndOfThoseTheLastStored(string $driver): void
    {
        $db = $this->migrated($driver);
        $telegrams = new TelegramRepository($db);
        $at = new DateTimeImmutable('2009-08-10T20:12:00Z');
        // The feed may bring an older report later: 05:11 is stored before 05:09.
        JmaSamples::store($telegrams, $at, '32-35_07_05_100915_VXSE51.xml', '32-35_07_01_100915_VXSE51.xml');

        $this->assertEquals(new DateTimeImmutable('2009-08-11T05:11:00+09:00'), $telegrams->latestOf('20090811050711', $at)['reportedAt'] ?? null);

        // Another one of 05:11, stored last.
        $xml = $db->fetchValue('SELECT xml FROM telegrams ORDER BY reported_at DESC LIMIT 1');
        $db->execute(
            'INSERT INTO telegrams (url, event_id, status, title, info_type, reported_at, received_at, processed_at, xml) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?)',
            ['https://example.com/later.xml', '20090811050711', '通常', '震源・震度に関する情報', '発表', '2009-08-10T20:11:00Z', Time::format($at), $xml],
        );

        $this->assertSame('震源・震度に関する情報', $telegrams->latestOf('20090811050711', $at)['title'] ?? null);
    }

    #[Test]
    public function findsNoneWhenNoTelegramCanBeRead(): void
    {
        $world = new QuakeWorld('2009-08-10T20:12:00Z');
        $reportedAt = new DateTimeImmutable('2009-08-11T05:09:00+09:00');

        foreach (['https://example.com/broken-1.xml', 'https://example.com/broken-2.xml'] as $url) {
            $world->db->execute(
                'INSERT INTO telegrams (url, event_id, status, title, info_type, reported_at, received_at, processed_at, xml) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?)',
                [$url, '20090811050711', '通常', '震度速報', '発表', Time::format($reportedAt), Time::format($world->clock->now()), '<Report>'],
            );
        }

        $latest = null;
        $rows = $world->rowsReadDuring(static function () use ($world, $reportedAt, &$latest): void {
            $latest = $world->telegrams->latestOf('20090811050711', $reportedAt);
        });

        $this->assertNull($latest);
        // Both are tried: null after the first alone would look the same.
        $this->assertSame(2, $rows);
    }

    #[Test]
    public function readsOnlyTheNewestTelegramWhenItCanBeRead(): void
    {
        $world = new QuakeWorld('2009-08-10T20:12:00Z');
        JmaSamples::store($world->telegrams, $world->clock->now(), '32-35_07_01_100915_VXSE51.xml', '32-35_07_05_100915_VXSE51.xml');
        $latest = null;

        $rows = $world->rowsReadDuring(static function () use ($world, &$latest): void {
            $latest = $world->telegrams->latestOf('20090811050711', $world->clock->now());
        });

        $this->assertEquals(new DateTimeImmutable('2009-08-11T05:11:00+09:00'), $latest['reportedAt'] ?? null);
        // Telegrams are large: the older one is left in the database.
        $this->assertSame(1, $rows);
    }

    #[Test]
    public function sortsTheTelegramsWithoutReadingThem(): void
    {
        $world = new QuakeWorld('2009-08-10T20:12:00Z');
        JmaSamples::store($world->telegrams, $world->clock->now(), '32-35_07_01_100915_VXSE51.xml', '32-35_07_05_100915_VXSE51.xml');

        $plans = $world->plansDuring('telegrams', static fn(): ?array => $world->telegrams->latestOf('20090811050711', $world->clock->now()));

        $this->assertNotSame([], $plans);

        foreach ($plans as $sql => $plan) {
            // The one telegram is read by its id. Sorting the whole rows would read every telegram's XML into the sort.
            $this->assertMatchesRegularExpression('/USING INTEGER PRIMARY KEY|on telegrams using PRIMARY|Rows fetched before execution/', $plan, $sql);
        }
    }

    #[Test]
    #[DataProvider('drivers')]
    public function storesATelegramOnce(string $driver): void
    {
        $db = $this->migrated($driver);
        $telegrams = new TelegramRepository($db);
        $at = new DateTimeImmutable('2009-08-10T20:12:00Z');

        JmaSamples::store($telegrams, $at, '32-35_07_06_240613_VXSE53.xml');
        JmaSamples::store($telegrams, $at, '32-35_07_06_240613_VXSE53.xml');

        $this->assertSame(1, (int) $db->fetchValue('SELECT COUNT(*) FROM telegrams'));
        $this->assertSame(JmaSamples::xml('32-35_07_06_240613_VXSE53.xml'), $db->fetchValue('SELECT xml FROM telegrams'));
    }

    #[Test]
    #[DataProvider('drivers')]
    public function prunesOldTelegramsOfQuakesWithoutContacts(string $driver): void
    {
        $db = $this->migrated($driver);
        $telegrams = new TelegramRepository($db);
        $now = new DateTimeImmutable('2009-08-20T00:00:00Z');
        $old = $now->modify('-9 days');
        JmaSamples::store($telegrams, $old, '32-35_07_01_100915_VXSE51.xml', '32-35_08_02_100915_VXSE51.xml', '32-35_06_01_240613_VXSE52.xml');
        $telegrams->markProcessed('20090811050711', $old);
        $telegrams->markProcessed('20100705065610', $old);
        $db->execute(
            "INSERT INTO earthquakes (kind, event_id, title, detected_at, threshold, delivery, late, created_at, updated_at) VALUES ('quake', '20090811050711', '最大震度6弱', ?, '5-', 'auto', 0, ?, ?)",
            ['2009-08-10T20:07:00Z', '2009-08-10T20:12:00Z', '2009-08-10T20:12:00Z'],
        );

        $this->assertSame(1, $telegrams->prune($now));
        $this->assertSame(
            [JmaSamples::url('32-35_06_01_240613_VXSE52.xml'), JmaSamples::url('32-35_07_01_100915_VXSE51.xml')],
            array_map(static fn(array $row): string => (string) $row['url'], $db->fetchAll('SELECT url FROM telegrams ORDER BY url')),
        );
    }

    #[Test]
    #[DataProvider('drivers')]
    public function keepsRecentTelegrams(string $driver): void
    {
        $telegrams = new TelegramRepository($this->migrated($driver));
        $now = new DateTimeImmutable('2009-08-20T00:00:00Z');
        JmaSamples::store($telegrams, $now->modify('-7 days'), '32-35_08_02_100915_VXSE51.xml');
        $telegrams->markProcessed('20100705065610', $now);

        $this->assertSame(0, $telegrams->prune($now));
    }

    #[Test]
    #[DataProvider('drivers')]
    public function ignoresTelegramsOfAForgottenEvent(string $driver): void
    {
        $db = $this->migrated($driver);
        $telegrams = new TelegramRepository($db);
        $at = new DateTimeImmutable('2009-08-10T20:12:00Z');
        JmaSamples::store($telegrams, $at, '32-35_07_01_100915_VXSE51.xml');

        $telegrams->forgetEvent('20090811050711', $at);
        JmaSamples::store($telegrams, $at, '32-35_07_06_240613_VXSE53.xml');

        $this->assertSame(0, (int) $db->fetchValue("SELECT COUNT(*) FROM telegrams WHERE event_id = '20090811050711'"));
        $this->assertSame([], $telegrams->unprocessedEventIds());

        JmaSamples::store($telegrams, $at, '32-35_08_02_100915_VXSE51.xml');

        $this->assertSame(['20100705065610'], $telegrams->unprocessedEventIds());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function drivers(): iterable
    {
        return TestDatabase::each();
    }

    private function migrated(string $driver): Database
    {
        $db = TestDatabase::open($driver);
        (new Migrator($db, Migrations::all(), new FrozenClock()))->migrate();

        return $db;
    }
}
