<?php

declare(strict_types=1);

namespace ReBuji\Tests\Replies;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Database\Database;
use ReBuji\Database\Migrations;
use ReBuji\Database\Migrator;
use ReBuji\Quakes\Notification;
use ReBuji\Replies\ReplyRepository;
use ReBuji\Tests\Support\FrozenClock;
use ReBuji\Tests\Support\QuakeWorld;
use ReBuji\Tests\Support\TestDatabase;

/**
 * @author shimomo
 */
final class ReplyRepositoryTest extends TestCase
{
    #[Test]
    #[DataProvider('drivers')]
    public function keepsRepliesAndUnmatchedMailsApart(string $driver): void
    {
        $db = $this->migrated($driver);
        $replies = new ReplyRepository($db, new FrozenClock());
        $contact = $this->contact($db);
        $matched = $replies->record($contact, 'reply', 'thread', 'hanako@example.com', 'Re: 地震', '足を怪我しました', 'r1@phone.example', new DateTimeImmutable('2026-11-05T03:28:00Z'));
        $older = $replies->record(null, 'reply', null, 'private@example.net', '無事です', '無事です', 'r2@phone.example', new DateTimeImmutable('2026-11-05T03:20:00Z'));
        $newer = $replies->record(null, 'bounce', null, 'MAILER-DAEMON@example.co.jp', 'Undelivered Mail', '', null, new DateTimeImmutable('2026-11-05T03:30:00Z'));

        $this->assertEquals([['kind' => 'reply', 'body' => '足を怪我しました', 'receivedAt' => new DateTimeImmutable('2026-11-05T03:28:00Z')]], $replies->forNotification($contact));
        $this->assertSame([$newer, $older], array_map(static fn(array $row): int => $row['id'], $replies->unmatched()));
        $this->assertSame('private@example.net', $replies->unmatched()[1]['fromAddress']);
        $this->assertSame(2, $replies->countUnmatched());
        $this->assertTrue($replies->knows('r1@phone.example'));
        $this->assertFalse($replies->knows('r9@phone.example'));
        $this->assertFalse($replies->deleteUnmatched($matched));
        $this->assertTrue($replies->deleteUnmatched($older));
        $this->assertSame(1, $replies->countUnmatched());
    }

    /**
     * From the quake's first contact sent to ReplyMatcher::SENDER_DAYS days after its last one, both ends included.
     */
    #[Test]
    #[DataProvider('drivers')]
    public function countsTheUnmatchedMailsOfAQuake(string $driver): void
    {
        $db = $this->migrated($driver);
        $replies = new ReplyRepository($db, new FrozenClock());
        $contact = $this->contact($db);
        $quake = (int) $db->fetchValue('SELECT earthquake_id FROM notifications WHERE id = ?', [$contact]);

        foreach (['2026-11-05T02:59:59Z', '2026-11-05T03:00:00Z', '2026-11-13T03:00:00Z', '2026-11-13T03:00:01Z'] as $i => $at) {
            $replies->record(null, 'reply', null, 'private@example.net', '無事です', '無事です', 'u' . $i . '@phone.example', new DateTimeImmutable($at));
        }

        $replies->record($contact, 'reply', 'thread', 'hanako@example.com', 'Re: 地震', '無事です', 'm1@phone.example', new DateTimeImmutable('2026-11-05T04:00:00Z'));

        // Nothing went out yet.
        $this->assertSame(0, $replies->countUnmatchedForQuake($quake));

        $db->execute("UPDATE notifications SET first_sent_at = '2026-11-05T03:00:00Z', last_sent_at = '2026-11-06T03:00:00Z' WHERE id = ?", [$contact]);

        $this->assertSame(2, $replies->countUnmatchedForQuake($quake));

        // Another contact of the quake, first sent a day later and last sent two days later: the count starts at the
        // first one's first mail still, and ends a day later.
        $db->execute("INSERT INTO employees (name, department, memo, active, created_at, updated_at) VALUES ('佐藤 一郎', '', '', 1, '2026-11-05T03:00:00Z', '2026-11-05T03:00:00Z')");
        $db->execute(
            'INSERT INTO notifications (earthquake_id, employee_id, employee_name, employee_department, token, cities, priority, state, sent_count, first_sent_at, last_sent_at, created_at, updated_at)'
            . " VALUES (?, ?, '佐藤 一郎', '', 'e5f6a7b8', '[]', 5, 'sent', 2, '2026-11-06T03:00:00Z', '2026-11-07T03:00:00Z', '2026-11-05T03:00:00Z', '2026-11-05T03:00:00Z')",
            [$quake, $db->lastInsertId()],
        );
        $replies->record(null, 'reply', null, 'private@example.net', '無事です', '無事です', 'late@phone.example', new DateTimeImmutable('2026-11-14T03:00:01Z'));

        $this->assertSame(3, $replies->countUnmatchedForQuake($quake));
    }

