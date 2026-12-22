<?php

declare(strict_types=1);

namespace ReBuji\Tests\Quakes;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Quakes\Earthquake;
use ReBuji\Quakes\Notification;
use ReBuji\Tests\Support\QuakeWorld;

/**
 * @author shimomo
 */
final class AnnouncementRecordsTest extends TestCase
{
    #[Test]
    public function recordsAnAnnouncementWithItsWording(): void
    {
        $world = new QuakeWorld('2026-12-19T09:00:00Z');
        $id = $world->earthquakes->createAnnouncement('{名前} さんへ：明日は臨時休業します', "{名前} さん\n\n明日は臨時休業します。\n", false, $world->clock->now());

        $announcement = $world->earthquakes->find($id);
        $this->assertNotNull($announcement);
        $this->assertSame(Earthquake::KIND_ANNOUNCEMENT, $announcement->kind);
        $this->assertTrue($announcement->isAnnouncement());
        $this->assertFalse($announcement->isDrill());
        $this->assertNull($announcement->eventId);
        $this->assertSame('{名前} さんへ：明日は臨時休業します', $announcement->title);
        $this->assertSame("{名前} さん\n\n明日は臨時休業します。\n", $announcement->body);
        $this->assertFalse($announcement->repliesWanted);
        $this->assertSame(Earthquake::AUTO, $announcement->delivery);
        $this->assertEquals($world->clock->now(), $announcement->detectedAt);
    }

    #[Test]
    public function listsAnnouncementsApartFromQuakesAndDrills(): void
    {
        $world = new QuakeWorld('2026-12-19T09:00:00Z');
        $quake = $world->otherQuake('20261219175900');
        $drill = $world->earthquakes->createDrill($world->clock->now());
        $announcement = $world->earthquakes->createAnnouncement('明日は臨時休業します', "{名前} さん\n", true, $world->clock->now());

        $this->assertEqualsCanonicalizing([$quake, $drill], array_map(static fn(array $summary): int => $summary['earthquake']->id, $world->earthquakes->summaries()));
        $this->assertSame([$announcement], array_map(static fn(array $summary): int => $summary['announcement']->id, $world->earthquakes->announcementSummaries()));
    }

    #[Test]
    public function countsHowAnAnnouncementStands(): void
    {
        $world = new QuakeWorld('2026-12-19T09:00:00Z');
        $id = $world->earthquakes->createAnnouncement('明日は臨時休業します', "{名前} さん\n", false, $world->clock->now());
        $now = $world->clock->now();
        $replied = $world->contact($world->person('返信 一郎', '2221300'), 0, quake: $id);
        $conveyed = $world->contact($world->person('代理 二郎', '2221300'), 0, quake: $id);
        $failed = $world->contact($world->person('不達 三郎', '2221300'), 0, quake: $id);
        $world->contact($world->person('待ち 四郎', '2221300'), 0, quake: $id);
        $skipped = $world->contact($world->person('停止 五郎', '2221300'), 0, quake: $id);
        $world->notifications->recordAnswer($replied, Notification::NEEDS_CHECK, 'mail', null, null, $now);
        $world->notifications->markFailed($conveyed);
        $world->notifications->recordAnswer($conveyed, Notification::SAFE, 'proxy', '管理 花子', '電話で伝えた', $now);
        $world->notifications->markFailed($failed);
        $world->notifications->markSkipped($skipped);

        $summary = $world->earthquakes->announcementSummaries()[0];

        $this->assertSame(4, $summary['total']);
        $this->assertSame(2, $summary['answered']);
        $this->assertSame(1, $summary['replied']);
        $this->assertSame(1, $summary['failed']);
    }

    #[Test]
    public function countsAReplyStillAfterAnAdminsRecord(): void
    {
        $world = new QuakeWorld('2026-12-19T09:00:00Z');
        $id = $world->earthquakes->createAnnouncement('明日は臨時休業します', "{名前} さん\n", false, $world->clock->now());
        $now = $world->clock->now();
        $conveyed = $world->contact($world->person('代理 一郎', '2221300'), 0, quake: $id);
        $repliedFirst = $world->contact($world->person('返信 二郎', '2221300'), 0, quake: $id);
        $repliedLater = $world->contact($world->person('返信 三郎', '2221300'), 0, quake: $id);
        $away = $world->contact($world->person('不在 四郎', '2221300'), 0, quake: $id);

        $world->replies->record($repliedFirst, 'reply', 'thread', 'person2@example.com', 'Re:', '承知しました。', null, $now);
        $world->notifications->recordAnswer($repliedFirst, Notification::NEEDS_CHECK, 'mail', null, null, $now);
        $world->replies->record($away, 'auto_reply', 'thread', 'person4@example.com', '不在', '出張中です。', null, $now);

        foreach ([$conveyed, $repliedFirst, $repliedLater, $away] as $contact) {
            $world->notifications->recordAnswer($contact, Notification::SAFE, 'proxy', '管理 花子', '電話で伝えた', $now);
        }

        $world->replies->record($repliedLater, 'reply', 'thread', 'person3@example.com', 'Re:', '承知しました。', null, $now);
        $world->notifications->recordAnswer($repliedLater, Notification::NEEDS_CHECK, 'mail', null, null, $now);

        $summary = $world->earthquakes->announcementSummaries()[0];

        // As the result page counts them: the two who wrote back, not the admin's records nor the away notice.
        $this->assertSame(2, $summary['replied']);
        $this->assertSame(4, $summary['answered']);
    }

    #[Test]
    public function tellsWhichOnlyInform(): void
    {
        $world = new QuakeWorld('2026-12-19T09:00:00Z');
        $quake = $world->otherQuake('20261219180000');
        $asking = $world->earthquakes->createAnnouncement('明日の出社について', "{名前} さん\n", true, $world->clock->now());
        $informing = $world->earthquakes->createAnnouncement('明日は臨時休業します', "{名前} さん\n", false, $world->clock->now());

        $this->assertFalse($world->earthquakes->find($quake)?->onlyInforms());
        $this->assertFalse($world->earthquakes->find($asking)?->onlyInforms());
        $this->assertTrue($world->earthquakes->find($informing)?->onlyInforms());
    }
}
