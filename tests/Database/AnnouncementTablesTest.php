<?php

declare(strict_types=1);

namespace ReBuji\Tests\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Announcements\AnnouncementTemplateRepository;
use ReBuji\Database\Migration;
use ReBuji\Database\Migrations;
use ReBuji\Database\Migrator;
use ReBuji\Quakes\EarthquakeRepository;
use ReBuji\Tests\Support\FrozenClock;
use ReBuji\Tests\Support\TestDatabase;

/**
 * @author shimomo
 */
final class AnnouncementTablesTest extends TestCase
{
    private const string NOW = '2026-12-19T00:00:00Z';

    #[Test]
    #[DataProvider('drivers')]
    public function keepsQuakesAndDrillsAsTheyWereWhenAdded(string $driver): void
    {
        $db = TestDatabase::open($driver);
        $before = array_values(array_filter(Migrations::all(), static fn(Migration $migration): bool => $migration->version() !== '0006'));
        (new Migrator($db, $before, new FrozenClock()))->migrate();
        $db->execute(
            "INSERT INTO earthquakes (kind, event_id, title, detected_at, threshold, delivery, late, created_at, updated_at) VALUES ('drill', NULL, '訓練', ?, NULL, 'auto', 0, ?, ?)",
            [self::NOW, self::NOW, self::NOW],
        );
        $drill = $db->lastInsertId();

        (new Migrator($db, Migrations::all(), new FrozenClock()))->migrate();

        $found = (new EarthquakeRepository($db, new FrozenClock()))->find($drill);
        $this->assertNotNull($found);
        $this->assertTrue($found->repliesWanted);
        $this->assertNull($found->body);
        $this->assertFalse($found->isAnnouncement());
    }

    #[Test]
    #[DataProvider('drivers')]
    public function keepsTemplatesWhoseNamesOnlyLookAlike(string $driver): void
    {
        // MySQL's collation calls カナ and かな the same: a UNIQUE name would refuse one of them there only.
        $db = TestDatabase::open($driver);
        (new Migrator($db, Migrations::all(), new FrozenClock()))->migrate();
        $templates = new AnnouncementTemplateRepository($db, new FrozenClock());

        $templates->create('リンジキュウギョウ', '件名', '本文', false);
        $templates->create('りんじきゅうぎょう', '件名', '本文', false);

        $this->assertCount(2, $templates->all());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function drivers(): iterable
    {
        return TestDatabase::each();
    }
}
