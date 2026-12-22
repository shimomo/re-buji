<?php

declare(strict_types=1);

namespace ReBuji\Tests\Replies;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Quakes\Notification;
use ReBuji\Replies\IncomingMail;
use ReBuji\Replies\ReplyMatch;
use ReBuji\Tests\Support\MailFixtures;
use ReBuji\Tests\Support\QuakeWorld;

/**
 * @author shimomo
 */
final class ReplyMatcherTest extends TestCase
{
    #[Test]
    public function matchesTheSenderOnlyToAContactSentWithinAWeek(): void
    {
        $world = self::world();
        $contact = $world->contact($world->person('山田 花子', '2221300'));
        $world->sender()->sendFirstContacts();
        $mail = IncomingMail::parse(MailFixtures::reply('person1@example.com', '無事です', null, 'こんにちは'));

        // Exactly a week is still within it.
        $world->clock->advance('+7 days');
        $this->assertEquals(new ReplyMatch($contact, 'sender'), $world->matcher()->match($mail));

        $world->clock->advance('+1 second');
        $this->assertNull($world->matcher()->match($mail));
    }

    #[Test]
    public function matchesTheThreadFirst(): void
    {
        $world = self::world();
        $hanako = $world->contact($world->person('山田 花子', '2221300'));
        $ichiro = $world->contact($world->person('佐藤 一郎', '2221300'));
        $world->sender()->sendFirstContacts();
        $otherToken = $world->contactNow($ichiro)->token;

        $mail = IncomingMail::parse(MailFixtures::reply('person1@example.com', '', $world->messageIdSentTo('person1@example.com'), 'Re: [安否確認 #' . $otherToken . '] 地震'));

        $this->assertEquals(new ReplyMatch($hanako, 'thread'), $world->matcher()->match($mail));
    }

    #[Test]
    public function matchesTheNumberInTheSubject(): void
    {
        $world = self::world();
        $hanako = $world->contact($world->person('山田 花子', '2221300'));
        $world->sender()->sendFirstContacts();

        $mail = IncomingMail::parse(MailFixtures::reply('private@example.net', '', null, 'Re: [安否確認 #' . $world->contactNow($hanako)->token . '] 地震がありました'));

        $this->assertEquals(new ReplyMatch($hanako, 'number'), $world->matcher()->match($mail));
    }

    #[Test]
    public function matchesTheSenderToTheirLatestUnansweredContact(): void
    {
        $world = self::world();
        $person = $world->person('山田 花子', '2221300');
        $answered = $world->contact($person);
        $world->sender()->sendFirstContacts();
        $world->db->execute('UPDATE notifications SET replied_at = ? WHERE id = ?', ['2009-08-10T20:20:00Z', $answered]);
        $world->clock->advance('+10 minutes');
        $open = $world->contact($person, quake: $world->otherQuake('20090811060000'));
        $world->sender()->sendFirstContacts();

        $mail = IncomingMail::parse(MailFixtures::reply('Person1@Example.com', '無事です', null, '無事です'));

        $this->assertEquals(new ReplyMatch($open, 'sender'), $world->matcher()->match($mail));
    }

    #[Test]
    public function leavesUnknownSendersUnmatched(): void
    {
        $world = self::world();
        $world->contact($world->person('山田 花子', '2221300'));
        $world->sender()->sendFirstContacts();

        $this->assertNull($world->matcher()->match(IncomingMail::parse(MailFixtures::reply('stranger@example.net', '無事です', null, '無事です'))));
    }

    #[Test]
    public function leavesASenderOnlyMailUnmatchedWhileAQuakeAndANoticeAreOpen(): void
    {
        $world = self::world();
        $person = $world->person('山田 花子', '2221300');
        $world->contact($person);
        $world->sender()->sendFirstContacts();
        $world->clock->advance('+10 minutes');
        $world->contact($person, 0, quake: self::notice($world));
        $world->sender()->sendFirstContacts();

        $this->assertNull($world->matcher()->match(self::senderOnly()));
    }

