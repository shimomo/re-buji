<?php

declare(strict_types=1);

namespace ReBuji\Tests\Install;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Install\SetupReplyFinder;
use ReBuji\Mail\Imap\MailboxUnavailable;
use ReBuji\Mail\Imap\RawMail;
use ReBuji\Tests\Support\FakeMailbox;
use ReBuji\Tests\Support\FrozenClock;
use ReBuji\Tests\Support\MailFixtures;
use ReBuji\Tests\Support\MissingSearchMailbox;

/**
 * @author shimomo
 */
final class SetupReplyFinderTest extends TestCase
{
    #[Test]
    public function findsAReplyByItsReferencesAndMarksItSeen(): void
    {
        $mailbox = new FakeMailbox();
        $uid = $mailbox->add(MailFixtures::reply('admin@example.com', '', 'abc@example.jp', 'Re: こんにちは'));

        $this->assertTrue((new SetupReplyFinder($mailbox))->find((new FrozenClock())->now(), 'abc@example.jp', 'n0'));
        $this->assertSame([$uid], $mailbox->seen);
    }

    #[Test]
    public function findsAReplyThatWasAlreadyRead(): void
    {
        $mailbox = new FakeMailbox();
        $mailbox->seen[] = $mailbox->add(MailFixtures::reply('admin@example.jp', '', 'abc@example.jp'));

        $this->assertTrue((new SetupReplyFinder($mailbox))->find((new FrozenClock())->now(), 'abc@example.jp', '1234abcd'));
    }

    #[Test]
    public function findsAReplyThatWasAlreadyReadByItsNumber(): void
    {
        $mailbox = new FakeMailbox();
        $mailbox->seen[] = $mailbox->add(MailFixtures::reply('admin@example.jp', '', null, 'Re: [Re:無事 の確認 #1234abcd] このメールに返信してください'));

        $this->assertTrue((new SetupReplyFinder($mailbox))->find((new FrozenClock())->now(), 'abc@example.jp', '1234abcd'));
    }

    #[Test]
    public function matchesNothingByAnEmptyNumberOrMessageId(): void
    {
        // Another reply, whose subject holds the # a number follows.
        $mailbox = new FakeMailbox();
        $mailbox->add(MailFixtures::reply('admin@example.jp', '', 'other@example.jp', 'Re: 請求書 #12'));
        $finder = new SetupReplyFinder($mailbox);
        $now = (new FrozenClock())->now();

        $this->assertFalse($finder->find($now, 'abc@example.jp', ''));
        $this->assertFalse($finder->find($now, '', '1234abcd'));
        $this->assertFalse($finder->find($now, '', ''));

        $reply = $mailbox->add(MailFixtures::reply('admin@example.jp', '', 'abc@example.jp'));

        $this->assertTrue($finder->find($now, 'abc@example.jp', ''));
        $this->assertSame([$reply], $mailbox->seen);
    }

    #[Test]
    public function doesNotTakeTheTestMailItselfForTheReply(): void
    {
        // 管理者のアドレスと受信箱が同じとき、送ったテストメールそのものが受信箱に届く
        $mailbox = new FakeMailbox();
        $mailbox->add("From: anpi@example.jp\r\nTo: anpi@example.jp\r\nSubject: [Re:無事 の確認 #1234abcd] このメールに返信してください\r\nMessage-ID: <abc@example.jp>\r\nAuto-Submitted: auto-generated\r\n\r\n管理 さん\r\n");

        $this->assertFalse((new SetupReplyFinder($mailbox))->find((new FrozenClock())->now(), 'abc@example.jp', '1234abcd'));
    }

    #[Test]
    public function findsAReplyByTheNumberInTheSubject(): void
    {
        $mailbox = new FakeMailbox();
        $mailbox->add(MailFixtures::reply('admin@example.com', '', null, 'Re: [Re:無事 の確認 #1234abcd] このメールに返信してください'));

        $this->assertTrue((new SetupReplyFinder($mailbox))->find((new FrozenClock())->now(), 'other@example.jp', '1234abcd'));
    }

    #[Test]
    public function findsAnUnreadReplyByItsNumberWhenTheServerSearchMissesIt(): void
    {
        $mailbox = new MissingSearchMailbox(MailFixtures::reply('admin@example.jp', '', null, 'Re: [Re:無事 の確認 #1234abcd] このメールに返信してください'));

        $this->assertTrue((new SetupReplyFinder($mailbox))->find((new FrozenClock())->now(), 'abc@example.jp', '1234abcd'));
        $this->assertSame([7], $mailbox->seen);
    }

    #[Test]
    public function findsAnUnreadReplyWhenTheSearchFindsOnlyAnotherMail(): void
    {
        // The search finds the test mail itself, as it came to the mailbox; the reply is only among the unread.
        $sent = "From: anpi@example.jp\r\nTo: anpi@example.jp\r\nSubject: [Re:無事 の確認 #1234abcd] このメールに返信してください\r\nMessage-ID: <abc@example.jp>\r\nAuto-Submitted: auto-generated\r\n\r\n管理 さん\r\n";
        $mailbox = new MissingSearchMailbox(MailFixtures::reply('admin@example.jp', '', 'abc@example.jp'), [new RawMail(6, $sent)]);

        $this->assertTrue((new SetupReplyFinder($mailbox))->find((new FrozenClock())->now(), 'abc@example.jp', '1234abcd'));
        $this->assertSame([7], $mailbox->seen);
    }

    #[Test]
    public function doesNotCountAnUnrelatedUnreadMailInTheFallback(): void
    {
        $mailbox = new MissingSearchMailbox(MailFixtures::reply('admin@example.jp', '', null, 'Re: 別の件'));

        $this->assertFalse((new SetupReplyFinder($mailbox))->find((new FrozenClock())->now(), 'abc@example.jp', '1234abcd'));
        $this->assertSame([], $mailbox->seen);
    }

    #[Test]
    public function ignoresAutoRepliesAndLeavesThemUnseen(): void
    {
        $mailbox = new FakeMailbox();
        $mailbox->add(MailFixtures::autoReply('admin@example.com', 'abc@example.jp'));

        $this->assertFalse((new SetupReplyFinder($mailbox))->find((new FrozenClock())->now(), 'abc@example.jp', '1234abcd'));
        $this->assertSame([], $mailbox->seen);
    }

    #[Test]
    public function passesOnAnUnavailableMailbox(): void
    {
        $mailbox = new FakeMailbox();
        $mailbox->unavailable = true;

        $this->expectException(MailboxUnavailable::class);

        (new SetupReplyFinder($mailbox))->find((new FrozenClock())->now(), 'abc@example.jp', '1234abcd');
    }
}
