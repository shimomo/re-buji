<?php

declare(strict_types=1);

namespace ReBuji\Tests\Announcements;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use ReBuji\Quakes\Notification;
use ReBuji\Replies\IncomingMail;
use ReBuji\Replies\ReplyRepository;
use ReBuji\Tests\Support\FrozenClock;
use ReBuji\Tests\Support\QuakeRecords;
use ReBuji\Tests\Support\TemporaryDirectory;
use ReBuji\Tests\Support\TestApp;

/**
 * @author shimomo
 */
final class AnnouncementPagesTest extends TestCase
{
    #[Test]
    public function keepsAnnouncementsApartFromQuakes(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $records = new QuakeRecords($container);
            $quake = $records->quake('20261105121200', '宮城県沖・最大震度6弱', '2026-11-05T03:12:00Z');
            $announcement = $records->announcement('明日は臨時休業します', '2026-11-05T03:00:00Z');

            $quakes = (string) $app->handle(TestApp::request('GET', '/earthquakes'))->getBody();
            $this->assertStringContainsString('宮城県沖・最大震度6弱', $quakes);
            $this->assertStringNotContainsString('明日は臨時休業します', $quakes);
            $list = (string) $app->handle(TestApp::request('GET', '/announcements'))->getBody();
            $this->assertStringContainsString('明日は臨時休業します', $list);
            $this->assertStringNotContainsString('宮城県沖', $list);

            $this->assertSame(404, $app->handle(TestApp::request('GET', '/earthquakes/' . $announcement))->getStatusCode());
            $this->assertSame(404, $app->handle(TestApp::request('POST', '/earthquakes/' . $announcement . '/delete', TestApp::csrf($container)))->getStatusCode());
            $this->assertSame(404, $app->handle(TestApp::request('GET', '/announcements/' . $quake))->getStatusCode());
            $this->assertNotNull($records->earthquakes->find($announcement));
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function showsWhoRepliedToAnAnnouncement(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $records = new QuakeRecords($container);
            $replies = $container->get(ReplyRepository::class);
            assert($replies instanceof ReplyRepository);
            $at = new DateTimeImmutable('2026-11-05T03:20:00Z');
            $id = $records->announcement('明日の出社について', '2026-11-05T03:00:00Z');
            $records->contact($id, Notification::SENT);
            $answered = $records->contact($id, Notification::SENT);
            $replies->record($answered, IncomingMail::REPLY, 'number', 'person2@example.com', 'Re: 明日の出社について', '明日は自宅待機します。', null, $at);
            $records->notifications->recordAnswer($answered, Notification::NEEDS_CHECK, 'mail', null, null, $at);

            $page = (string) $app->handle(TestApp::request('GET', '/announcements/' . $id))->getBody();

            $this->assertStringContainsString('11月5日 12:00　連絡：明日の出社について', $page);
            $this->assertStringContainsString('返信を求める　対象 2 人', $page);
            $this->assertStringContainsString('返信なし（1 人）', $page);
            $this->assertStringContainsString('返信あり（1 人）', $page);
            $this->assertStringContainsString('「明日は自宅待機します。」', $page);
            $this->assertStringContainsString('12:20 返信', $page);
            $this->assertStringNotContainsString('<span class="tile-label">要確認</span>', $page);
            $this->assertStringNotContainsString('<span class="tile-label">無事</span>', $page);
            $this->assertStringNotContainsString('確認済みにする', $page);
            $this->assertStringContainsString('件名と本文を開く', $page);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function marksAReplyWithNoBody(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $records = new QuakeRecords($container);
            $id = $records->announcement('明日の出社について', '2026-11-05T03:00:00Z');
            $answered = $records->contact($id, Notification::SENT);
            $records->notifications->recordAnswer($answered, Notification::NEEDS_CHECK, 'mail', null, null, new DateTimeImmutable('2026-11-05T12:45:00Z'));
            // No mail came from this one: nothing is said of its words.
            $records->notifications->recordAnswer($records->contact($id, Notification::SENT), Notification::SAFE, 'proxy', '管理 花子', null, new DateTimeImmutable('2026-11-05T12:50:00Z'));

            $page = (string) $app->handle(TestApp::request('GET', '/announcements/' . $id))->getBody();

            $this->assertStringContainsString('21:45 返信（本文なし）', $page);
            $this->assertStringContainsString('21:50 返信<', $page);

            // Still said once an admin's note stands below it, or the note would read as what they wrote.
            $notice = $records->announcement('明日は臨時休業します', '2026-11-05T03:00:00Z', false);
            $told = $records->contact($notice, Notification::SENT);
            $at = new DateTimeImmutable('2026-11-05T03:20:00Z');
            $replies = $container->get(ReplyRepository::class);
            assert($replies instanceof ReplyRepository);
            $replies->record($told, IncomingMail::REPLY, 'thread', 'person1@example.com', 'Re: 明日は臨時休業します', '', null, $at);
            $records->notifications->recordAnswer($told, Notification::NEEDS_CHECK, 'mail', null, null, $at);
            $records->notifications->recordAnswer($told, Notification::SAFE, 'proxy', '管理 花子', '電話で伝えた', $at);

            $page = (string) $app->handle(TestApp::request('GET', '/announcements/' . $notice))->getBody();

            $this->assertStringContainsString('12:20 返信（本文なし）', $page);
            $this->assertStringContainsString('「電話で伝えた」', $page);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function showsWhomANoticeDidNotReach(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $records = new QuakeRecords($container);
            $replies = $container->get(ReplyRepository::class);
            assert($replies instanceof ReplyRepository);
            $at = new DateTimeImmutable('2026-11-05T03:20:00Z');
            $id = $records->announcement('明日は臨時休業します', '2026-11-05T03:00:00Z', false);
            $failed = $records->contact($id);
            $records->notifications->markFailed($failed);
            $conveyed = $records->contact($id);
            $records->notifications->markFailed($conveyed);
            $records->notifications->recordAnswer($conveyed, Notification::SAFE, 'proxy', '管理 花子', '電話で伝えた', $at);
            $records->contact($id);
            $away = $records->contact($id, Notification::SENT);
            $records->notifications->recordAutoReply($away, $at);
            $replies->record($away, IncomingMail::AUTO_REPLY, 'thread', 'person4@example.com', '不在', '12月25日まで不在です。', null, $at);
            $asked = $records->contact($id, Notification::SENT);
            $replies->record($asked, IncomingMail::REPLY, 'number', 'person5@example.com', 'Re: 明日は臨時休業します', '明後日はどうなりますか。', null, $at);
            $records->notifications->recordAnswer($asked, Notification::NEEDS_CHECK, 'mail', null, null, $at);

            $page = (string) $app->handle(TestApp::request('GET', '/announcements/' . $id))->getBody();

            $this->assertStringContainsString('知らせるだけ（再送しない）　対象 5 人', $page);
            $this->assertMatchesRegularExpression('#<span class="tile-n">1</span><span class="tile-label">届かなかった</span><span class="tile-sub">ほかに伝えた 1 人</span>#', $page);
            $this->assertMatchesRegularExpression('#<span class="tile-n">2</span><span class="tile-label">送信済み</span>#', $page);
            $this->assertStringContainsString('電話などで伝えた（1 人）', $page);
            $this->assertStringContainsString('送信待ち（1 人）', $page);
            $this->assertStringContainsString('返信（1 人）', $page);
            $this->assertStringContainsString('自動応答あり', $page);
            $this->assertStringContainsString('自動応答：「12月25日まで不在です。」', $page);
            $this->assertStringContainsString('「明後日はどうなりますか。」', $page);
            $this->assertStringContainsString('管理 花子 さんが代理で記録', $page);
            $this->assertStringNotContainsString('返信なし', $page);
            $this->assertLessThan((int) strpos($page, '送信済み（2 人）'), (int) strpos($page, '届かなかった（1 人）'));

            $list = (string) $app->handle(TestApp::request('GET', '/announcements'))->getBody();
            $this->assertStringContainsString('知らせるだけ・届かなかった 1', $list);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function keepsAReplyToANoticeInSightAfterAnAdminsRecord(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $records = new QuakeRecords($container);
            $replies = $container->get(ReplyRepository::class);
            assert($replies instanceof ReplyRepository);
            $at = new DateTimeImmutable('2026-11-05T03:20:00Z');
            $id = $records->announcement('明日は臨時休業します', '2026-11-05T03:00:00Z', false);
            $contact = $records->contact($id, Notification::SENT);
            $replies->record($contact, IncomingMail::REPLY, 'number', 'person1@example.com', 'Re: 明日は臨時休業します', '明後日はどうなりますか。', null, $at);
            $records->notifications->recordAnswer($contact, Notification::NEEDS_CHECK, 'mail', null, null, $at);

            $app->handle(TestApp::request('POST', '/contacts/' . $contact . '/proxy', ['answer' => 'safe', 'note' => '電話で答えた'] + TestApp::csrf($container)));

            $page = (string) $app->handle(TestApp::request('GET', '/announcements/' . $id))->getBody();
            $this->assertStringContainsString('送信済み（1 人）', $page);
            $this->assertStringContainsString('返信（1 人）', $page);
            $replied = substr($page, (int) strpos($page, '返信（1 人）'));
            $this->assertStringContainsString('「明後日はどうなりますか。」', $replied);
            $this->assertStringContainsString('「電話で答えた」', $replied);
            $this->assertStringContainsString('安否 太郎 さんが代理で記録', $replied);
            $this->assertStringContainsString('<td data-label="返信あり">1</td>', (string) $app->handle(TestApp::request('GET', '/announcements'))->getBody());
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function leavesOutWhatIsNotKnownOfAPerson(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $records = new QuakeRecords($container);
            $id = $records->announcement('明日の出社について', '2026-11-05T03:00:00Z');
            $records->contact($id, Notification::SENT);

            $page = (string) $app->handle(TestApp::request('GET', '/announcements/' . $id))->getBody();

            // No department, and an announcement names no place.
            $this->assertStringContainsString('<div class="person-name">従業員 1</div>', $page);
            $this->assertDoesNotMatchRegularExpression('#<(span|div) class="person-meta">\s*</#', $page);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function saysANoticeIsNotSentOnceRecorded(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $records = new QuakeRecords($container);
            $id = $records->announcement('明日は臨時休業します', '2026-11-05T03:00:00Z', false);
            $records->notifications->recordAnswer($records->contact($id), Notification::SAFE, 'proxy', '管理 花子', null, new DateTimeImmutable('2026-11-05T03:20:00Z'));

            $page = (string) $app->handle(TestApp::request('GET', '/announcements/' . $id))->getBody();

            $this->assertStringContainsString('電話などで伝えた（1 人）', $page);
            $this->assertStringContainsString('送っていません（代理で記録したため）', $page);
            $this->assertStringContainsString('送信待ち（0 人）', $page);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function pointsToUnmatchedMailWhileSomeoneHasNotReplied(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $records = new QuakeRecords($container);
            $replies = $container->get(ReplyRepository::class);
            assert($replies instanceof ReplyRepository);
            $asking = $records->announcement('明日の出社について', '2026-11-05T03:00:00Z');
            $contact = $records->contact($asking, Notification::SENT);
            $informing = $records->announcement('明日は臨時休業します', '2026-11-05T03:00:00Z', false);
            $records->contact($informing, Notification::SENT);
            $at = new DateTimeImmutable('2026-11-05T03:20:00Z');
            $replies->record(null, IncomingMail::REPLY, null, 'stranger@example.net', '件名', '本文', null, $at);
            $warning = 'この連絡を送った後に、照合できなかったメールが 1 通届いています。返信なしの人からのメールかもしれません。';

            $this->assertStringContainsString($warning, (string) $app->handle(TestApp::request('GET', '/announcements/' . $asking))->getBody());
            // Nobody was asked to reply to this one, so nobody is missing.
            $this->assertStringNotContainsString('照合できなかったメールが', (string) $app->handle(TestApp::request('GET', '/announcements/' . $informing))->getBody());

            $records->notifications->recordAnswer($contact, Notification::NEEDS_CHECK, 'mail', null, null, $at);
            $this->assertStringNotContainsString('照合できなかったメールが', (string) $app->handle(TestApp::request('GET', '/announcements/' . $asking))->getBody());
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function deletesAnAnnouncement(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $records = new QuakeRecords($container);
            $id = $records->announcement('明日は臨時休業します', '2026-11-05T03:00:00Z');
            $records->contact($id, Notification::SENT);

            $response = $app->handle(TestApp::request('POST', '/announcements/' . $id . '/delete', TestApp::csrf($container)));

            $this->assertSame('/announcements', $response->getHeaderLine('Location'));
            $this->assertNull($records->earthquakes->find($id));
            $this->assertStringContainsString('連絡の記録を消しました。', (string) $app->handle(TestApp::request('GET', '/announcements'))->getBody());

            // A quake is not deleted from here: its page hands its answers over first.
            $quake = $records->quake('20261105121200', '宮城県沖・最大震度6弱', '2026-11-05T03:12:00Z');
            $this->assertSame(404, $app->handle(TestApp::request('POST', '/announcements/' . $quake . '/delete', TestApp::csrf($container)))->getStatusCode());
            $this->assertNotNull($records->earthquakes->find($quake));
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function recordsThatANoticeWasPassedOn(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $records = new QuakeRecords($container);
            $id = $records->announcement('明日は臨時休業します', '2026-11-05T03:00:00Z', false);
            $contact = $records->contact($id);
            $records->notifications->markFailed($contact);

            $form = (string) $app->handle(TestApp::request('GET', '/contacts/' . $contact . '/proxy'))->getBody();
            $this->assertStringContainsString('電話などで知らせを伝えたときに記録します。', $form);
            $this->assertStringContainsString('伝えたことを記録する', $form);
            $this->assertStringContainsString('今の記録：まだ伝えた記録がありません', $form);
            $this->assertStringContainsString('連絡の画面に戻る', $form);
            $this->assertStringNotContainsString('value="needs_check"', $form);

            $refused = (string) $app->handle(TestApp::request('POST', '/contacts/' . $contact . '/proxy', ['answer' => 'needs_check', 'note' => ''] + TestApp::csrf($container)))->getBody();
            $this->assertStringContainsString('記録する内容を選んでください。', $refused);

            $done = $app->handle(TestApp::request('POST', '/contacts/' . $contact . '/proxy', ['answer' => 'safe', 'note' => '電話で伝えた'] + TestApp::csrf($container)));
            $this->assertSame('/announcements/' . $id, $done->getHeaderLine('Location'));
            $recorded = $records->notifications->find($contact);
            $this->assertSame(Notification::SAFE, $recorded?->answer);
            $this->assertSame('proxy', $recorded?->answerSource);
            $this->assertStringContainsString('今の記録：電話などで伝えた（', (string) $app->handle(TestApp::request('GET', '/contacts/' . $contact . '/proxy'))->getBody());
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function recordsAReplyOnBehalfForAnAnnouncement(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $records = new QuakeRecords($container);
            $id = $records->announcement('明日の出社について', '2026-11-05T03:00:00Z');
            $contact = $records->contact($id, Notification::SENT);

            $form = (string) $app->handle(TestApp::request('GET', '/contacts/' . $contact . '/proxy'))->getBody();

            $this->assertStringContainsString('返信ありとして記録する', $form);
            $this->assertStringContainsString('電話などで返事を聞いたときに、本人の代わりに「返信あり」として記録します。', $form);
            $this->assertStringContainsString('今の記録：まだ返信がありません', $form);
            $this->assertStringContainsString('<a class="pc-link" href="/announcements" aria-current="page">連絡</a>', $form);

            $app->handle(TestApp::request('POST', '/contacts/' . $contact . '/proxy', ['answer' => 'safe', 'note' => ''] + TestApp::csrf($container)));
            $this->assertStringContainsString('今の記録：返信あり（安否 太郎 さんが代理で記録）', (string) $app->handle(TestApp::request('GET', '/contacts/' . $contact . '/proxy'))->getBody());
        } finally {
            TemporaryDirectory::remove($root);
        }
    }

    #[Test]
    public function pointsUnmatchedMailToBothScreens(): void
    {
        [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

        try {
            TestApp::logIn($app, $container);
            $replies = $container->get(ReplyRepository::class);
            assert($replies instanceof ReplyRepository);
            $at = new DateTimeImmutable('2026-11-05T03:20:00Z');
            $replies->record(null, IncomingMail::REPLY, null, 'stranger@example.net', '件名', '本文', null, $at);

            $page = (string) $app->handle(TestApp::request('GET', '/mail/unmatched'))->getBody();

            $this->assertStringContainsString('本人からの安否の知らせや連絡への返信なら、地震か連絡の画面の「代理で記録」で記録してください。', $page);
        } finally {
            TemporaryDirectory::remove($root);
        }
    }
}
