<?php

declare(strict_types=1);

namespace ReBuji\Tests\Replies;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Config\Environment;
use ReBuji\Mail\Imap\MailboxUnavailable;
use ReBuji\Quakes\Notification;
use ReBuji\Tests\Support\MailFixtures;
use ReBuji\Tests\Support\QuakeWorld;

/**
 * Yamada Hanako (person1@example.com) has been sent a contact; replies arrive in the mailbox.
 *
 * @author shimomo
 */
final class ReplyJobTest extends TestCase
{
    /**
     * A reply to bin/console check's test mail numbered c0ffee00 (NotificationMail::setupMail()).
     */
    private const string CHECK_REPLY_SUBJECT = 'Re: [Re:無事 の確認 #c0ffee00] このメールに返信してください';

    #[Test]
    public function recordsAnEmptyReplyAsSafe(): void
    {
        [$world, $contact] = self::sent();
        $uid = $world->mailbox->add(MailFixtures::reply('person1@example.com', "\n> 山田 花子 さん\n", $world->messageIdSentTo('person1@example.com'), 'Re: ' . $world->mailer->sent[0]->subject));

        $world->replyJob()->run($world->clock->now());

        $answered = $world->contactNow($contact);
        $this->assertSame(Notification::SAFE, $answered->answer);
        $this->assertSame('mail', $answered->answerSource);
        $this->assertEquals(new DateTimeImmutable(MailFixtures::DATE), $answered->repliedAt);
        $this->assertNull($answered->nextSendAt);
        $this->assertEquals([['kind' => 'reply', 'body' => '', 'receivedAt' => new DateTimeImmutable(MailFixtures::DATE)]], array_map(
            static fn(array $row): array => ['kind' => $row['kind'], 'body' => $row['body'], 'receivedAt' => $row['receivedAt']],
            $world->replies->forNotification($contact),
        ));
        $this->assertSame([$uid], $world->mailbox->seen);
    }

    #[Test]
    public function checksAThreadReplyFromAnAddressNotContacted(): void
    {
        [$world, $contact] = self::sent();
        $world->mailbox->add(MailFixtures::reply('family@example.net', '', $world->messageIdSentTo('person1@example.com'), 'Re: ' . $world->mailer->sent[0]->subject));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame(Notification::NEEDS_CHECK, $world->contactNow($contact)->answer);
        $this->assertStringContainsString('送り主：family@example.net（連絡を送っていないアドレス）', $world->replies->forNotification($contact)[0]['body']);
    }

    #[Test]
    public function keepsAnEmptyReplyFromTheContactedAddressInAnotherCaseSafe(): void
    {
        [$world, $contact] = self::sent();
        $world->mailbox->add(MailFixtures::reply('PERSON1@EXAMPLE.COM', '', $world->messageIdSentTo('person1@example.com'), 'Re: ' . $world->mailer->sent[0]->subject));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame(Notification::SAFE, $world->contactNow($contact)->answer);
    }

    #[Test]
    public function recordsAWrittenReplyForChecking(): void
    {
        [$world, $contact] = self::sent();
        $world->mailbox->add(MailFixtures::reply('person1@example.com', "足を怪我しました\n\n> 山田 花子 さん\n", $world->messageIdSentTo('person1@example.com'), 'Re: ' . $world->mailer->sent[0]->subject));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame(Notification::NEEDS_CHECK, $world->contactNow($contact)->answer);
        $this->assertSame('足を怪我しました', $world->replies->forNotification($contact)[0]['body']);
    }

    #[Test]
    public function neverWeakensAnAnswer(): void
    {
        [$world, $contact] = self::sent();
        $thread = $world->messageIdSentTo('person1@example.com');
        $world->mailbox->add(MailFixtures::reply('person1@example.com', '足を怪我しました', $thread));
        $world->mailbox->add(MailFixtures::reply('person1@example.com', '', $thread));
        $world->replyJob()->run($world->clock->now());

        $this->assertSame(Notification::NEEDS_CHECK, $world->contactNow($contact)->answer);

        $world->notifications->markChecked($contact, '安否 太郎', $world->clock->now());
        $world->mailbox->add(MailFixtures::reply('person1@example.com', '病院に行きます', $thread));
        $world->replyJob()->run($world->clock->now());

        $checked = $world->contactNow($contact);
        $this->assertSame(Notification::NEEDS_CHECK, $checked->answer);
        $this->assertNull($checked->checkedAt);
        $this->assertNull($checked->checkedBy);
    }

