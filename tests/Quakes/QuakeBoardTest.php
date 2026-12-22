<?php

declare(strict_types=1);

namespace ReBuji\Tests\Quakes;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Quakes\Board\BoardRow;
use ReBuji\Quakes\MatchedCity;
use ReBuji\Quakes\Notification;
use ReBuji\Tests\Support\QuakeWorld;

/**
 * The clock is at 2009-08-10T20:12:00Z (5:12 in Tokyo).
 *
 * @author shimomo
 */
final class QuakeBoardTest extends TestCase
{
    #[Test]
    public function sortsPeopleByTheirAnswer(): void
    {
        $world = self::world();
        $set = [
            "answer = 'safe', replied_at = '2009-08-10T20:20:00Z'",
            "answer = 'safe', replied_at = '2009-08-10T20:21:00Z'",
            "answer = 'needs_check', replied_at = '2009-08-10T20:22:00Z'",
            "answer = 'needs_check', replied_at = '2009-08-10T20:23:00Z', checked_at = '2009-08-10T20:30:00Z', checked_by = '安否 太郎'",
            "state = 'sent', sent_count = 1, first_sent_at = '2009-08-10T20:12:00Z', last_sent_at = '2009-08-10T20:12:00Z'",
            "state = 'failed', sent_count = 1",
            "state = 'pending'",
            "state = 'skipped'",
        ];

        foreach ($set as $i => $columns) {
            $id = $world->contact($world->person('従業員 ' . $i, '2221300'));
            $world->db->execute('UPDATE notifications SET ' . $columns . ' WHERE id = ?', [$id]);
        }

        $board = $world->board()->build($world->quake('20090811050711'));

        $this->assertCount(3, $board['noReply']);
        $this->assertCount(1, $board['needsCheck']);
        $this->assertCount(1, $board['checked']);
        $this->assertCount(2, $board['safe']);
        $this->assertSame(7, $board['total']);
    }

    #[Test]
    public function keepsAProxyRecordOfALateQuakeNotSent(): void
    {
        $world = self::world();
        $contact = $world->contact($world->person('山田 花子', '2221300'), state: Notification::HELD);
        $world->notifications->recordAnswer($contact, Notification::NEEDS_CHECK, 'proxy', '安否 太郎', '電話で確認。足をけがしている', $world->clock->now());

        $world->notifications->dismiss($world->contactNow($contact)->earthquakeId);
        $board = $world->board()->build($world->quake('20090811050711'));

        $this->assertCount(1, $board['needsCheck']);
        $this->assertSame(1, $board['total']);
    }

    #[Test]
    public function explainsWhyThereIsNoReply(): void
    {
        $world = self::world();
        $reasons = [
            "state = 'failed', sent_count = 1" => '届かなかった',
            "state = 'sent', sent_count = 1, auto_replied_at = '2009-08-10T20:13:00Z'" => '不在の自動応答だけ',
            "state = 'sent', sent_count = 2, first_sent_at = '2009-08-10T20:12:00Z', last_sent_at = '2009-08-10T21:12:00Z', next_send_at = '2009-08-10T22:12:00Z'" => '5:12 に送信、6:12 に再送（次の再送 7:12）',
            "state = 'sent', sent_count = 1, first_sent_at = '2009-08-10T20:12:00Z', last_sent_at = '2009-08-10T20:12:00Z'" => '5:12 に送信',
            "state = 'pending', not_before = '2009-08-10T20:20:00Z'" => '送信待ち（5:20 に送る予定）',
            "state = 'pending', not_before = '2009-08-10T20:07:00Z'" => '送信待ち（次の cron で送ります）',
            "state = 'held'" => '保留（遅れて届いた地震）',
            "state = 'cancelled', sent_count = 0" => '取消のため送っていません',
            "state = 'cancelled', sent_count = 1, first_sent_at = '2009-08-10T20:12:00Z'" => '5:12 に送信（取消済み）',
        ];

        foreach (array_keys($reasons) as $i => $columns) {
            $id = $world->contact($world->person('従業員 ' . $i, '2221300'));
            $world->db->execute('UPDATE notifications SET ' . $columns . ' WHERE id = ?', [$id]);
        }

        $shown = array_map(static fn(BoardRow $row): string => $row->reason, $world->board()->build($world->quake('20090811050711'))['noReply']);
        sort($shown);
        $expected = array_values($reasons);
        sort($expected);

        $this->assertSame($expected, $shown);
    }

