<?php

declare(strict_types=1);

namespace ReBuji\Tests\Announcements;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Announcements\AnnouncementDraft;

/**
 * @author shimomo
 */
final class AnnouncementDraftTest extends TestCase
{
    #[Test]
    public function keepsTheSubjectOnOneLine(): void
    {
        $draft = AnnouncementDraft::fromInput(['subject' => "　明日は\r\n臨時休業\nします ", 'body' => "一行目\r\n二行目\r三行目\n", 'replies' => 'notice']);

        $this->assertSame('明日は臨時休業します', $draft->subject);
        $this->assertSame("一行目\n二行目\n三行目\n", $draft->body);
        $this->assertFalse($draft->repliesWanted);
    }
}