    #[Test]
    #[DataProvider('drivers')]
    public function cutsLongSubjectsAndBodies(string $driver): void
    {
        $db = $this->migrated($driver);
        $replies = new ReplyRepository($db, new FrozenClock());

        $replies->record(null, 'reply', null, 'taro@example.com', str_repeat('件', 300), str_repeat('本', 5000), null, new DateTimeImmutable('2026-11-05T03:28:00Z'));

        $row = $replies->unmatched()[0];
        $this->assertSame(255, mb_strlen($row['subject']));
        $this->assertSame(4000, mb_strlen($row['body']));
    }

    #[Test]
    #[DataProvider('drivers')]
    public function shortensLongMessageIds(string $driver): void
    {
        $replies = new ReplyRepository($this->migrated($driver), new FrozenClock());
        $long = str_repeat('a', 300) . '@spam.example';

        $replies->record(null, 'reply', null, 'spam@example.net', 'spam', '', $long, new DateTimeImmutable('2026-11-05T03:28:00Z'));

        $this->assertTrue($replies->knows($long));
        $this->assertFalse($replies->knows(str_repeat('a', 299) . '@spam.example'));
    }

    #[Test]
    public function readsAQuakesRepliesByContactWithThoseOfTheContactsItsFoldedOnesPointAt(): void
    {
        $world = new QuakeWorld('2009-08-10T20:12:00Z');
        $later = $world->otherQuake('20090811050900');
        $silent = $world->contact($world->person('返信なし', '2221300'), quake: $later);
        $wrote = $world->contact($world->person('返信あり', '2221300'), quake: $later);
        $world->replies->record($wrote, 'reply', 'thread', 'person2@example.com', 'Re:', '二通目', null, new DateTimeImmutable('2009-08-10T20:30:00Z'));
        $world->replies->record($wrote, 'reply', 'thread', 'person2@example.com', 'Re:', '一通目', null, new DateTimeImmutable('2009-08-10T20:20:00Z'));
        $person = $world->person('まとめた人', '2221300');
        $first = $world->contact($person);
        $world->replies->record($first, 'auto_reply', 'thread', 'person3@example.com', '自動応答', '出張中です。', null, new DateTimeImmutable('2009-08-10T20:25:00Z'));
        $folded = $world->contact($person, state: Notification::MERGED, quake: $later);
        $world->db->execute('UPDATE notifications SET merged_into_id = ? WHERE id = ?', [$first, $folded]);
        // The first quake's other contacts, and mail matched to nobody, are not this quake's.
        $elsewhere = $world->contact($world->person('ほかの地震', '2221300'));
        $world->replies->record($elsewhere, 'reply', 'thread', 'person4@example.com', 'Re:', 'ほか', null, new DateTimeImmutable('2009-08-10T20:20:00Z'));
        $world->replies->record(null, 'reply', null, 'stranger@example.net', '無事です', '無事です', null, new DateTimeImmutable('2009-08-10T20:20:00Z'));
        // Nor are the contacts another quake's folded ones point at, or one this quake's cancelled contact still points at.
        $foldedBefore = $world->contact($world->person('前の地震でまとめた人', '2221300'), state: Notification::MERGED);
        $world->db->execute('UPDATE notifications SET merged_into_id = ? WHERE id = ?', [$elsewhere, $foldedBefore]);
        $cancelled = $world->contact($world->person('取り消し', '2221300'), state: Notification::CANCELLED, quake: $later);
        $world->db->execute('UPDATE notifications SET merged_into_id = ? WHERE id = ?', [$elsewhere, $cancelled]);

        $replies = $world->replies->forEarthquake($later);

        $this->assertEqualsCanonicalizing([$wrote, $first], array_keys($replies));
        $this->assertArrayNotHasKey($silent, $replies);
        $this->assertSame(['一通目', '二通目'], array_column($replies[$wrote], 'body'));
        $this->assertSame(['auto_reply'], array_column($replies[$first], 'kind'));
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

    private function contact(Database $db): int
    {
        $now = '2026-11-05T03:00:00Z';
        $db->execute("INSERT INTO employees (name, department, memo, active, created_at, updated_at) VALUES ('山田 花子', '', '', 1, ?, ?)", [$now, $now]);
        $employee = $db->lastInsertId();
        $db->execute("INSERT INTO earthquakes (kind, event_id, title, detected_at, threshold, delivery, late, created_at, updated_at) VALUES ('quake', '1', '地震', ?, '5-', 'auto', 0, ?, ?)", [$now, $now, $now]);
        $quake = $db->lastInsertId();
        $db->execute("INSERT INTO notifications (earthquake_id, employee_id, employee_name, employee_department, token, cities, priority, state, sent_count, created_at, updated_at) VALUES (?, ?, '山田 花子', '', 'a1b2c3d4', '[]', 5, 'sent', 1, ?, ?)", [$quake, $employee, $now, $now]);

        return $db->lastInsertId();
    }
}