    #[Test]
    public function saysWhenTheLimitHoldsSomeoneBack(): void
    {
        $world = self::world();
        $world->settings->save(['hourly_limit' => '10']);

        for ($i = 0; $i < 10; $i++) {
            $world->messages->record(null, 'test', 'admin@example.com', 'm' . $i . '@example.co.jp', true, '', new DateTimeImmutable('2009-08-10T20:05:00Z'));
        }

        $world->contact($world->person('山田 花子', '2221300'), notBefore: new DateTimeImmutable('2009-08-10T20:07:00Z'));

        $this->assertSame('送信待ち（上限のため 6:05 予定）', $world->board()->build($world->quake('20090811050711'))['noReply'][0]->reason);
    }

    #[Test]
    public function saysWhenTheLimitHoldsBackSomeoneWithManyAddresses(): void
    {
        $world = self::world();
        $world->settings->save(['hourly_limit' => '10']);

        // 2 mails are left this hour; the person needs 4.
        for ($i = 0; $i < 8; $i++) {
            $world->messages->record(null, 'test', 'admin@example.com', 'm' . $i . '@example.co.jp', true, '', new DateTimeImmutable('2009-08-10T20:05:00Z'));
        }

        $world->contact($world->person('山田 花子', '2221300', addresses: 4), notBefore: new DateTimeImmutable('2009-08-10T20:07:00Z'));

        $this->assertSame('送信待ち（上限のため 6:05 予定）', $world->board()->build($world->quake('20090811050711'))['noReply'][0]->reason);
    }

    #[Test]
    public function saysTheLimitHoldsBackEveryoneBehindTheFront(): void
    {
        $world = self::world();
        $world->settings->save(['hourly_limit' => '10']);

        // 3 mails are left. The sender stops at the first person who does not fit, so 佐藤 waits behind 山田.
        for ($i = 0; $i < 7; $i++) {
            $world->messages->record(null, 'test', 'admin@example.com', 'm' . $i . '@example.co.jp', true, '', new DateTimeImmutable('2009-08-10T20:05:00Z'));
        }

        $world->contact($world->person('山田 花子', '2221300', addresses: 4), 6, notBefore: new DateTimeImmutable('2009-08-10T20:07:00Z'));
        $world->contact($world->person('佐藤 一郎', '2221300'), 5, notBefore: new DateTimeImmutable('2009-08-10T20:07:00Z'));

        foreach ($world->board()->build($world->quake('20090811050711'))['noReply'] as $row) {
            $this->assertSame('送信待ち（上限のため 6:05 予定）', $row->reason, $row->name);
        }
    }

    #[Test]
    public function listsTheProblemsFirst(): void
    {
        $world = self::world();

        foreach (["state = 'pending'", "state = 'sent', sent_count = 1, first_sent_at = '2009-08-10T20:12:00Z'", "state = 'sent', sent_count = 1, auto_replied_at = '2009-08-10T20:13:00Z'", "state = 'failed', sent_count = 1"] as $i => $columns) {
            $id = $world->contact($world->person('従業員 ' . $i, '2221300'));
            $world->db->execute('UPDATE notifications SET ' . $columns . ' WHERE id = ?', [$id]);
        }

        $order = array_map(static fn(BoardRow $row): string => $row->name, $world->board()->build($world->quake('20090811050711'))['noReply']);

        $this->assertSame(['従業員 3', '従業員 2', '従業員 1', '従業員 0'], $order);
    }

    #[Test]
    public function showsFoldedPeopleWithTheContactTheyWereFoldedInto(): void
    {
        $world = self::world();
        $person = $world->person('山田 花子', '2221300');
        $first = $world->contact($person);
        $world->db->execute("UPDATE notifications SET answer = 'safe', replied_at = '2009-08-10T20:20:00Z' WHERE id = ?", [$first]);
        $later = $world->otherQuake('20090811050900');
        $world->contact($person, state: Notification::MERGED, quake: $later);
        $world->db->execute('UPDATE notifications SET merged_into_id = ? WHERE earthquake_id = ?', [$first, $later]);

        $board = $world->board()->build($world->quake('20090811050900'));

        $this->assertCount(1, $board['safe']);
        $this->assertSame('駿河湾・最大震度6弱', $board['safe'][0]->foldedInto);
        $this->assertSame($first, $board['safe'][0]->contactId);
    }

