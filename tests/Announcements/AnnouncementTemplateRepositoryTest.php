<?php

declare(strict_types=1);

namespace ReBuji\Tests\Announcements;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Announcements\AnnouncementTemplate;
use ReBuji\Announcements\AnnouncementTemplateRepository;
use ReBuji\Tests\Support\QuakeWorld;

/**
 * @author shimomo
 */
final class AnnouncementTemplateRepositoryTest extends TestCase
{
    #[Test]
    public function keepsTemplatesInTheOrderTheyWereMade(): void
    {
        $world = new QuakeWorld('2026-12-19T09:00:00Z');
        $templates = new AnnouncementTemplateRepository($world->db, $world->clock);
        $closed = $templates->create('臨時休業', '明日は臨時休業します', "{名前} さん\n", false);
        $typhoon = $templates->create('台風の前の出社の確認', '明日の出社について', "{名前} さん\n返信してください。\n", true);

        $this->assertEquals([
            new AnnouncementTemplate($closed, '臨時休業', '明日は臨時休業します', "{名前} さん\n", false),
            new AnnouncementTemplate($typhoon, '台風の前の出社の確認', '明日の出社について', "{名前} さん\n返信してください。\n", true),
        ], $templates->all());

        $templates->update($closed, '臨時休業（全社）', '本日は臨時休業します', '本文', true);
        $this->assertEquals(new AnnouncementTemplate($closed, '臨時休業（全社）', '本日は臨時休業します', '本文', true), $templates->find($closed));
        $this->assertTrue($templates->nameTaken('台風の前の出社の確認'));
        $this->assertFalse($templates->nameTaken('台風の前の出社の確認', $typhoon));
        $this->assertFalse($templates->nameTaken('臨時休業'));

        $templates->delete($closed);
        $this->assertNull($templates->find($closed));
    }
}