    #[Test]
    public function doesNotCountAnAutoReply(): void
    {
        [$world, $contact] = self::sent();
        $world->mailbox->add(MailFixtures::autoReply('person1@example.com', $world->messageIdSentTo('person1@example.com')));

        $world->replyJob()->run($world->clock->now());

        $auto = $world->contactNow($contact);
        $this->assertNull($auto->answer);
        $this->assertNull($auto->repliedAt);
        $this->assertEquals($world->clock->now(), $auto->autoRepliedAt);

        $world->clock->advance('+60 minutes');
        $world->sender()->sendResends();
        $this->assertSame(2, $world->contactNow($contact)->sentCount);
    }

    #[Test]
    public function doesNotCountAReadReceipt(): void
    {
        [$world, $contact] = self::sent();
        $uid = $world->mailbox->add(MailFixtures::receipt('person1@example.com', $world->messageIdSentTo('person1@example.com')));

        $world->replyJob()->run($world->clock->now());

        $opened = $world->contactNow($contact);
        $this->assertNull($opened->answer);
        $this->assertNull($opened->repliedAt);
        $this->assertNull($opened->autoRepliedAt);
        $this->assertSame(['receipt'], array_column($world->replies->forNotification($contact), 'kind'));
        $this->assertSame([$uid], $world->mailbox->seen);
    }

    #[Test]
    public function listsAReceiptThatMatchesNobody(): void
    {
        [$world] = self::sent();
        $world->mailbox->add(MailFixtures::receipt('stranger@example.net', null, '開封済み: お知らせ'));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame('receipt', $world->replies->unmatched()[0]['kind']);
    }

    #[Test]
    public function marksABouncedAddress(): void
    {
        $world = self::world();
        $contact = $world->contact($world->person('山田 花子', '2221300', addresses: 2));
        $world->sender()->sendFirstContacts();
        $world->mailbox->add(MailFixtures::bounce('person1-2@example.com', $world->messageIdSentTo('person1-2@example.com')));

        $world->replyJob()->run($world->clock->now());

        $this->assertNotNull($world->db->fetchValue("SELECT bounced_at FROM messages WHERE address = 'person1-2@example.com'"));
        $this->assertSame(Notification::SENT, $world->contactNow($contact)->state);
        $world->clock->advance('+60 minutes');
        $world->mailer->clear();
        $world->sender()->sendResends();
        $this->assertSame(['person1@example.com'], $world->mailer->recipients());

        // The other address comes back too, this time without the original Message-ID.
        $world->mailbox->add(MailFixtures::bounce('person1@example.com', null));
        $world->replyJob()->run($world->clock->now());

        $this->assertSame(Notification::FAILED, $world->contactNow($contact)->state);
        $this->assertNull($world->contactNow($contact)->nextSendAt);
        $this->assertSame(['bounce', 'bounce'], array_column($world->replies->forNotification($contact), 'kind'));
    }

    #[Test]
    public function checksABodyItCannotRead(): void
    {
        [$world, $contact] = self::sent();
        $world->mailbox->add(str_replace('charset=Shift_JIS', 'charset=x-sjis', MailFixtures::reply('person1@example.com', '足を骨折しました', $world->messageIdSentTo('person1@example.com'), 'Re: 地震', 'Shift_JIS')));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame(Notification::NEEDS_CHECK, $world->contactNow($contact)->answer);
    }

    #[Test]
    public function checksAReplyWithOnlyAnAttachment(): void
    {
        [$world, $contact] = self::sent();
        $world->mailbox->add(MailFixtures::withAttachment('person1@example.com', $world->messageIdSentTo('person1@example.com'), 'IMG_0001.jpg'));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame(Notification::NEEDS_CHECK, $world->contactNow($contact)->answer);
        $this->assertStringContainsString('IMG_0001.jpg', $world->replies->forNotification($contact)[0]['body']);
    }

    #[Test]
    public function checksWordsInTheSubject(): void
    {
        [$world, $contact] = self::sent();
        $sent = $world->mailer->sent[0];
        $world->mailbox->add(MailFixtures::reply('person1@example.com', '', $sent->messageId, 'Re: [安否確認 #' . $world->contactNow($contact)->token . '] 足を骨折、動けません'));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame(Notification::NEEDS_CHECK, $world->contactNow($contact)->answer);
        $this->assertStringContainsString('足を骨折、動けません', $world->replies->forNotification($contact)[0]['body']);
    }