    #[Test]
    public function showsTheRepliesOfPeopleToCheck(): void
    {
        $world = self::world();
        $contact = $world->contact($world->person('山田 花子', '2221300'));
        $world->db->execute("UPDATE notifications SET answer = 'needs_check', replied_at = '2009-08-10T20:28:00Z' WHERE id = ?", [$contact]);
        $world->replies->record($contact, 'reply', 'thread', 'person1@example.com', 'Re:', '病院に行きます', null, new DateTimeImmutable('2009-08-10T20:40:00Z'));
        $world->replies->record($contact, 'reply', 'thread', 'person1@example.com', 'Re:', '足を怪我しました', null, new DateTimeImmutable('2009-08-10T20:28:00Z'));
        $world->replies->record($contact, 'reply', 'thread', 'person1@example.com', 'Re:', '', null, new DateTimeImmutable('2009-08-10T20:30:00Z'));

        $row = $world->board()->build($world->quake('20090811050711'))['needsCheck'][0];

        $this->assertSame(['足を怪我しました', '病院に行きます'], $row->bodies);
        $this->assertSame('5:28', $row->repliedAt);
        $this->assertSame('静岡県 掛川市 震度5弱', $row->places);
    }

    #[Test]
    public function marksAnIntensityThatIsTheArea(): void
    {
        $world = self::world();
        $contact = $world->contact($world->person('熱海 三郎', '2220500', '自宅'));
        $world->notifications->updateCities($contact, [
            new MatchedCity('2220500', '自宅', '静岡県 熱海市', '5+', false, MatchedCity::BASIS_AREA),
            new MatchedCity('2221300', '勤務地', '静岡県 掛川市', '5-', false, MatchedCity::BASIS_CITY),
            new MatchedCity('2220700', '実家', '静岡県 伊東市', null, true, MatchedCity::BASIS_AREA),
        ], 6);

        $this->assertSame(
            '静岡県 熱海市 震度5強（地域の震度）、静岡県 掛川市 震度5弱、静岡県 伊東市 震度5弱以上の可能性',
            $world->board()->build($world->quake('20090811050711'))['noReply'][0]->places,
        );
    }

    #[Test]
    public function saysWhenTheQuakeItWasFoldedIntoIsGone(): void
    {
        $world = self::world();
        $contact = $world->contact($world->person('山田 花子', '2221300'));
        // Folded into a contact whose quake was deleted without an answer to hand over.
        $world->db->execute("UPDATE notifications SET state = 'merged', merged_into_id = 999999 WHERE id = ?", [$contact]);

        $this->assertSame('まとめた先の地震の記録を消しました', $world->board()->build($world->quake('20090811050711'))['noReply'][0]->reason);
    }

    #[Test]
    public function showsWhatTheAutoReplySaid(): void
    {
        $world = self::world();
        $contact = $world->contact($world->person('山田 花子', '2221300'));
        $world->db->execute("UPDATE notifications SET auto_replied_at = '2009-08-10T20:20:00Z' WHERE id = ?", [$contact]);
        $world->replies->record($contact, 'auto_reply', 'thread', 'person1@example.com', '自動応答：不在', '11月25日まで出張中です。', null, new DateTimeImmutable('2009-08-10T20:20:00Z'));

        $row = $world->board()->build($world->quake('20090811050711'))['noReply'][0];

        $this->assertSame('不在の自動応答だけ', $row->reason);
        $this->assertSame(['11月25日まで出張中です。'], $row->autoReplies);
        $this->assertSame([], $row->bodies);
    }

