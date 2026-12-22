<?php

declare(strict_types=1);

namespace ReBuji\Tests\Mail\Imap;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Mail\Imap\ImapMailbox;
use ReBuji\Mail\Imap\ImapSettings;
use ReBuji\Mail\Imap\Mailbox;
use ReBuji\Tests\Support\FakeImapServer;
use ReBuji\Tests\Support\FakeMailbox;
use ReBuji\Tests\Support\MailFixtures;
use ReBuji\Tests\Support\TemporaryDirectory;

/**
 * answersTo() of the mailbox over IMAP and of FakeMailbox, which stands in for it in most tests: both give the same
 * mails for the same question.
 *
 * @author shimomo
 */
final class MailboxAnswersTest extends TestCase
{
    private const string SINCE = '2026-11-08T00:00:00Z';

    /**
     * 1: a reply already read, 2: nothing to do with it, 3: answered only by the number in its subject, 4: a later reply.
     */
    private const array MAILS = [
        1 => "Subject: Re: hello\r\nIn-Reply-To: <t1@example.jp>\r\n\r\nbody 1\r\n",
        2 => "Subject: hello #12\r\nMessage-ID: <m2@example.com>\r\n\r\nbody 2\r\n",
        3 => "Subject: Re: test #ab12cd34\r\n\r\nbody 3\r\n",
        4 => "Subject: Re: hello\r\nReferences: <t0@example.jp> <t1@example.jp>\r\n\r\nbody 4\r\n",
    ];

    #[Test]
    public function givesTheSameAnswersOverImapAsInMemory(): void
    {
        $dir = TemporaryDirectory::create();
        $memory = new FakeMailbox();

        foreach (self::MAILS as $uid => $raw) {
            file_put_contents($dir . '/' . $uid . '.eml', $raw);
            $this->assertSame($uid, $memory->add($raw));
        }

        touch($dir . '/1.seen');
        $memory->seen = [1];
        $server = FakeImapServer::start($dir);
        $imap = new ImapMailbox(new ImapSettings('127.0.0.1', $server->port(), 'none', 'anpi', 'secret'));

        try {
            foreach ([
                'by its Message-ID, read or not' => ['t1@example.jp', '', 50, [1, 4]],
                'by the number in the subject' => ['', '#ab12cd34', 50, [3]],
                'by either' => ['t1@example.jp', '#ab12cd34', 50, [1, 3, 4]],
                'the oldest up to the limit' => ['t1@example.jp', '#ab12cd34', 2, [1, 3]],
                'none for a mail nobody answered' => ['t9@example.jp', '#00000000', 50, []],
                // An empty value must not match every mail.
                'nothing for nothing asked' => ['', '', 50, []],
            ] as $case => [$messageId, $token, $limit, $uids]) {
                $expected = array_map(static fn(int $uid): array => [$uid, self::MAILS[$uid]], $uids);

                $this->assertSame($expected, self::answers($imap, $messageId, $token, $limit), $case . ' (IMAP)');
                $this->assertSame($expected, self::answers($memory, $messageId, $token, $limit), $case . ' (memory)');
            }
        } finally {
            unset($imap);
            $server->stop();
            TemporaryDirectory::remove($dir);
        }
    }

    #[Test]
    public function readsAnEncodedSubjectInMemoryAsARealServerDoes(): void
    {
        $memory = new FakeMailbox();
        $raw = MailFixtures::reply('admin@example.jp', '', null, 'Re: [Re:無事 の確認 #ab12cd34] このメールに返信してください');
        $memory->add('no mail at all');
        $uid = $memory->add($raw);

        $this->assertStringNotContainsString('ab12cd34', $raw);
        $this->assertSame([[$uid, $raw]], self::answers($memory, '', '#ab12cd34', 50));
        $this->assertSame([], self::answers($memory, '', '#00000000', 50));
    }

    /**
     * @return list<array{int, string}> the number and the text of each mail
     */
    private static function answers(Mailbox $mailbox, string $messageId, string $token, int $limit): array
    {
        $found = [];

        foreach ($mailbox->answersTo(new DateTimeImmutable(self::SINCE), $messageId, $token, $limit) as $mail) {
            $found[] = [$mail->uid, $mail->raw];
        }

        return $found;
    }
}