    #[Test]
    public function keepsAnUnchangedSubjectSafe(): void
    {
        [$world, $contact] = self::sent();
        $sent = $world->mailer->sent[0];
        $world->mailbox->add(MailFixtures::reply('person1@example.com', '', $sent->messageId, 'RE: Re: ' . $sent->subject));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame(Notification::SAFE, $world->contactNow($contact)->answer);
    }

    #[Test]
    public function takesADelayNoticeAsNews(): void
    {
        [$world, $contact] = self::sent();
        $world->mailbox->add(MailFixtures::delay('person1@example.com', $world->messageIdSentTo('person1@example.com')));

        $world->replyJob()->run($world->clock->now());

        $kept = $world->contactNow($contact);
        $this->assertSame(Notification::SENT, $kept->state);
        $this->assertNotNull($kept->nextSendAt);
        $this->assertNull($world->db->fetchValue('SELECT bounced_at FROM messages'));
        $this->assertSame(['delayed'], array_column($world->replies->forNotification($contact), 'kind'));
    }

    #[Test]
    public function keepsReadingPastAMailItCannotRecord(): void
    {
        [$world, $contact] = self::sent();
        $world->db->execute($world->driver === 'mysql'
            ? "CREATE TRIGGER refuse_poison BEFORE INSERT ON replies FOR EACH ROW BEGIN IF NEW.subject = 'poison' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'disk full'; END IF; END"
            : "CREATE TRIGGER refuse_poison BEFORE INSERT ON replies WHEN NEW.subject = 'poison' BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        $poison = $world->mailbox->add(MailFixtures::reply('stranger@example.net', '', null, 'poison'));
        $world->mailbox->add(MailFixtures::reply('person1@example.com', '', $world->messageIdSentTo('person1@example.com'), 'Re: ' . $world->mailer->sent[0]->subject));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame(Notification::SAFE, $world->contactNow($contact)->answer);
        $this->assertContains($poison, $world->mailbox->seen);
        $this->assertSame('unreadable', $world->replies->unmatched()[0]['kind']);
    }

    #[Test]
    public function keepsUnmatchedMail(): void
    {
        [$world] = self::sent();
        $world->mailbox->add(MailFixtures::reply('stranger@example.net', "山田です。私用のアドレスから送ります。無事です。\n", null, '無事です'));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame(1, $world->replies->countUnmatched());
        $this->assertSame('stranger@example.net', $world->replies->unmatched()[0]['fromAddress']);
        $this->assertStringContainsString('私用のアドレス', $world->replies->unmatched()[0]['body']);
    }

    #[Test]
    public function leavesAMailFromASenderContactedEightDaysAgoUnmatched(): void
    {
        // No thread headers and no number in the subject: only the sender could match it, and only within a week.
        [$world, $contact] = self::sent();
        $world->clock->advance('+8 days');
        $world->mailbox->add(MailFixtures::reply('person1@example.com', "無事です。\n", null, 'こんにちは'));

        $world->replyJob()->run($world->clock->now());

        $this->assertNull($world->contactNow($contact)->answer);
        $this->assertSame(1, $world->replies->countUnmatched());
        $this->assertSame('person1@example.com', $world->replies->unmatched()[0]['fromAddress']);
    }

    #[Test]
    public function readsTheSameMailOnce(): void
    {
        [$world, $contact] = self::sent();
        $reply = MailFixtures::reply('person1@example.com', '足を怪我しました', $world->messageIdSentTo('person1@example.com'), messageId: 'r1@phone.example');
        $world->mailbox->add($reply);
        $second = $world->mailbox->add($reply);

        $world->replyJob()->run($world->clock->now());

        $this->assertCount(1, $world->replies->forNotification($contact));
        // Nor listed as a mail that cannot be read, as a failure to record it again would be.
        $this->assertSame(0, $world->replies->countUnmatched());
        $this->assertContains($second, $world->mailbox->seen);
    }

    #[Test]
    public function recordsAMailLeftUnseenByTheLastRunOnce(): void
    {
        [$world, $contact] = self::sent();
        $uid = $world->mailbox->add(MailFixtures::reply('person1@example.com', '足を怪我しました', $world->messageIdSentTo('person1@example.com'), messageId: 'r1@phone.example'));
        $world->replyJob()->run($world->clock->now());
        // As when the run stopped between recording the mail and marking it seen.
        $world->mailbox->markAllUnseen();
        $world->clock->advance('+2 minutes');

        $world->replyJob()->run($world->clock->now());

        $this->assertCount(1, $world->replies->forNotification($contact));
        // Nor listed as a mail that cannot be read, as a failure to record it again would be.
        $this->assertSame(0, $world->replies->countUnmatched());
        $this->assertSame([$uid], $world->mailbox->seen);
    }

    #[Test]
    public function readsAMailWithoutMessageIdOnce(): void
    {
        [$world, $contact] = self::sent();
        $reply = (string) preg_replace('/^Message-ID: .*\R/m', '', MailFixtures::reply('person1@example.com', '足を怪我しました', $world->messageIdSentTo('person1@example.com'), 'Re: ' . $world->mailer->sent[0]->subject));
        $first = $world->mailbox->add($reply);
        $second = $world->mailbox->add($reply);

        $world->replyJob()->run($world->clock->now());

        $this->assertCount(1, $world->replies->forNotification($contact));
        $this->assertSame([$first, $second], $world->mailbox->seen);
    }

    #[Test]
    public function readsAnUnreadableMailOnce(): void
    {
        [$world] = self::sent();
        $world->mailbox->add('not a mail');
        $world->mailbox->add('not a mail');

        $world->replyJob()->run($world->clock->now());

        $this->assertSame(1, $world->replies->countUnmatched());
    }

    #[Test]
    public function recordsAMailItCannotRecordOnce(): void
    {
        [$world] = self::sent();
        $world->db->execute($world->driver === 'mysql'
            ? "CREATE TRIGGER refuse_poison BEFORE INSERT ON replies FOR EACH ROW BEGIN IF NEW.subject = 'poison' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'disk full'; END IF; END"
            : "CREATE TRIGGER refuse_poison BEFORE INSERT ON replies WHEN NEW.subject = 'poison' BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        $poison = MailFixtures::reply('stranger@example.net', '', null, 'poison');
        $world->mailbox->add($poison);
        $world->mailbox->add($poison);

        $world->replyJob()->run($world->clock->now());

        $this->assertCount(1, array_filter($world->replies->unmatched(), static fn(array $mail): bool => $mail['kind'] === 'unreadable'));
    }

    #[Test]
    public function readsOnlyMailSinceTheSettings(): void
    {
        [$world] = self::sent();

        $world->replyJob()->run($world->clock->now());

        $this->assertSame('2009-08-10T20:12:00Z', $world->state->get('imap.since'));
        $this->assertEquals([['since' => $world->clock->now(), 'limit' => 50]], $world->mailbox->asked);

        $world->clock->advance('+1 day');
        $world->replyJob()->run($world->clock->now());

        $this->assertEquals(new DateTimeImmutable('2009-08-10T20:12:00Z'), $world->mailbox->asked[1]['since']);
    }

    #[Test]
    public function keepsUnreadableMail(): void
    {
        [$world] = self::sent();
        $uid = $world->mailbox->add('not a mail');

        $world->replyJob()->run($world->clock->now());

        $this->assertSame('unreadable', $world->replies->unmatched()[0]['kind']);
        $this->assertSame('（読めないメール）', $world->replies->unmatched()[0]['subject']);
        $this->assertSame([$uid], $world->mailbox->seen);
    }

    #[Test]
    public function reportsAMailboxThatCannotBeRead(): void
    {
        [$world] = self::sent();
        $world->mailbox->unavailable = true;

        try {
            $world->replyJob()->run($world->clock->now());
            $this->fail('A mailbox that cannot be read should reach the cron runner');
        } catch (MailboxUnavailable) {
            // expected
        }

        $this->assertSame('Connection to imap.example.co.jp:993 timed out', $world->state->get('imap.last_error'));

        $world->mailbox->unavailable = false;
        $world->replyJob()->run($world->clock->now());

        $this->assertSame('', $world->state->get('imap.last_error'));
        $this->assertSame('2009-08-10T20:12:00Z', $world->state->get('imap.last_checked_at'));
    }

    #[Test]
    public function stopsAfterTheTimeBudget(): void
    {
        [$world] = self::sent();

        for ($i = 0; $i < 5; $i++) {
            $world->mailbox->add(MailFixtures::reply('stranger' . $i . '@example.net', '無事です', null, '無事です'));
        }

        // Two mails take the run past its 60 seconds.
        $world->mailbox->whileMarking = static function () use ($world): void {
            $world->clock->advance('+31 seconds');
        };
        $world->replyJob()->run($world->clock->now());

        $this->assertSame([1, 2], $world->mailbox->seen);
    }

    #[Test]
    public function waitsForTheImapSettings(): void
    {
        [$world] = self::sent();
        $world->settings->save(['imap.host' => '']);

        $world->replyJob()->run($world->clock->now());

        $this->assertSame([], $world->mailbox->asked);
    }

    #[Test]
    public function leavesAReplyToAFreshTestMailForTheCheckCommand(): void
    {
        [$world] = self::sent();
        $world->messages->record(null, 'test', 'admin@example.co.jp', 'check-1@rebuji.example', true, '', $world->clock->now()->modify('-59 minutes'));
        $world->mailbox->add(MailFixtures::reply('admin@example.co.jp', '', 'check-1@rebuji.example', 'Re: [Re:無事 #a1b2c3d4] テスト'));

        $world->replyJob(self::docker())->run($world->clock->now());

        $this->assertSame([], $world->mailbox->seen);
        $this->assertSame(0, $world->replies->countUnmatched());
    }

    #[Test]
    public function dropsAReplyToAnOldTestMail(): void
    {
        [$world] = self::sent();
        $world->messages->record(null, 'test', 'admin@example.co.jp', 'check-1@rebuji.example', true, '', $world->clock->now()->modify('-61 minutes'));
        $uid = $world->mailbox->add(MailFixtures::reply('admin@example.co.jp', '', 'check-1@rebuji.example', 'Re: [Re:無事 #a1b2c3d4] テスト'));

        $world->replyJob(self::docker())->run($world->clock->now());

        $this->assertSame([$uid], $world->mailbox->seen);
        $this->assertSame(0, $world->replies->countUnmatched());
    }

    #[Test]
    public function leavesAReplyKnownOnlyByItsNumberForTheCheckCommand(): void
    {
        // Some mail programs (carrier mail among them) send no In-Reply-To: only the number in the subject tells.
        [$world] = self::sent();
        $world->messages->record(null, 'test', 'admin@example.co.jp', 'check-1@rebuji.example', true, '', $world->clock->now()->modify('-59 minutes'));
        $world->state->set('check.test_number', 'c0ffee00');
        $world->mailbox->add(MailFixtures::reply('admin@example.co.jp', '', null, self::CHECK_REPLY_SUBJECT));

        $world->replyJob(self::docker())->run($world->clock->now());

        $this->assertSame([], $world->mailbox->seen);
        $this->assertSame(0, $world->replies->countUnmatched());
    }

    #[Test]
    public function dropsAReplyKnownOnlyByItsNumberToAnOldTestMail(): void
    {
        [$world] = self::sent();
        $world->messages->record(null, 'test', 'admin@example.co.jp', 'check-1@rebuji.example', true, '', $world->clock->now()->modify('-61 minutes'));
        $world->state->set('check.test_number', 'c0ffee00');
        $uid = $world->mailbox->add(MailFixtures::reply('admin@example.co.jp', '', null, self::CHECK_REPLY_SUBJECT));

        $world->replyJob(self::docker())->run($world->clock->now());

        $this->assertSame([$uid], $world->mailbox->seen);
        $this->assertSame(0, $world->replies->countUnmatched());
    }

    #[Test]
    public function keepsListingRepliesKnownOnlyByTheirNumberOutsideDocker(): void
    {
        [$world] = self::sent();
        $world->messages->record(null, 'test', 'admin@example.co.jp', 'check-1@rebuji.example', true, '', $world->clock->now()->modify('-1 minute'));
        $world->state->set('check.test_number', 'c0ffee00');
        $uid = $world->mailbox->add(MailFixtures::reply('admin@example.co.jp', '', null, self::CHECK_REPLY_SUBJECT));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame([$uid], $world->mailbox->seen);
        $this->assertSame(1, $world->replies->countUnmatched());
    }

    #[Test]
    public function readsANumberedReplyAsBeforeWithoutACheck(): void
    {
        // No number kept: a '#' in the subject alone must not pass for the check's test mail.
        [$world] = self::sent();
        $world->messages->record(null, 'test', 'admin@example.co.jp', 'check-1@rebuji.example', true, '', $world->clock->now()->modify('-1 minute'));
        $uid = $world->mailbox->add(MailFixtures::reply('admin@example.co.jp', '', null, 'Re: [安否確認 #c0ffee00] 地震がありました'));

        $world->replyJob(self::docker())->run($world->clock->now());

        $this->assertSame([$uid], $world->mailbox->seen);
        $this->assertSame(1, $world->replies->countUnmatched());
    }

    #[Test]
    public function leavesAReplyNamingOnlyUnknownMailForTheCheckCommandByItsNumber(): void
    {
        // A relay that rewrites Message-IDs (Amazon SES among them): the reply names mail this copy never recorded.
        [$world] = self::sent();
        $world->messages->record(null, 'test', 'admin@example.co.jp', 'check-1@rebuji.example', true, '', $world->clock->now()->modify('-1 minute'));
        $world->state->set('check.test_number', 'c0ffee00');
        $world->mailbox->add(MailFixtures::reply('admin@example.co.jp', '', 'rewritten-1@relay.example', self::CHECK_REPLY_SUBJECT));

        $world->replyJob(self::docker())->run($world->clock->now());

        $this->assertSame([], $world->mailbox->seen);
        $this->assertSame(0, $world->replies->countUnmatched());
    }

    #[Test]
    public function readsAContactReplyEvenWhenItsSubjectHasTheChecksNumber(): void
    {
        // The reply names the contact mail it answers: that settles it, whatever number the subject carries.
        [$world, $contact] = self::sent();
        $world->messages->record(null, 'test', 'admin@example.co.jp', 'check-1@rebuji.example', true, '', $world->clock->now()->modify('-1 minute'));
        $world->state->set('check.test_number', $world->contactNow($contact)->token);
        $uid = $world->mailbox->add(MailFixtures::reply('person1@example.com', '', $world->messageIdSentTo('person1@example.com'), 'Re: ' . $world->mailer->sent[0]->subject));

        $world->replyJob(self::docker())->run($world->clock->now());

        $this->assertSame(Notification::SAFE, $world->contactNow($contact)->answer);
        $this->assertSame([$uid], $world->mailbox->seen);
    }

    #[Test]
    public function readsOrdinaryRepliesAsBeforeInDocker(): void
    {
        [$world, $contact] = self::sent();
        $world->messages->record(null, 'test', 'admin@example.co.jp', 'check-1@rebuji.example', true, '', $world->clock->now());
        $reply = $world->mailbox->add(MailFixtures::reply('person1@example.com', '', $world->messageIdSentTo('person1@example.com'), 'Re: ' . $world->mailer->sent[0]->subject));
        $stranger = $world->mailbox->add(MailFixtures::reply('stranger@example.net', "無事です。\n", null, '無事です'));

        $world->replyJob(self::docker())->run($world->clock->now());

        $this->assertSame(Notification::SAFE, $world->contactNow($contact)->answer);
        $this->assertSame([$reply, $stranger], $world->mailbox->seen);
        $this->assertSame(1, $world->replies->countUnmatched());
    }

    #[Test]
    public function keepsListingRepliesToTestMailsOutsideDocker(): void
    {
        [$world] = self::sent();
        $world->messages->record(null, 'test', 'admin@example.co.jp', 'check-1@rebuji.example', true, '', $world->clock->now()->modify('-1 minute'));
        $uid = $world->mailbox->add(MailFixtures::reply('admin@example.co.jp', '', 'check-1@rebuji.example', 'Re: [Re:無事 #a1b2c3d4] テスト'));

        $world->replyJob()->run($world->clock->now());

        $this->assertSame([$uid], $world->mailbox->seen);
        $this->assertSame(1, $world->replies->countUnmatched());
    }

    private static function docker(): Environment
    {
        return new Environment(['REBUJI_ENV_CONFIG' => '1']);
    }

    private static function world(): QuakeWorld
    {
        $world = new QuakeWorld('2009-08-10T20:12:00Z');
        $world->settings->save(['imap.host' => 'imap.example.co.jp']);

        return $world;
    }

    /**
     * @return array{QuakeWorld, int}
     */
    private static function sent(): array
    {
        $world = self::world();
        $contact = $world->contact($world->person('山田 花子', '2221300'));
        $world->sender()->sendFirstContacts();

        return [$world, $contact];
    }
}