    #[Test]
    public function keepsTheAutoReplyAfterTheirOwnReply(): void
    {
        $world = self::world();
        $contact = $world->contact($world->person('山田 花子', '2221300'));
        $world->db->execute("UPDATE notifications SET auto_replied_at = '2009-08-10T20:20:00Z', answer = 'needs_check', replied_at = '2009-08-10T20:40:00Z' WHERE id = ?", [$contact]);
        $world->replies->record($contact, 'auto_reply', 'thread', 'person1@example.com', '自動応答：不在', '11月25日まで出張中です。', null, new DateTimeImmutable('2009-08-10T20:20:00Z'));
        $world->replies->record($contact, 'reply', 'thread', 'person1@example.com', 'Re:', '足を怪我しました', null, new DateTimeImmutable('2009-08-10T20:40:00Z'));

        $row = $world->board()->build($world->quake('20090811050711'))['needsCheck'][0];

        $this->assertSame(['足を怪我しました'], $row->bodies);
        $this->assertSame(['11月25日まで出張中です。'], $row->autoReplies);
    }

    #[Test]
    public function namesWhoLeftTheNoteOnceThePersonsOwnReplyDecides(): void
    {
        $world = self::world();
        $contact = $world->contact($world->person('山田 花子', '2221300'));
        $world->notifications->recordAnswer($contact, Notification::SAFE, 'proxy', '安否 太郎', "電話で無事を確認\n昼まで自宅", new DateTimeImmutable('2009-08-10T20:20:00Z'));

        $row = $world->board()->build($world->quake('20090811050711'))['safe'][0];

        $this->assertSame([["電話で無事を確認\n昼まで自宅"], '安否 太郎 さんが代理で記録', null], [$row->bodies, $row->proxy, $row->earlierNote]);

        $world->replies->record($contact, 'reply', 'thread', 'person1@example.com', 'Re:', '足を怪我しました', null, new DateTimeImmutable('2009-08-10T20:40:00Z'));
        $world->notifications->recordAnswer($contact, Notification::NEEDS_CHECK, 'mail', null, null, new DateTimeImmutable('2009-08-10T20:40:00Z'));

        $row = $world->board()->build($world->quake('20090811050711'))['needsCheck'][0];

        // Among the person's own words, the note would read as one more thing they wrote.
        $this->assertSame([['足を怪我しました'], null, "安否 太郎 さんが代理で残したメモ：「電話で無事を確認\n昼まで自宅」"], [$row->bodies, $row->proxy, $row->earlierNote]);
    }

    #[Test]
    public function showsEachAutoReplyOnce(): void
    {
        $world = self::world();
        $contact = $world->contact($world->person('山田 花子', '2221300'));
        $world->db->execute("UPDATE notifications SET auto_replied_at = '2009-08-10T20:20:00Z' WHERE id = ?", [$contact]);

        // The responder answers the first mail and each resend.
        foreach (['20:20', '21:20', '22:20'] as $time) {
            $world->replies->record($contact, 'auto_reply', 'thread', 'person1@example.com', '自動応答：不在', '11月25日まで出張中です。', null, new DateTimeImmutable('2009-08-10T' . $time . ':00Z'));
        }

        $this->assertSame(['11月25日まで出張中です。'], $world->board()->build($world->quake('20090811050711'))['noReply'][0]->autoReplies);
    }

    #[Test]
    public function marksAnAutoReplyThatWasCut(): void
    {
        $world = self::world();
        $contact = $world->contact($world->person('山田 花子', '2221300'));
        $world->db->execute("UPDATE notifications SET auto_replied_at = '2009-08-10T20:20:00Z' WHERE id = ?", [$contact]);
        $world->replies->record($contact, 'auto_reply', 'thread', 'person1@example.com', '自動応答', str_repeat('あ', 250), null, new DateTimeImmutable('2009-08-10T20:20:00Z'));
        // Exactly the limit: nothing was cut.
        $world->replies->record($contact, 'auto_reply', 'thread', 'person1@example.com', '自動応答', str_repeat('い', 200), null, new DateTimeImmutable('2009-08-10T20:21:00Z'));

        $this->assertSame(
            [str_repeat('あ', 200) . '…', str_repeat('い', 200)],
            $world->board()->build($world->quake('20090811050711'))['noReply'][0]->autoReplies,
        );
    }