    #[Test]
    public function keepsANoticeOpenForAWeekEvenAfterAReply(): void
    {
        $world = self::world();
        $person = $world->person('山田 花子', '2221300');
        $notice = $world->contact($person, 0, quake: self::notice($world));
        $world->sender()->sendFirstContacts();
        $world->notifications->recordAnswer($notice, Notification::NEEDS_CHECK, 'mail', null, null, $world->clock->now());

        // Nothing else is open: a second word about the notice still finds it.
        $this->assertEquals(new ReplyMatch($notice, 'sender'), $world->matcher()->match(self::senderOnly()));

        $world->clock->advance('+10 minutes');
        $quake = $world->contact($person);
        $world->sender()->sendFirstContacts();
        $this->assertNull($world->matcher()->match(self::senderOnly()));

        // A week and five minutes after the notice, only the quake, sent ten minutes after it, is open.
        $world->clock->advance('+6 days 23 hours 55 minutes');
        $this->assertEquals(new ReplyMatch($quake, 'sender'), $world->matcher()->match(self::senderOnly()));
    }

    #[Test]
    public function leavesASenderOnlyMailUnmatchedWhileADrillAndAnAnnouncementAreOpen(): void
    {
        $world = self::world();
        $person = $world->person('山田 花子', '2221300');
        $world->contact($person, 0, quake: $world->earthquakes->createDrill($world->clock->now()));
        $world->sender()->sendFirstContacts();
        $world->clock->advance('+10 minutes');
        $world->contact($person, 0, quake: $world->earthquakes->createAnnouncement('明日の出社について', "{名前} さん\n", true, $world->clock->now()));
        $world->sender()->sendFirstContacts();

        $this->assertNull($world->matcher()->match(self::senderOnly()));
    }

    #[Test]
    public function matchesTheLatestAnnouncementWhenOnlyAnnouncementsAreOpen(): void
    {
        $world = self::world();
        $person = $world->person('山田 花子', '2221300');
        $world->contact($person, 0, quake: self::notice($world));
        $world->sender()->sendFirstContacts();
        $world->clock->advance('+10 minutes');
        $asking = $world->contact($person, 0, quake: $world->earthquakes->createAnnouncement('明日の出社について', "{名前} さん\n", true, $world->clock->now()));
        $world->sender()->sendFirstContacts();

        $this->assertEquals(new ReplyMatch($asking, 'sender'), $world->matcher()->match(self::senderOnly()));
    }

    #[Test]
    public function matchesTheLatestOfAQuakeAndADrill(): void
    {
        $world = self::world();
        $person = $world->person('山田 花子', '2221300');
        $world->contact($person);
        $world->sender()->sendFirstContacts();
        $world->clock->advance('+10 minutes');
        $drill = $world->contact($person, 0, quake: $world->earthquakes->createDrill($world->clock->now()));
        $world->sender()->sendFirstContacts();

        // Both ask whether the person is safe: only an announcement beside them leaves it open.
        $this->assertEquals(new ReplyMatch($drill, 'sender'), $world->matcher()->match(self::senderOnly()));
    }

    #[Test]
    public function matchesAQuakeOnceTheAnnouncementWasAnswered(): void
    {
        $world = self::world();
        $person = $world->person('山田 花子', '2221300');
        $quake = $world->contact($person);
        $world->sender()->sendFirstContacts();
        $world->clock->advance('+10 minutes');
        $asking = $world->contact($person, 0, quake: $world->earthquakes->createAnnouncement('明日の出社について', "{名前} さん\n", true, $world->clock->now()));
        $world->sender()->sendFirstContacts();
        $world->notifications->recordAnswer($asking, Notification::NEEDS_CHECK, 'mail', null, null, $world->clock->now());

        // One that asks for replies closes with its reply, unlike a notice.
        $this->assertEquals(new ReplyMatch($quake, 'sender'), $world->matcher()->match(self::senderOnly()));
    }

    private static function notice(QuakeWorld $world): int
    {
        return $world->earthquakes->createAnnouncement('明日は臨時休業します', "{名前} さん\n", false, $world->clock->now());
    }

    private static function senderOnly(): IncomingMail
    {
        return IncomingMail::parse(MailFixtures::reply('person1@example.com', '承知しました', null, '承知しました'));
    }

    private static function world(): QuakeWorld
    {
        return new QuakeWorld('2009-08-10T20:12:00Z');
    }
}