    #[Test]
    public function asksTheDatabaseAsOftenForManyPeopleAsForFew(): void
    {
        $world = self::world();
        $later = $world->otherQuake('20090811050900');
        self::addEachKindOfPerson($world, $later);
        $quake = $world->quake('20090811050900');
        $few = $world->statementsDuring(static fn(): array => $world->board()->build($quake));

        self::addEachKindOfPerson($world, $later);
        self::addEachKindOfPerson($world, $later);
        $many = $world->statementsDuring(static fn(): array => $world->board()->build($quake));

        // On MySQL, another server, each question is a wait, and admins open this page again and again after a quake.
        $this->assertSame($few, $many);
        $this->assertSame(9, $world->board()->build($quake)['total']);
    }

    #[Test]
    public function findsTheRepliesWithoutReadingEveryReplyThereIs(): void
    {
        $world = self::world();
        $later = $world->otherQuake('20090811050900');
        self::addEachKindOfPerson($world, $later);

        // Years of replies, auto-replies and bounces to other quakes: reading them all would cost more each year.
        for ($i = 0; $i < 50; $i++) {
            $contact = $world->contact($world->person('過去の人 ' . $i, '2221300'));

            for ($j = 0; $j < 6; $j++) {
                $world->replies->record($contact, 'auto_reply', 'thread', 'someone@example.com', '自動応答', '出張中です。', null, new DateTimeImmutable('2009-08-10T20:20:00Z'));
            }
        }

        $quake = $world->quake('20090811050900');
        $plans = $world->plansDuring('replies', static fn(): array => $world->board()->build($quake));

        $this->assertNotSame([], $plans);

        foreach ($plans as $sql => $plan) {
            $this->assertDoesNotMatchRegularExpression('/\bSCAN (replies|r)\b|Table scan on (replies|r)\b/', $plan, $sql);
        }
    }

    #[Test]
    public function showsTheQuakeAndRepliesOfTheContactEachWasFoldedInto(): void
    {
        $world = self::world();
        $second = $world->otherQuake('20090811050900');
        $third = $world->otherQuake('20090811051000', '茨城県沖・最大震度5弱');

        foreach ([[null, '家が傾きました'], [$second, '水が出ません']] as $i => [$quake, $body]) {
            $person = $world->person('従業員 ' . $i, '2221300');
            $first = $world->contact($person, quake: $quake);
            $world->db->execute("UPDATE notifications SET answer = 'needs_check', answer_source = 'mail', answered_by = '管理 花子', proxy_note = ?, replied_at = '2009-08-10T20:20:00Z' WHERE id = ?", ['メモ ' . $i, $first]);
            $world->replies->record($first, 'reply', 'thread', 'person' . ($i + 1) . '@example.com', 'Re:', $body, null, new DateTimeImmutable('2009-08-10T20:20:00Z'));
            $folded = $world->contact($person, state: Notification::MERGED, quake: $third);
            $world->db->execute('UPDATE notifications SET merged_into_id = ? WHERE id = ?', [$first, $folded]);
        }

        $rows = $world->board()->build($world->quake('20090811051000'))['needsCheck'];

        $this->assertSame(['駿河湾・最大震度6弱', '岩手県沖・最大震度5強'], array_map(static fn(BoardRow $row): ?string => $row->foldedInto, $rows));
        $this->assertSame([['家が傾きました'], ['水が出ません']], array_map(static fn(BoardRow $row): array => $row->bodies, $rows));
        $this->assertSame(['管理 花子 さんが代理で残したメモ：「メモ 0」', '管理 花子 さんが代理で残したメモ：「メモ 1」'], array_map(static fn(BoardRow $row): ?string => $row->earlierNote, $rows));
    }

    /**
     * Adds to the quake one person waiting to be sent to, one who wrote back, and one folded into a contact of the first
     * quake who wrote back there.
     */
    private static function addEachKindOfPerson(QuakeWorld $world, int $quake): void
    {
        $world->contact($world->person('送信待ち', '2221300'), quake: $quake);

        $wrote = $world->contact($world->person('返信あり', '2221300'), quake: $quake);
        $world->db->execute("UPDATE notifications SET answer = 'needs_check', replied_at = '2009-08-10T20:20:00Z' WHERE id = ?", [$wrote]);
        $world->replies->record($wrote, 'reply', 'thread', 'someone@example.com', 'Re:', '足を怪我しました', null, new DateTimeImmutable('2009-08-10T20:20:00Z'));

        $person = $world->person('まとめた人', '2221300');
        $first = $world->contact($person);
        $world->db->execute("UPDATE notifications SET answer = 'needs_check', replied_at = '2009-08-10T20:20:00Z' WHERE id = ?", [$first]);
        $world->replies->record($first, 'reply', 'thread', 'someone@example.com', 'Re:', '家が傾きました', null, new DateTimeImmutable('2009-08-10T20:20:00Z'));
        $folded = $world->contact($person, state: Notification::MERGED, quake: $quake);
        $world->db->execute('UPDATE notifications SET merged_into_id = ? WHERE id = ?', [$first, $folded]);
    }

    #[Test]
    public function sortsANoticeByWhetherItWentOut(): void
    {
        $world = self::world();
        $id = $world->earthquakes->createAnnouncement('明日は臨時休業します', "{名前} さん\n", false, $world->clock->now());
        $at = new DateTimeImmutable('2009-08-10T20:20:00Z');
        $contacts = [];

        foreach (['不達', '伝達', '伝達後に返信', '待ち', '停止', '送信', '応答', '返信', '返信後に伝達'] as $name) {
            $contacts[$name] = $world->contact($world->person($name, '2221300'), 0, quake: $id);
        }

        foreach (['送信', '応答', '返信', '返信後に伝達'] as $name) {
            $world->notifications->markSent($contacts[$name], $world->clock->now(), null);
        }

        $world->notifications->markFailed($contacts['不達']);
        $world->notifications->markFailed($contacts['伝達']);
        $world->notifications->markFailed($contacts['伝達後に返信']);
        $world->notifications->markSkipped($contacts['停止']);

        foreach (['返信', '返信後に伝達'] as $name) {
            $world->replies->record($contacts[$name], 'reply', 'thread', 'someone@example.com', 'Re:', '承知しました。', null, $at);
            $world->notifications->recordAnswer($contacts[$name], Notification::NEEDS_CHECK, 'mail', null, null, $at);
        }

        // An away notice is no reply, also once an admin recorded passing the notice on.
        $world->replies->record($contacts['応答'], 'auto_reply', 'thread', 'someone@example.com', '不在', '出張中です。', null, $at);
        $world->notifications->recordAutoReply($contacts['応答'], $at);

        foreach (['伝達', '伝達後に返信', '応答', '返信後に伝達'] as $name) {
            $world->notifications->recordAnswer($contacts[$name], Notification::SAFE, 'proxy', '管理 花子', '電話で伝えた', $at);
        }

        // Told by phone and sent the mail on, they write back: their answer is what stands from here on.
        $world->replies->record($contacts['伝達後に返信'], 'reply', 'thread', 'someone@example.com', 'Re:', '了解です。', null, $at);
        $world->notifications->recordAnswer($contacts['伝達後に返信'], Notification::NEEDS_CHECK, 'mail', null, null, $at);

        $announcement = $world->earthquakes->find($id);
        $this->assertNotNull($announcement);
        $notice = $world->board()->notice($announcement);

        $this->assertSame(['不達'], self::names($notice['failed']));
        // Not back under those it did not reach, who still have to be told.
        $this->assertSame(['伝達', '伝達後に返信'], self::names($notice['conveyed']));
        $this->assertSame(['待ち'], self::names($notice['pending']));
        $this->assertSame(['送信', '応答', '返信', '返信後に伝達'], self::names($notice['sent']));
        // What they wrote stays under the replies when an admin records passing the notice on afterwards.
        $this->assertSame(['伝達後に返信', '返信', '返信後に伝達'], self::names($notice['replied']));
        $this->assertSame(['承知しました。', '電話で伝えた'], $notice['replied'][2]->bodies);
        $this->assertSame(8, $notice['total']);
        // As the list of announcements counts them.
        $summary = $world->earthquakes->announcementSummaries()[0];
        $this->assertSame([8, 3, 1], [$summary['total'], $summary['replied'], $summary['failed']]);
    }

    /**
     * @param list<BoardRow> $rows
     *
     * @return list<string>
     */
    private static function names(array $rows): array
    {
        return array_map(static fn(BoardRow $row): string => $row->name, $rows);
    }

    private static function world(): QuakeWorld
    {
        return new QuakeWorld('2009-08-10T20:12:00Z');
    }
}
