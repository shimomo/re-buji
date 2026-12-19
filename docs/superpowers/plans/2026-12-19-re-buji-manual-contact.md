# Re:無事 計画 52：手動の連絡（v0.5.0）実装計画

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 管理者が画面から、選んだ従業員にメールで連絡を送れるようにする。連絡ごとに「返信を求める」か「知らせるだけ」かを選べ、結果の画面で返信と届かなかった人を確かめられる。v0.5.0 を出せる状態にする。

**Architecture:**
- 連絡は今の `earthquakes` の表に、種類 `announce` として入れる（設計書 3 章の A と案 1）。件名は `title` に、本文は新しい列 `body` に、返信を求めるかは新しい列 `replies_wanted` に入れる（地震と訓練は 1）。テンプレートは新しい表 `announcement_templates`。マイグレーションは `M0006` の 1 つ
- 送る・1 時間の上限・返信の照合・代理の記録は、今の仕組みを通す。知らせるだけの連絡は、最初の送信で次の再送の時刻を入れない
- 画面は新しい名前空間 `ReBuji\Announcements`（URL は `/announcements`）。結果の画面は `QuakeBoard` を使う。返信を求める連絡は今の `build()`、知らせるだけの連絡は新しい `notice()` で組む。中の名前「earthquakes」と、1 人ごとの連絡を指す「contact」（`ContactsController`、`/contacts/{id}`）は変えない

**Tech Stack:** 計画 51 と同じ。依存は増やさない。

**Spec:** `docs/superpowers/specs/2026-12-12-re-buji-manual-contact-design.md`（以下「設計書」。2026-12-19 に、知らせるだけの連絡を含めて承認）。ここに無いことは、元の設計書 `docs/superpowers/specs/2026-11-05-re-buji-design.md` のとおり

**前の計画：** `docs/superpowers/plans/2026-12-12-re-buji-v0.4.19.md`（計画 51、PR #57 でマージ済み、v0.4.19 はリリース済み）

## 作るもの

| 設計書 | タスク |
|---|---|
| 8 データ、4 テンプレート（記録） | Task 1 |
| 5.3 メール、5.4 送る順、5.5 再送しない、6 引用の取り除き | Task 2 |
| 6 送り主のアドレスだけでの照合 | Task 3 |
| 4 テンプレート（画面） | Task 4 |
| 5.1 流れ、5.2 送る、5.4 確かめる画面で知らせる | Task 5 |
| 5.5 結果、6 代理の記録・照合できなかったメール、7.2 一覧、7.3 結果の画面 | Task 6 |
| 7.1 置き場所、7.4 ホーム、9 文書、版 | Task 7 |

## Global Constraints

- 計画 1〜51 の Global Constraints をすべて引き継ぐ。主なもの：
  - PHP `^8.3`、`setUp` / `tearDown` を使わない、コミットメッセージの末尾に `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`、Psalm errorLevel 1、Pint
  - `src/php-version.php`、`public/index.php`、`bin/cron.php`、`bin/install.sh`、`bin/upgrade.sh` は触らない。`public/` も触らない（CSS は今のクラスを使う：`card`、`tiles`、`tile tile-none|tile-check|tile-ok|tile-all`、`tile-sub`、`alert alert-act|alert-info|alert-stop`、`person`、`muted`、`row-link`、`btn-primary`、`btn-danger`）
- 依存を増やさない。SQLite と MySQL の両方で動く
- 画面は JavaScript を使わない。消すボタンの `data-confirm="…" onsubmit="return confirm(this.dataset.confirm)"` は、今の画面と同じ書き方で使ってよい
- 地震と訓練の動き・画面・メールの文面は変えない。変わるのは次の 4 つだけ：地震の一覧に連絡を出さない（Task 1）、送り主のアドレスだけでの照合（Task 3）、照合できなかったメールの説明の文（Task 6）、メニューに「連絡」を足す（Task 7）
- 設計書の値：件名 1〜100 文字、本文 1〜4000 文字（空白だけは 0 文字と数える）、テンプレートの名前 1〜50 文字、差し込みは `{名前}` だけ、優先度 0、件名の頭は `[連絡 #番号] `、再送の印は `【再送】`、送り主のアドレスでの照合は 7 日（`ReplyMatcher::SENDER_DAYS`）、ホームに出すのは 72 時間
- **[判断]** 英語の名前は announcement。種類の値は `announce` にする（今の種類の欄は 8 文字まで。`contact` は、1 人ごとの連絡（`notifications`）の意味でもう使っている）
- **[判断]** 連絡の件名は `earthquakes.title` に入れる。`{名前}` は埋めずに残し、送るときに埋める。足す列は `body` と `replies_wanted` だけ
- **[判断]** テンプレートの名前には、表の UNIQUE を付けない。重なりは PHP で調べる（前後の空白を除いた文字列が同じなら重なりとみなす）。MySQL の照合順序はカタカナとひらがなを同じとみなすので、UNIQUE にすると SQLite と MySQL で結果が分かれる
- **[判断]** 連絡の 1 人ごとの連絡は、市町村を持たない（`cities` は空）。登録した市町村を結果の画面に出しても、連絡では意味が無いため
- **[判断]** 設計書 5.1 の 1 と 2（文面と送る相手）は、1 つの画面にまとめる。確かめる画面は分ける。「戻る」は、確かめる画面のフォームから `formaction` で `POST /announcements/new` に送り、選んだものを入れたまま入力の画面を返す
- **[判断]** 二度押しを防ぐ印：確かめる画面を出すたびに、セッションの `announcement.nonce` に 16 進 32 桁の値を置く。送るときに一致を確かめてから消す。一致しなければ連絡を作らず、一覧へ戻して「この連絡はもう送ったか、確かめる画面が古くなっています。連絡の一覧を確かめてください。」を出す
- **[判断]** 代理の記録は、連絡でも今と同じ `answer`＝`safe`・`answer_source`＝`proxy` で残す（設計書 8 章では、持ち方は作る人に任せている）。画面に出す言葉は、返信を求める連絡なら「返信あり」、知らせるだけの連絡なら「電話などで伝えた」
- **[判断]** 版は 0.5.0 にする（機能を足し、DB の形を変えるので）

## Review Focus

- 地震の連絡と知らせるだけの連絡の両方が開いている人から、番号もスレッドも無い「承知しました」が届く。このとき地震の連絡は返信ありにならず、照合できなかったメールに回る（Task 3：`leavesASenderOnlyMailUnmatchedWhileAQuakeAndANoticeAreOpen`）
- 0.4.19 の DB を上げた後も、地震と訓練は今のまま読め、返信を求める扱いになる（Task 1：`keepsQuakesAndDrillsAsTheyWereWhenAdded`）
- 確かめる画面の「送る」を 2 度押す、または戻ってから押し直す。それでも連絡は 1 つだけできる（Task 5：`sendsOnceFromTheConfirmPage`）
- 確かめた後、送る前に止めた従業員には送らない（Task 5：`leavesOutPeopleStoppedBeforeSending`）
- 連絡の id で地震の画面を開いたり消したりする、または地震の id で連絡の画面を開くと、404 になる（Task 6：`keepsAnnouncementsApartFromQuakes`）

---

### Task 1：連絡とテンプレートの記録（M0006）

**Files:**
- Create: `migrations/M0006CreateAnnouncementTables.php`
- Modify: `src/Database/Migrations.php`（最後に `new M0006CreateAnnouncementTables()` を足す）
- Modify: `src/Quakes/Earthquake.php`、`src/Quakes/EarthquakeRepository.php`
- Create: `src/Announcements/AnnouncementTemplate.php`、`src/Announcements/AnnouncementTemplateRepository.php`
- Modify: `tests/Support/QuakeRecords.php`（`announcement()` を足す）
- Test: `tests/Database/AnnouncementTablesTest.php`、`tests/Quakes/AnnouncementRecordsTest.php`、`tests/Announcements/AnnouncementTemplateRepositoryTest.php`

**Interfaces:**
- Produces: `Earthquake::KIND_ANNOUNCEMENT = 'announce'`。コンストラクタの最後に `public ?string $body = null, public bool $repliesWanted = true` を足す（今の呼び出しはそのまま通る）。`isAnnouncement(): bool`
- Produces: `EarthquakeRepository::createAnnouncement(string $subject, string $body, bool $repliesWanted, DateTimeImmutable $now): int`。種類 `announce`、`event_id` は NULL、`title` は件名、`detected_at` は `$now`、`delivery` は `Earthquake::AUTO`、`late` は 0
- Produces: `EarthquakeRepository::summaries()` は、形を変えずに連絡を除く
- Produces: `EarthquakeRepository::announcementSummaries(): list<array{announcement: Earthquake, total: int, answered: int, replied: int, failed: int}>`。新しい順。それぞれの数の意味：
  - `total`：`skipped` でない連絡の数
  - `answered`：`answer` のある連絡の数
  - `replied`：`answer_source` が `mail` の連絡の数
  - `failed`：`state` が `failed` で、`answer` の無い連絡の数
- Produces: `final readonly class AnnouncementTemplate(int $id, string $name, string $subject, string $body, bool $repliesWanted)`
- Produces: `AnnouncementTemplateRepository(Database $db, ClockInterface $clock)` に、次のメソッドを置く：
  - `all(): list<AnnouncementTemplate>`（id の順）
  - `find(int $id): ?AnnouncementTemplate`
  - `create(string $name, string $subject, string $body, bool $repliesWanted): int`
  - `update(int $id, string $name, string $subject, string $body, bool $repliesWanted): void`
  - `delete(int $id): void`
  - `nameTaken(string $name, ?int $exceptId = null): bool`（`all()` の名前と PHP の `===` で比べる）
- Produces（テスト用）：`QuakeRecords::announcement(string $subject, string $at, bool $repliesWanted = true, string $body = "{名前} さん\n\n明日は臨時休業します。\n"): int`

- [ ] **Step 1: 失敗するテストを書く**

`tests/Database/AnnouncementTablesTest.php`：

```php
#[Test]
#[DataProvider('drivers')]
public function keepsQuakesAndDrillsAsTheyWereWhenAdded(string $driver): void
{
    $db = TestDatabase::open($driver);
    $before = array_values(array_filter(Migrations::all(), static fn(Migration $migration): bool => $migration->version() !== '0006'));
    (new Migrator($db, $before, new FrozenClock()))->migrate();
    $db->execute(
        "INSERT INTO earthquakes (kind, event_id, title, detected_at, threshold, delivery, late, created_at, updated_at) VALUES ('drill', NULL, '訓練', ?, NULL, 'auto', 0, ?, ?)",
        [self::NOW, self::NOW, self::NOW],
    );
    $drill = $db->lastInsertId();

    (new Migrator($db, Migrations::all(), new FrozenClock()))->migrate();

    $found = (new EarthquakeRepository($db, new FrozenClock()))->find($drill);
    $this->assertNotNull($found);
    $this->assertTrue($found->repliesWanted);
    $this->assertNull($found->body);
    $this->assertFalse($found->isAnnouncement());
}

#[Test]
#[DataProvider('drivers')]
public function keepsTemplatesWhoseNamesOnlyLookAlike(string $driver): void
{
    // MySQL's collation calls カナ and かな the same: a UNIQUE name would refuse one of them there only.
    $db = TestDatabase::open($driver);
    (new Migrator($db, Migrations::all(), new FrozenClock()))->migrate();
    $templates = new AnnouncementTemplateRepository($db, new FrozenClock());

    $templates->create('リンジキュウギョウ', '件名', '本文', false);
    $templates->create('りんじきゅうぎょう', '件名', '本文', false);

    $this->assertCount(2, $templates->all());
}
```

（`drivers()` は `QuakeTablesTest` と同じく `TestDatabase::each()` を返す。`NOW` は `'2026-12-19T00:00:00Z'`）

`tests/Quakes/AnnouncementRecordsTest.php`（どれも `$world = new QuakeWorld('2026-12-19T09:00:00Z');` から始める）：

```php
#[Test]
public function recordsAnAnnouncementWithItsWording(): void
{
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
    $quake = $world->otherQuake('20261219175900');
    $drill = $world->earthquakes->createDrill($world->clock->now());
    $announcement = $world->earthquakes->createAnnouncement('明日は臨時休業します', "{名前} さん\n", true, $world->clock->now());

    $this->assertEqualsCanonicalizing([$quake, $drill], array_map(static fn(array $summary): int => $summary['earthquake']->id, $world->earthquakes->summaries()));
    $this->assertSame([$announcement], array_map(static fn(array $summary): int => $summary['announcement']->id, $world->earthquakes->announcementSummaries()));
}

#[Test]
public function countsHowAnAnnouncementStands(): void
{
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
```

`tests/Announcements/AnnouncementTemplateRepositoryTest.php`：

```php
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
```

- [ ] **Step 2: 失敗することを確かめる**

Run: `vendor/bin/phpunit tests/Database/AnnouncementTablesTest.php tests/Quakes/AnnouncementRecordsTest.php tests/Announcements/AnnouncementTemplateRepositoryTest.php`
Expected: FAIL（`AnnouncementTemplateRepository` と `createAnnouncement()` が無い）

- [ ] **Step 3: マイグレーションを書く**

`M0006CreateAnnouncementTables` の版は `'0006'`、説明は `'手動の連絡とテンプレート'`。`$id`・`$table`・`$time` は `M0003` と同じ書き方にする。文はこの順にする（SQLite では、`ALTER TABLE` の 1 文で足せる列は 1 つだけ）：

```php
'ALTER TABLE earthquakes ADD COLUMN body TEXT NULL',
'ALTER TABLE earthquakes ADD COLUMN replies_wanted INTEGER NOT NULL DEFAULT 1',
"CREATE TABLE announcement_templates (id {$id}, name VARCHAR(255) NOT NULL, subject VARCHAR(255) NOT NULL, body TEXT NOT NULL, replies_wanted INTEGER NOT NULL, created_at {$time} NOT NULL, updated_at {$time} NOT NULL){$table}",
```

クラスの docblock には、名前に UNIQUE を付けない理由を書く（Global Constraints の [判断]）。

- [ ] **Step 4: `Earthquake`・`EarthquakeRepository`・`AnnouncementTemplate`・`AnnouncementTemplateRepository`・`QuakeRecords::announcement()` を作る**

- `EarthquakeRepository::COLUMNS` に `body, replies_wanted` を足す。`hydrate()` では、`replies_wanted` を `(int) … === 1` で読む
- `summaries()` に `WHERE kind <> ?`（値は `Earthquake::KIND_ANNOUNCEMENT`）を足す
- `announcementSummaries()` は、`summaries()` と同じく相関サブクエリで数える
- `QuakeRecords::announcement()` は `createAnnouncement($subject, $body, $repliesWanted, new DateTimeImmutable($at))`

- [ ] **Step 5: 通ることを確かめる**

Run: `vendor/bin/phpunit tests/Database tests/Quakes tests/Announcements && composer analyse`
Expected: すべて通る

- [ ] **Step 6: コミットする**

```bash
git add migrations/M0006CreateAnnouncementTables.php src/Database/Migrations.php src/Quakes/Earthquake.php src/Quakes/EarthquakeRepository.php src/Announcements tests/Support/QuakeRecords.php tests/Database/AnnouncementTablesTest.php tests/Quakes/AnnouncementRecordsTest.php tests/Announcements
git commit -m "feat: keep announcements with the quakes and their templates in a table of their own"
```

---

### Task 2：連絡のメールを送る

**Files:**
- Create: `src/Announcements/AnnouncementWording.php`
- Modify: `src/Mail/NotificationMail.php`（`compose()`）
- Modify: `src/Mail/NotificationSender.php`（`deliver()` は地震を受け取る。知らせるだけの連絡は再送しない）
- Modify: `src/Replies/ReplyText.php`（`CUT_FROM`）
- Test: `tests/Mail/NotificationMailTest.php`、`tests/Mail/NotificationSenderTest.php`、`tests/Replies/ReplyTextTest.php`

**Interfaces:**
- Consumes: `Earthquake::isAnnouncement()`、`$body`、`$repliesWanted`（Task 1）
- Produces: `AnnouncementWording::NAME = '{名前}'`、`AnnouncementWording::fill(string $text, string $name): string`（`{名前}` を名前にする。それ以外の `{…}` はそのまま残す）
- `NotificationSender` の `private function deliver(SendingRun $run, Notification $contact, ?Earthquake $quake, string $kind, array $addresses): Delivery`。呼ぶ 3 か所が、先に `$this->earthquakes->find($contact->earthquakeId)` で地震を引いて渡す（引く回数は今と同じ）

- [ ] **Step 1: 失敗するテストを書く**

`NotificationMailTest` に：

```php
#[Test]
public function writesAnAnnouncement(): void
{
    $first = self::mails()->compose(self::announcement(), self::contact([]), 'first', 'hanako@example.com');
    $resend = self::mails()->compose(self::announcement(), self::contact([]), 'resend', 'hanako@example.com');

    $this->assertSame('[連絡 #a1b2c3d4] 山田 花子 さんへ：明日は臨時休業します', $first->subject);
    $this->assertSame("山田 花子 さん\n\n明日は臨時休業します。\n", $first->body);
    $this->assertSame('[連絡 #a1b2c3d4] 【再送】山田 花子 さんへ：明日は臨時休業します', $resend->subject);
}

private static function announcement(): Earthquake
{
    return new Earthquake(2, Earthquake::KIND_ANNOUNCEMENT, null, '{名前} さんへ：明日は臨時休業します', null, null, null, new DateTimeImmutable('2026-12-19T09:00:00Z'), null, null, null, Earthquake::AUTO, false, null, "{名前} さん\n\n明日は臨時休業します。\n", true);
}
```

`NotificationSenderTest` に：

```php
#[Test]
public function neverResendsANotice(): void
{
    $world = self::world();
    $notice = $world->earthquakes->createAnnouncement('明日は臨時休業します', "{名前} さん\n", false, $world->clock->now());
    $contact = $world->contact($world->person('山田 花子', '2221300'), 0, quake: $notice);

    $world->sender()->sendFirstContacts();
    $world->clock->advance('+3 hours');
    $world->sender()->sendResends();

    $sent = $world->contactNow($contact);
    $this->assertSame(Notification::SENT, $sent->state);
    $this->assertNull($sent->nextSendAt);
    $this->assertCount(1, $world->mailer->sent);
    $this->assertSame('[連絡 #' . $sent->token . '] 明日は臨時休業します', $world->mailer->sent[0]->subject);
}

#[Test]
public function resendsAnAnnouncementThatAsksForReplies(): void
{
    $world = self::world();
    $asking = $world->earthquakes->createAnnouncement('明日の出社について', "{名前} さん\n", true, $world->clock->now());
    $contact = $world->contact($world->person('山田 花子', '2221300'), 0, quake: $asking);

    $world->sender()->sendFirstContacts();
    $this->assertEquals($world->clock->now()->modify('+60 minutes'), $world->contactNow($contact)->nextSendAt);

    $world->clock->advance('+61 minutes');
    $world->sender()->sendResends();

    $this->assertCount(2, $world->mailer->sent);
    $this->assertStringContainsString('【再送】明日の出社について', $world->mailer->sent[1]->subject);
}

#[Test]
public function sendsQuakesBeforeAnnouncements(): void
{
    $world = self::world();
    $notice = $world->earthquakes->createAnnouncement('明日は臨時休業します', "{名前} さん\n", false, $world->clock->now());
    $world->contact($world->person('山田 花子', '2221300'), 0, quake: $notice);
    $world->contact($world->person('佐藤 一郎', '2221300'));

    $world->sender()->sendFirstContacts();

    $this->assertSame(['person2@example.com', 'person1@example.com'], $world->mailer->recipients());
}
```

`ReplyTextTest` に：

```php
#[Test]
public function cutsOurAnnouncementSubjectQuotedWithoutMarks(): void
{
    $this->assertSame('承知しました。', ReplyText::extract("承知しました。\n\n[連絡 #a1b2c3d4] 明日は臨時休業します\n山田 花子 さん\n明日は臨時休業します。\n"));
}
```

- [ ] **Step 2: 失敗することを確かめる**

Run: `vendor/bin/phpunit tests/Mail/NotificationMailTest.php tests/Mail/NotificationSenderTest.php tests/Replies/ReplyTextTest.php`
Expected: FAIL（件名が `[安否確認 #…]` で、知らせるだけの連絡にも次の再送の時刻が入る）

- [ ] **Step 3: 作る**

- `NotificationMail::compose()`：最初に、連絡のときの組み立てを置く。件名は `'[連絡 #' . token . '] '` に、再送なら `【再送】` を付け、`AnnouncementWording::fill($quake->title, 名前)` を続ける。本文は `fill($quake->body ?? '', 名前)`。設定の文面、訓練の印、遅れの一文は使わない
- `NotificationSender::sendFirstContacts()`：`Delivery::Sent` のとき、`$quake !== null && !$quake->repliesWanted` なら次の再送を `null` にする。それ以外は今の `nextResend()` のまま
- `ReplyText::CUT_FROM` の `'/\[安否確認 #/u'` の後に `'/\[連絡 #/u'` を足す。コメントは「Our own subjects, quoted without marks.」

- [ ] **Step 4: 通ることを確かめる**

Run: `vendor/bin/phpunit tests/Mail tests/Replies && composer analyse`
Expected: すべて通る（今のテストも変えずに通る）

- [ ] **Step 5: コミットする**

```bash
git add src/Announcements/AnnouncementWording.php src/Mail/NotificationMail.php src/Mail/NotificationSender.php src/Replies/ReplyText.php tests/Mail/NotificationMailTest.php tests/Mail/NotificationSenderTest.php tests/Replies/ReplyTextTest.php
git commit -m "feat: send announcements under their own number, after the quakes, and never resend one that only informs"
```

---

### Task 3：送り主のアドレスだけでの照合

**Files:**
- Modify: `src/Replies/ReplyMatcher.php`（3 つ目の道）
- Test: `tests/Replies/ReplyMatcherTest.php`

**Interfaces:**
- Consumes: `earthquakes.kind`、`earthquakes.replies_wanted`（Task 1）
- `match()` の形と、スレッド・件名の番号の道は変えない

- [ ] **Step 1: 失敗するテストを書く**

`ReplyMatcherTest` に、次のテストと 2 つの手伝いを足す：

```php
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

    // A week after the notice, only the quake is open.
    $world->clock->advance('+7 days');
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

private static function notice(QuakeWorld $world): int
{
    return $world->earthquakes->createAnnouncement('明日は臨時休業します', "{名前} さん\n", false, $world->clock->now());
}

private static function senderOnly(): IncomingMail
{
    return IncomingMail::parse(MailFixtures::reply('person1@example.com', '承知しました', null, '承知しました'));
}
```

- [ ] **Step 2: 失敗することを確かめる**

Run: `vendor/bin/phpunit tests/Replies/ReplyMatcherTest.php`
Expected: FAIL（今は、返信の無いいちばん新しい連絡に当てる）

- [ ] **Step 3: 3 つ目の道を書き直す**

候補を読み、種類で決める（設計書 6 章）。知らせるだけの連絡は、7 日のあいだ、返信の有無を問わず候補になる：

```php
$rows = $this->db->fetchAll(
    'SELECT n.id AS id, q.kind AS kind FROM notifications n JOIN employee_emails e ON e.employee_id = n.employee_id JOIN earthquakes q ON q.id = n.earthquake_id'
    . ' WHERE e.address_key = ? AND n.sent_count > 0 AND n.last_sent_at >= ? AND (n.replied_at IS NULL OR (q.kind = ? AND q.replies_wanted = 0))'
    . ' ORDER BY n.last_sent_at DESC, n.id DESC',
    [EmployeeRepository::addressKey($mail->fromAddress), Time::format($this->clock->now()->modify('-' . self::SENDER_DAYS . ' days')), Earthquake::KIND_ANNOUNCEMENT],
);
```

候補の中に、`announce` と、それ以外（地震か訓練）の両方があれば `null` を返す。そうでなければ、最初の行を `ReplyMatch(…, 'sender')` にする。候補が無ければ `null`。クラスの docblock に、両方が開いているときは当てない理由（設計書 6 章：知らせへの「承知しました」で地震の連絡を返信ありにしない）を 1 文で書く。

- [ ] **Step 4: 通ることを確かめる**

Run: `vendor/bin/phpunit tests/Replies && composer analyse`
Expected: すべて通る（`matchesTheSenderToTheirLatestUnansweredContact` も変えずに通る）

- [ ] **Step 5: コミットする**

```bash
git add src/Replies/ReplyMatcher.php tests/Replies/ReplyMatcherTest.php
git commit -m "feat: leave a mail matched by its sender alone unmatched while a quake or drill and an announcement are both open"
```

---

### Task 4：テンプレートの画面

**Files:**
- Modify: `src/Announcements/AnnouncementWording.php`（決まりと見本を足す）
- Create: `src/Announcements/AnnouncementDraft.php`、`src/Announcements/AnnouncementTemplatesController.php`
- Create: `templates/announcements/templates.php`（一覧）、`templates/announcements/template.php`（作成と編集）
- Modify: `src/Http/AppFactory.php`（ログインの後のグループに 6 つの道を足す）
- Test: `tests/Announcements/AnnouncementTemplatePagesTest.php`

**Interfaces:**
- Produces（`AnnouncementWording`）：
  - 定数：`SUBJECT_LENGTH = 100`、`BODY_LENGTH = 4000`、`NAME_LENGTH = 50`
  - `SAMPLE_BODY = "{名前} さん\n\n（ここに連絡の内容を書いてください）\n\nこのメールに返信してください。本文は空のままで構いません。\n"`
  - `errors(string $subject, string $body): list<string>`
  - `nameErrors(string $name): list<string>`
- Produces（`final readonly class AnnouncementDraft(string $subject, string $body, bool $repliesWanted)`）：
  - `static fromInput(array $input): self`：件名は `Text::trim()`。本文は `\r\n` と `\r` を `\n` にする。`replies` が `'notice'` のときだけ `repliesWanted` が false
  - `errors(): list<string>`
- 文の決まり（`errors()`、この順）：
  - 件名が 1〜100 文字でない →「件名は 1〜100 文字にしてください。」
  - 本文の空白を除くと空、または本文が 4000 文字を超える →「本文は 1〜4000 文字にしてください。」
  - 件名か本文に `{名前}` 以外の `{…}` がある →「文面に使えない差し込みがあります：」に、その差し込みを重ねずに「、」でつないで続ける
  - `nameErrors()`：`Text::trim()` した後の名前が 1〜50 文字でない →「名前は 1〜50 文字にしてください。」
- 道（`AnnouncementTemplatesController`）：
  - `GET /announcements/templates` → `index`
  - `GET /announcements/templates/new` → `create`
  - `POST /announcements/templates` → `store`
  - `GET /announcements/templates/{id:[0-9]+}` → `edit`
  - `POST /announcements/templates/{id:[0-9]+}` → `update`
  - `POST /announcements/templates/{id:[0-9]+}/delete` → `delete`
  - 無い id は 404
- 画面の名前とメニュー：題は「テンプレート」。ナビは `'current' => 'more', 'page' => 'announcements'`
- フォームの欄：`name`、`subject`、`body`、`replies`（`wanted`・`notice` のラジオ）。ラジオの文言：
  - 「返信を求める（返信の無い人に再送します）」
  - 「知らせるだけ（返信を求めず、再送しません）」
- 名前が重なったら「この名前のテンプレートはもうあります。」。重なりは `nameTaken(Text::trim($name), 編集中の id)` で調べる
- 知らせの文：作ったら「テンプレートを登録しました。」、直したら「テンプレートを直しました。」、消したら「テンプレートを消しました。」。どれも `/announcements/templates` へ戻る
- 一覧の列：名前（編集へのリンク）、件名、返信（「返信を求める」か「知らせるだけ」）。上に「テンプレートを作る」のリンクと、`/announcements` へ戻るリンクを置く。消すボタンは編集の画面の下に置き、`data-confirm="このテンプレートを消しますか？送った連絡の文面は残ります。"` を付ける

- [ ] **Step 1: 失敗するテストを書く**

`tests/Announcements/AnnouncementTemplatePagesTest.php`。どのテストも、`[$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]); TestApp::logIn($app, $container);` で始め、`finally` で `TemporaryDirectory::remove($root)` する。`$templates` は、コンテナから取った `AnnouncementTemplateRepository`：

```php
#[Test]
public function opensANewTemplateWithTheSample(): void
{
    $body = (string) $app->handle(TestApp::request('GET', '/announcements/templates/new'))->getBody();

    $this->assertStringContainsString('（ここに連絡の内容を書いてください）', $body);
    $this->assertStringContainsString('このメールに返信してください。本文は空のままで構いません。', $body);
    $this->assertStringContainsString('name="replies" value="wanted" checked', $body);
}

#[Test]
public function registersATemplate(): void
{
    $response = $app->handle(TestApp::request('POST', '/announcements/templates', ['name' => ' 臨時休業 ', 'subject' => '明日は臨時休業します', 'body' => "{名前} さん\r\n明日は休業です。\r\n", 'replies' => 'notice'] + TestApp::csrf($container)));

    $this->assertSame(302, $response->getStatusCode());
    $this->assertSame('/announcements/templates', $response->getHeaderLine('Location'));
    $all = $templates->all();
    $this->assertEquals([new AnnouncementTemplate($all[0]->id, '臨時休業', '明日は臨時休業します', "{名前} さん\n明日は休業です。\n", false)], $all);
    $list = (string) $app->handle(TestApp::request('GET', '/announcements/templates'))->getBody();
    $this->assertStringContainsString('テンプレートを登録しました。', $list);
    $this->assertStringContainsString('知らせるだけ', $list);
}

#[Test]
public function refusesQuakePlaceholdersALongNameAndATakenName(): void
{
    $templates->create('臨時休業', '明日は臨時休業します', "{名前} さん\n", false);

    $taken = (string) $app->handle(TestApp::request('POST', '/announcements/templates', ['name' => '臨時休業　', 'subject' => '{地震}', 'body' => '  ', 'replies' => 'wanted'] + TestApp::csrf($container)))->getBody();
    $this->assertStringContainsString('この名前のテンプレートはもうあります。', $taken);
    $this->assertStringContainsString('本文は 1〜4000 文字にしてください。', $taken);
    $this->assertStringContainsString('文面に使えない差し込みがあります：{地震}', $taken);

    $long = (string) $app->handle(TestApp::request('POST', '/announcements/templates', ['name' => str_repeat('あ', 51), 'subject' => '件名', 'body' => '本文', 'replies' => 'wanted'] + TestApp::csrf($container)))->getBody();
    $this->assertStringContainsString('名前は 1〜50 文字にしてください。', $long);
    $this->assertCount(1, $templates->all());

    $fifty = $app->handle(TestApp::request('POST', '/announcements/templates', ['name' => str_repeat('あ', 50), 'subject' => str_repeat('件', 100), 'body' => '本文', 'replies' => 'wanted'] + TestApp::csrf($container)));
    $this->assertSame(302, $fifty->getStatusCode());
}

#[Test]
public function editsAndDeletesATemplate(): void
{
    $id = $templates->create('臨時休業', '明日は臨時休業します', "{名前} さん\n", false);

    $form = (string) $app->handle(TestApp::request('GET', '/announcements/templates/' . $id))->getBody();
    $this->assertStringContainsString('value="臨時休業"', $form);
    $this->assertStringContainsString('name="replies" value="notice" checked', $form);

    // Its own name is not taken.
    $updated = $app->handle(TestApp::request('POST', '/announcements/templates/' . $id, ['name' => '臨時休業', 'subject' => '本日は臨時休業します', 'body' => "{名前} さん\n", 'replies' => 'notice'] + TestApp::csrf($container)));
    $this->assertSame(302, $updated->getStatusCode());
    $this->assertSame('本日は臨時休業します', $templates->find($id)?->subject);

    $deleted = $app->handle(TestApp::request('POST', '/announcements/templates/' . $id . '/delete', TestApp::csrf($container)));
    $this->assertSame('/announcements/templates', $deleted->getHeaderLine('Location'));
    $this->assertNull($templates->find($id));
    $this->assertSame(404, $app->handle(TestApp::request('GET', '/announcements/templates/' . $id))->getStatusCode());
}
```

- [ ] **Step 2: 失敗することを確かめる**

Run: `vendor/bin/phpunit tests/Announcements/AnnouncementTemplatePagesTest.php`
Expected: FAIL（道が無く 404）

- [ ] **Step 3: 作る**

新しく作る画面には、作るときの初めの値として、名前と件名は空、本文は `SAMPLE_BODY`、返信は `wanted` を入れる。入力の誤りがあるときは 200 で同じフォームを返し、入力した値を残し、上に `alert alert-stop` の `<ul>` で誤りを並べる（`drills/new.php` と同じ形）。

- [ ] **Step 4: 通ることを確かめる**

Run: `vendor/bin/phpunit tests/Announcements && composer analyse && composer lint`
Expected: すべて通る

- [ ] **Step 5: コミットする**

```bash
git add src/Announcements src/Http/AppFactory.php templates/announcements tests/Announcements
git commit -m "feat: let admins keep shared announcement templates that remember whether replies are wanted"
```

---

### Task 5：連絡を送る画面

**Files:**
- Create: `src/Announcements/RecipientChoice.php`、`src/Announcements/AnnouncementSendController.php`
- Create: `templates/announcements/new.php`（文面と送る相手）、`templates/announcements/confirm.php`
- Modify: `src/Http/AppFactory.php`
- Test: `tests/Announcements/AnnouncementSendPagesTest.php`

**Interfaces:**
- Consumes: `AnnouncementDraft`、`AnnouncementWording`、`AnnouncementTemplateRepository`（Task 1・4）、`EarthquakeRepository::createAnnouncement()`（Task 1）、`NotificationRepository::create()`、`RateLimit::remaining()`、`Settings::int('hourly_limit')`、`Session`、`Flash`
- Produces（`final readonly class RecipientChoice(bool $everyone, list<string> $departments, list<string> $prefectures, list<string> $cities, list<int> $employeeIds)`）：
  - `static fromInput(array $input): self`。欄：`everyone`（`'1'` のとき true）、`departments[]`、`prefectures[]`（都道府県のコード）、`cities[]`（市町村のコード）、`employees[]`。文字列でない値は捨てる
  - `isEmpty(): bool`：どれも選んでいない
  - `pick(list<Employee> $active): list<Employee>`：どれかに当たる人を `$active` の順に返す。部署は文字列が同じなら当たる。都道府県は、登録した市町村のどれかの `Cities::find()->prefectureCode` が当たれば当たる。市町村はコードが同じなら当たる
  - `static departmentsOf(list<Employee>): list<string>`：空でない部署を重ねずに、`sort()` の順で返す
  - `static regionsOf(list<Employee>): list<array{code: string, name: string, cities: list<array{code: string, name: string}>}>`：登録のある都道府県と市町村だけを、コードの順で返す
- 道（`AnnouncementSendController`）：
  - `GET /announcements/new` → `create`（`?template=ID` で、そのテンプレートを入れる。無い id は無視して空で開く）
  - `POST /announcements/new` → `back`（送られた値を入れたまま、入力の画面を返す）
  - `POST /announcements/confirm` → `confirm`
  - `POST /announcements` → `store`
- 入力の画面（`new.php`）：
  - 上にテンプレートへのリンクを並べる（`/announcements/new?template=ID`、名前）
  - 文面の欄は Task 4 と同じ名前と文言。返信の初めの値は `wanted`
  - 送る相手は次の 4 つ：
    - 「全員（N 人）」のチェック（`everyone`）
    - 部署のチェック（`departments[]`）
    - 地域：都道府県ごとに「（都道府県名）の全体」のチェック（`prefectures[]`）と、その市町村のチェック（`cities[]`。文言は `CityChoice::label()`）
    - 一人ずつ：名前（部署）のチェック（`employees[]`）
  - ボタンは「確かめる」（`POST /announcements/confirm`）。有効な人がいないときは「送れる従業員がいません。」と、従業員を追加する画面へのリンクを出し、フォームは出さない
- 誤り：
  - 文面は `AnnouncementDraft::errors()`
  - 何も選んでいなければ「送る相手を選んでください。」
  - 選んだが当たる人が 0 人なら「選んだ条件に当たる人がいません。」
  - 誤りがあれば、確かめる画面に進まず、入力の画面を値を入れたまま返す
- 確かめる画面（`confirm.php`）。上から次の順に出す：
  1. 送り方。知らせるだけなら `<p class="alert alert-act">知らせるだけの連絡です。返信の無い人に再送しません。読んだかどうかは分かりません。</p>`、返信を求めるなら `<p class="alert alert-info">返信を求める連絡です。返信の無い人には、設定のとおりに再送します。</p>`
  2. 件名と本文の見本（`{名前}` に 1 人目の名前を入れる）
  3. 「送る相手：N 人」と、名前（部署）の一覧
  4. 「送る通数：M 通（1 時間の上限 L 通、いま送れるのは R 通）」。M はアドレスの数の和、L は `hourly_limit`、R は `max(0, RateLimit::remaining(now))`。M > R なら「上限を超える分は、時間をかけて順に送ります。」を足す
  5. いつも「送った直後に地震が起きると、上限のため、地震の連絡が遅れることがあります。」
  6. 隠し欄：すべての入力と `nonce`
  7. ボタン：「送る」（`btn-primary`、`POST /announcements`）と「戻る」（`formaction` で `POST /announcements/new`）
- 送る（`store`）：
  1. 先にセッションの `announcement.nonce` と比べる。空、または違えば、何も作らずに `/announcements` へ戻し、Global Constraints の文を Flash に出す。一致したら消す
  2. 文面と送る相手を、今の有効な従業員でもう一度調べる。誤りがあれば入力の画面を返す
  3. 1 つのトランザクションで、`createAnnouncement($draft->subject, $draft->body, $draft->repliesWanted, $now)` と、1 人ずつの `create($id, $employee, [], 0, Notification::PENDING, $now)` を作る
  4. Flash に「連絡を N 人に送ります。cron が順に送ります。」を出し、`/announcements/{id}` へ移る
- ナビ：`'current' => 'more', 'page' => 'announcements'`。画面の題は「新しい連絡」と「送る前に確かめる」

- [ ] **Step 1: 失敗するテストを書く**

`tests/Announcements/AnnouncementSendPagesTest.php`。前置きは Task 4 と同じ。手伝いは次の 4 つ：

```php
private const array NOTICE = ['subject' => '{名前} さんへ：明日は臨時休業します', 'body' => "{名前} さん\r\n\r\n明日は臨時休業します。\r\n", 'replies' => 'notice'];

/**
 * Three active people (山田 花子 has two addresses) and one stopped.
 *
 * @return array{int, int, int}
 */
private static function people(ContainerInterface $container): array
{
    $employees = $container->get(EmployeeRepository::class);
    assert($employees instanceof EmployeeRepository);
    $hanako = $employees->create(new EmployeeInput('山田 花子', '静岡支店', ['hanako@example.com', 'hanako2@example.com'], [new EmployeeCity('2221300', '勤務地')], '', true));
    $ichiro = $employees->create(new EmployeeInput('佐藤 一郎', '本社', ['ichiro@example.com'], [new EmployeeCity('1310100', '')], '', true));
    $jiro = $employees->create(new EmployeeInput('鈴木 二郎', '本社', ['jiro@example.com'], [new EmployeeCity('1310100', '')], '', true));
    $employees->create(new EmployeeInput('停止 三郎', '本社', ['saburo@example.com'], [new EmployeeCity('1310100', '')], '', false));

    return [$hanako, $ichiro, $jiro];
}

/**
 * @param array<string, mixed> $fields
 */
private static function post(ContainerInterface $container, string $path, array $fields): ServerRequestInterface
{
    return TestApp::request('POST', $path)->withParsedBody($fields + TestApp::csrf($container));
}

private static function nonce(string $page): string
{
    preg_match('/name="nonce" value="([0-9a-f]{32})"/', $page, $found);

    return $found[1] ?? throw new LogicException('No nonce on the page');
}
```

テスト：

```php
#[Test]
public function startsFromATemplate(): void
{
    self::people($container);
    $templates = $container->get(AnnouncementTemplateRepository::class);
    assert($templates instanceof AnnouncementTemplateRepository);
    $id = $templates->create('臨時休業', '{名前} さんへ：明日は臨時休業します', "{名前} さん\n明日は休業です。\n", false);

    $blank = (string) $app->handle(TestApp::request('GET', '/announcements/new'))->getBody();
    $this->assertStringContainsString('href="/announcements/new?template=' . $id . '"', $blank);
    $this->assertStringContainsString('name="replies" value="wanted" checked', $blank);
    $this->assertStringContainsString('name="departments[]" value="静岡支店"', $blank);
    $this->assertStringNotContainsString('停止 三郎', $blank);

    $filled = (string) $app->handle(TestApp::request('GET', '/announcements/new')->withQueryParams(['template' => (string) $id]))->getBody();
    $this->assertStringContainsString('value="{名前} さんへ：明日は臨時休業します"', $filled);
    $this->assertStringContainsString("{名前} さん\n明日は休業です。\n", $filled);
    $this->assertStringContainsString('name="replies" value="notice" checked', $filled);
}

#[Test]
public function confirmsEveryoneWhatWasPickedReaches(): void
{
    self::people($container);
    $tokyo = Cities::find('1310100')?->prefectureCode;
    $this->assertNotNull($tokyo);

    $page = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE + ['departments' => ['静岡支店'], 'prefectures' => [$tokyo]]))->getBody();

    $this->assertStringContainsString('知らせるだけの連絡です。返信の無い人に再送しません。読んだかどうかは分かりません。', $page);
    $this->assertStringContainsString('山田 花子 さんへ：明日は臨時休業します', $page);
    $this->assertStringContainsString('送る相手：3 人', $page);
    $this->assertStringContainsString('鈴木 二郎', $page);
    $this->assertStringNotContainsString('停止 三郎', $page);
    $this->assertMatchesRegularExpression('/送る通数：4 通（1 時間の上限 100 通、いま送れるのは \d+ 通）/', $page);
    $this->assertStringContainsString('送った直後に地震が起きると、上限のため、地震の連絡が遅れることがあります。', $page);
    $this->assertStringContainsString('formaction="/announcements/new"', $page);
}

#[Test]
public function refusesNobodyAndQuakePlaceholders(): void
{
    self::people($container);

    $nobody = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE))->getBody();
    $this->assertStringContainsString('送る相手を選んでください。', $nobody);
    $this->assertStringContainsString('name="subject"', $nobody);

    $nobodyThere = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE + ['departments' => ['大阪支店']]))->getBody();
    $this->assertStringContainsString('選んだ条件に当たる人がいません。', $nobodyThere);

    $quakeWords = (string) $app->handle(self::post($container, '/announcements/confirm', ['subject' => '{地震}', 'body' => '本文', 'replies' => 'wanted', 'everyone' => '1']))->getBody();
    $this->assertStringContainsString('文面に使えない差し込みがあります：{地震}', $quakeWords);
}

#[Test]
public function goesBackWithWhatWasPicked(): void
{
    self::people($container);

    $page = (string) $app->handle(self::post($container, '/announcements/new', self::NOTICE + ['departments' => ['静岡支店']]))->getBody();

    $this->assertStringContainsString('value="{名前} さんへ：明日は臨時休業します"', $page);
    $this->assertStringContainsString('name="departments[]" value="静岡支店" checked', $page);
    $this->assertStringContainsString('name="replies" value="notice" checked', $page);
}

#[Test]
public function sendsOnceFromTheConfirmPage(): void
{
    [$hanako, $ichiro] = self::people($container);
    $fields = self::NOTICE + ['employees' => [(string) $hanako, (string) $ichiro]];
    $nonce = self::nonce((string) $app->handle(self::post($container, '/announcements/confirm', $fields))->getBody());

    $sent = $app->handle(self::post($container, '/announcements', $fields + ['nonce' => $nonce]));

    $records = new QuakeRecords($container);
    $summaries = $records->earthquakes->announcementSummaries();
    $this->assertCount(1, $summaries);
    $announcement = $summaries[0]['announcement'];
    $this->assertSame('/announcements/' . $announcement->id, $sent->getHeaderLine('Location'));
    $this->assertSame('{名前} さんへ：明日は臨時休業します', $announcement->title);
    $this->assertSame("{名前} さん\n\n明日は臨時休業します。\n", $announcement->body);
    $this->assertFalse($announcement->repliesWanted);
    $contacts = $records->notifications->forEarthquake($announcement->id);
    $this->assertSame([$hanako, $ichiro], array_map(static fn(Notification $contact): ?int => $contact->employeeId, $contacts));
    $this->assertSame(0, $contacts[0]->priority);
    $this->assertSame(Notification::PENDING, $contacts[0]->state);
    $this->assertSame([], $contacts[0]->cities);
    $this->assertSame('連絡を 2 人に送ります。cron が順に送ります。', TestApp::session($container)->get('flash'));

    $again = $app->handle(self::post($container, '/announcements', $fields + ['nonce' => $nonce]));
    $this->assertSame('/announcements', $again->getHeaderLine('Location'));
    $this->assertCount(1, $records->earthquakes->announcementSummaries());
    $this->assertSame('この連絡はもう送ったか、確かめる画面が古くなっています。連絡の一覧を確かめてください。', TestApp::session($container)->get('flash'));
}

#[Test]
public function leavesOutPeopleStoppedBeforeSending(): void
{
    [$hanako, $ichiro, $jiro] = self::people($container);
    $fields = self::NOTICE + ['everyone' => '1'];
    $nonce = self::nonce((string) $app->handle(self::post($container, '/announcements/confirm', $fields))->getBody());
    $employees = $container->get(EmployeeRepository::class);
    assert($employees instanceof EmployeeRepository);
    $employees->update($jiro, new EmployeeInput('鈴木 二郎', '本社', ['jiro@example.com'], [new EmployeeCity('1310100', '')], '', false));

    $app->handle(self::post($container, '/announcements', $fields + ['nonce' => $nonce]));

    $records = new QuakeRecords($container);
    $contacts = $records->notifications->forEarthquake($records->earthquakes->announcementSummaries()[0]['announcement']->id);
    $this->assertSame([$hanako, $ichiro], array_map(static fn(Notification $contact): ?int => $contact->employeeId, $contacts));
}

#[Test]
public function warnsWhenTheHourCannotTakeThemAll(): void
{
    self::people($container);
    $settings = $container->get(Settings::class);
    assert($settings instanceof Settings);
    $settings->save(['hourly_limit' => '2']);

    $page = (string) $app->handle(self::post($container, '/announcements/confirm', self::NOTICE + ['everyone' => '1']))->getBody();

    $this->assertStringContainsString('上限を超える分は、時間をかけて順に送ります。', $page);
}
```

- [ ] **Step 2: 失敗することを確かめる**

Run: `vendor/bin/phpunit tests/Announcements/AnnouncementSendPagesTest.php`
Expected: FAIL（道が無く 404）

- [ ] **Step 3: 作る**

確かめる画面と送るときは、同じ `RecipientChoice::pick()` を、その時の有効な従業員に使う。隠し欄の配列は、`name="departments[]"` のように 1 つずつ出す。

- [ ] **Step 4: 通ることを確かめる**

Run: `vendor/bin/phpunit tests/Announcements && composer analyse && composer lint`
Expected: すべて通る

- [ ] **Step 5: コミットする**

```bash
git add src/Announcements src/Http/AppFactory.php templates/announcements tests/Announcements/AnnouncementSendPagesTest.php
git commit -m "feat: write an announcement, pick who gets it, and send it once from a page that shows what will go out"
```

---

### Task 6：連絡の一覧と結果の画面、代理の記録

**Files:**
- Create: `src/Announcements/AnnouncementsController.php`
- Create: `templates/announcements/index.php`、`templates/announcements/show.php`、`templates/announcements/summary.php`
- Modify: `src/Quakes/Board/QuakeBoard.php`（`notice()` を足す）、`src/Quakes/QuakeHeading.php`
- Modify: `src/Quakes/EarthquakesController.php`（連絡の id は、`show` と `delete` で 404）
- Modify: `src/Quakes/ContactsController.php`、`templates/contacts/proxy.php`
- Modify: `templates/mail/unmatched.php`
- Modify: `src/Http/AppFactory.php`
- Test: `tests/Announcements/AnnouncementPagesTest.php`

**Interfaces:**
- Consumes: `EarthquakeRepository::announcementSummaries()`（Task 1）、`QuakeBoard::build()`、`ReplyRepository::countUnmatchedForQuake()`
- Produces: `QuakeBoard::notice(Earthquake $announcement): array{failed: list<BoardRow>, conveyed: list<BoardRow>, pending: list<BoardRow>, sent: list<BoardRow>, replied: list<BoardRow>, total: int}`。`skipped` は数えない。分け方は次のとおり（`failed`・`conveyed`・`pending`・`sent` は重ならない。`replied` は重ねて数える）：
  - `conveyed`：`answerSource` が `proxy` で、`state` が `sent` でない
  - `failed`：残りのうち `state` が `failed`
  - `pending`：残りのうち `state` が `pending` か `held`
  - `sent`：`state` が `sent`
  - `replied`：`answerSource` が `mail`
- 理由の文：
  - 送信済み：「G:i に送信」。自動応答があれば「（自動応答あり）」を足す
  - 届かなかった：「届かなかった」
  - 送信待ち：今の `reason()` と同じ
  - 代理で記録した送信待ち：「送っていません（代理で記録したため）」
  - 本文・自動応答・代理の記録の行は、`build()` と同じ作り方にする
- Produces: `QuakeHeading::heading()` は、連絡なら `n月j日 G:i　連絡：件名`（`G:i` の後は全角の空白）を返す。`basis()` は、連絡なら `null`
- 道（`AnnouncementsController`）：
  - `GET /announcements` → `index`
  - `GET /announcements/{id:[0-9]+}` → `show`（連絡でなければ 404）
  - `POST /announcements/{id:[0-9]+}/delete` → `delete`（連絡でなければ 404。消したら Flash に「連絡の記録を消しました。」を出し、`/announcements` へ戻る）
- 一覧（`index.php`、題は「連絡」）：
  - 上のカードに「新しい連絡を送る」（`/announcements/new`）と「テンプレート」（`/announcements/templates`）を置く
  - 表の列は、送った時刻（`Y-m-d H:i`、東京）、件名（結果へのリンク）、対象、返信あり、返信なし
  - 返信を求める連絡の行：返信ありは `answered`、返信なしは `total - answered`
  - 知らせるだけの連絡の行：返信ありは `replied`、返信なしの欄は「知らせるだけ・届かなかった {failed}」
  - 連絡が無いときは「まだ連絡はありません。」
- 見出しのカード（`summary.php`。`$link` は地震と同じ意味）：見出しは `QuakeHeading::heading()`。その下の `muted` の行とタイルは次のとおり
  - 返信を求める連絡：行は「返信を求める　対象 N 人」。タイルは、返信なし（`tile-none`）、返信あり（`tile-ok`。`needsCheck`・`checked`・`safe` の人数の和）、対象（`tile-all`）
  - 知らせるだけの連絡：行は「知らせるだけ（再送しない）　対象 N 人」。タイルは、届かなかった（`tile-none`。`conveyed` がいれば `<span class="tile-sub">ほかに伝えた N 人</span>`）、送信待ち（`tile-check`）、送信済み（`tile-ok`）、返信（`tile-all`）
- 結果の画面（`show.php`、ナビは `'current' => 'more', 'page' => 'announcements'`）。見出しのカード（`link` は false）の下に、次の順に出す：
  - 返信を求める連絡：
    1. 照合できなかったメールの知らせ。返信なしの人がいて、照合できなかったメールが 1 通以上あるときだけ「この連絡を送った後に、照合できなかったメールが N 通届いています。返信なしの人からのメールかもしれません。」と、一覧へのリンクを出す
    2. 「返信なし（N 人）」：`quakes/people`、20 人まで、`detail` は `reason`
    3. 「返信あり（N 人）」：`needsCheck`・`checked`・`safe` をこの順につないだもの。`detail` は `replied`
  - 知らせるだけの連絡：
    1. 「届かなかった（N 人）」。その下に、`conveyed` がいれば `<details><summary>電話などで伝えた（N 人）</summary>…</details>`
    2. 「送信待ち（N 人）」
    3. 「送信済み（N 人）」。いれば `<details><summary>一覧を開く</summary>…</details>`
    4. 「返信（N 人）」。`detail` は `replied`
  - どちらも最後に次の 2 つを置く：
    - 「送った文面」：`<details><summary>件名と本文を開く</summary>` に件名と本文（`{名前}` は埋めずにそのまま。本文は改行を残す）
    - 「記録の削除」：「古い連絡の記録は、個人の情報を残しすぎないように消せます（連絡、送ったメール、返信）。」とボタン「この連絡の記録を消す」。`data-confirm` は「この連絡と返信の記録をすべて消します。元に戻せません。消しますか？」
  - 「要確認」「無事」「確認済みにする」は出さない（行は `check` を false で入れる）
- `EarthquakesController`：`show` と `delete` で、連絡なら 404
- `ContactsController`。連絡のときだけ、次のように変える（地震と訓練は今のまま）：
  - `proxy`：受け付けるのは `safe` だけ。それ以外のときの誤りは「記録する内容を選んでください。」
  - `record()`：
    - 返信を求める連絡：答えが無ければ「今の記録：まだ返信がありません」、あれば「今の記録：返信あり（本人のメール）」か「今の記録：返信あり（X さんが代理で記録）」
    - 知らせるだけの連絡：答えが無ければ「今の記録：まだ伝えた記録がありません」、メールなら「今の記録：返信あり（本人のメール）」、代理なら「今の記録：電話などで伝えた（X さんが代理で記録）」
  - `backTo()`：`home` でなければ `/announcements/{earthquakeId}` へ戻る
- `contacts/proxy.php`。連絡のときだけ、次のようにする：
  - ラジオの代わりに `<input type="hidden" name="answer" value="safe">` を置く
  - ボタンは「返信ありとして記録する」（返信を求める連絡）か「伝えたことを記録する」（知らせるだけ）
  - 説明の文：
    - 返信を求める連絡：「電話などで返事を聞いたときに、本人の代わりに「返信あり」として記録します。記録したのが誰かも残ります。記録すると、まだ送っていない連絡と再送は止まります。」
    - 知らせるだけ：「電話などで知らせを伝えたときに記録します。記録したのが誰かも残ります。まだ送っていない連絡は送りません。」
  - メモの欄の説明：「メモ」
  - 戻るリンク：「連絡の画面に戻る」（`/announcements/{id}`）
  - ナビ：`from` が `home` でなければ `'current' => 'more', 'page' => 'announcements'`
- `templates/mail/unmatched.php` の文を「本人からの安否の知らせや連絡への返信なら、地震か連絡の画面の「代理で記録」で記録してください。」にする（設計書 6 章。変える文はこれだけ）

- [ ] **Step 1: 失敗するテストを書く**

`tests/Announcements/AnnouncementPagesTest.php`。前置きは Task 4 と同じ。`$records = new QuakeRecords($container);` と、コンテナから取った `$replies`（`ReplyRepository`）を使う。`$at = new DateTimeImmutable('2026-11-05T03:20:00Z');`：

```php
#[Test]
public function keepsAnnouncementsApartFromQuakes(): void
{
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
}

#[Test]
public function showsWhoRepliedToAnAnnouncement(): void
{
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
}

#[Test]
public function showsWhomANoticeDidNotReach(): void
{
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
}

#[Test]
public function deletesAnAnnouncement(): void
{
    $id = $records->announcement('明日は臨時休業します', '2026-11-05T03:00:00Z');
    $records->contact($id, Notification::SENT);

    $response = $app->handle(TestApp::request('POST', '/announcements/' . $id . '/delete', TestApp::csrf($container)));

    $this->assertSame('/announcements', $response->getHeaderLine('Location'));
    $this->assertNull($records->earthquakes->find($id));
}

#[Test]
public function recordsThatANoticeWasPassedOn(): void
{
    $id = $records->announcement('明日は臨時休業します', '2026-11-05T03:00:00Z', false);
    $contact = $records->contact($id);
    $records->notifications->markFailed($contact);

    $form = (string) $app->handle(TestApp::request('GET', '/contacts/' . $contact . '/proxy'))->getBody();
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
}

#[Test]
public function recordsAReplyOnBehalfForAnAnnouncement(): void
{
    $id = $records->announcement('明日の出社について', '2026-11-05T03:00:00Z');
    $contact = $records->contact($id, Notification::SENT);

    $form = (string) $app->handle(TestApp::request('GET', '/contacts/' . $contact . '/proxy'))->getBody();

    $this->assertStringContainsString('返信ありとして記録する', $form);
    $this->assertStringContainsString('今の記録：まだ返信がありません', $form);
}

#[Test]
public function pointsUnmatchedMailToBothScreens(): void
{
    $replies->record(null, IncomingMail::REPLY, null, 'stranger@example.net', '件名', '本文', null, $at);

    $page = (string) $app->handle(TestApp::request('GET', '/mail/unmatched'))->getBody();

    $this->assertStringContainsString('本人からの安否の知らせや連絡への返信なら、地震か連絡の画面の「代理で記録」で記録してください。', $page);
}
```

- [ ] **Step 2: 失敗することを確かめる**

Run: `vendor/bin/phpunit tests/Announcements/AnnouncementPagesTest.php`
Expected: FAIL

- [ ] **Step 3: 作る**

`QuakeBoard::notice()` は `build()` と同じく、連絡・返信・まとめ先を 1 回ずつ読む（人ごとに DB へ問い合わせない）。

- [ ] **Step 4: 通ることを確かめる**

Run: `composer test && composer analyse && composer lint`
Expected: すべて通る（`ProxyAnswerTest`、`QuakeBoardTest`、`UnmatchedPageTest` も変えずに通る）

- [ ] **Step 5: コミットする**

```bash
git add src/Announcements src/Quakes src/Http/AppFactory.php templates/announcements templates/contacts/proxy.php templates/mail/unmatched.php tests/Announcements/AnnouncementPagesTest.php
git commit -m "feat: list announcements apart from quakes, show who replied or whom a notice did not reach, and record a phone call on their behalf"
```

---

### Task 7：ホーム・メニュー・文書・版

**Files:**
- Modify: `src/HomeController.php`、`templates/home.php`
- Modify: `templates/nav.php`、`templates/more.php`
- Modify: `docs/usage.md`、`README.md`
- Modify: `src/Version.php`、`.env.example`、`compose.yaml`（`0.4.19` を書いている所すべて）
- Test: `tests/Monitor/HomeTest.php`、`tests/Http/NavTest.php`、`tests/Http/CardsTest.php`

**Interfaces:**
- Consumes: `QuakeBoard::build()` と `notice()`、`templates/announcements/summary.php`（Task 6）
- ホームの `$active` の 1 件の形：`array{quake: Earthquake, heading: string, basis: string|null, board: array|null, notice: array|null}`
  - 地震と訓練：今のとおり `board` に `build()` を入れる。`notice` は null
  - 返信を求める連絡：`board` に `build()` を入れる。`notice` は null
  - 知らせるだけの連絡：`notice` に `notice()` を入れる。`board` は null
  - テンプレートは、連絡なら `announcements/summary` を `link` を true で入れるだけにする（要確認・返信なしの一覧は出さない。設計書 7.4）
- `nav.php` の `$row`：`['announcements', '/announcements', '連絡', 0]` を、訓練の前に足す
- `more.php`：`/announcements` の「連絡」を、訓練の前に足す

- [ ] **Step 1: 失敗するテストを書く**

`HomeTest` に（時計は `FrozenClock` の既定。2026-11-05T03:12:00Z）：

```php
#[Test]
public function followsAnAnnouncementForThreeDays(): void
{
    [$app, $container, $root] = TestApp::installed([ClockInterface::class => new FrozenClock()]);

    try {
        TestApp::logIn($app, $container);
        $records = new QuakeRecords($container);
        $id = $records->announcement('明日は臨時休業します', '2026-11-05T02:12:00Z', false);
        $records->notifications->markFailed($records->contact($id));
        $records->contact($records->announcement('先週の知らせ', '2026-11-01T02:12:00Z', false), Notification::SENT);

        $body = (string) $app->handle(TestApp::request('GET', '/'))->getBody();

        $this->assertStringContainsString('連絡：明日は臨時休業します', $body);
        $this->assertStringContainsString('href="/announcements/' . $id . '"', $body);
        $this->assertStringContainsString('<span class="tile-label">届かなかった</span>', $body);
        $this->assertStringNotContainsString('✕ 返信なし', $body);
        $this->assertStringNotContainsString('先週の知らせ', $body);
    } finally {
        TemporaryDirectory::remove($root);
    }
}
```

`NavTest`：
- `showsTheNameOnPhonesAndTheEightItemsOnPc` の名前を `showsTheNameOnPhonesAndTheNineItemsOnPc` にし、並びを `['ホーム', '地震', '連絡', '訓練', '照合できなかったメール', '従業員', '管理者', '設定', 'DB の更新']` にする
- `listsTheRestOnTheMorePage` の道に `/announcements` を先頭に足し、`strpos($body, 'href="/announcements"') < strpos($body, 'href="/drills/new"')` を確かめる
- 新しいテスト `marksTheAnnouncementsPages` を足す：`/announcements`、`/announcements/new`、`/announcements/templates` のどれでも、`class="pc-link" href="/announcements" aria-current="page"` と `class="tab" href="/more" aria-current="page"` が出る

`CardsTest` に `putsTheAnnouncementPagesInCards` を足す：従業員を 1 人、テンプレートを 1 つ、連絡を 1 つ（送信済みの連絡を 1 人）作る。次の道を `assertInCards()` に渡す：`/announcements`、`/announcements/new`、`/announcements/templates`、`/announcements/templates/new`、`/announcements/templates/{テンプレートの id}`、`/announcements/{連絡の id}`

- [ ] **Step 2: 失敗することを確かめる**

Run: `vendor/bin/phpunit tests/Monitor/HomeTest.php tests/Http/NavTest.php tests/Http/CardsTest.php`
Expected: FAIL（ホームに連絡が地震の形で出る。メニューに「連絡」が無い）

- [ ] **Step 3: ホームとメニューを作る**

- [ ] **Step 4: 文書を書く**

`docs/usage.md` は、次の 3 か所を変える。

「## 訓練」の前に、次の節を足す：

```markdown
## 連絡

管理画面の「連絡」から、地震のとき以外にも、選んだ従業員にメールで連絡を送れます（台風の前の出社の確認、臨時休業の知らせなど）。

- 「新しい連絡を送る」で、件名と本文を書き、返信を求めるか、知らせるだけかを選び、送る相手を選びます。送る相手は、全員・部署・地域（都道府県、市町村）・一人ずつから選べます。組み合わせると、どれかに当たる人すべてに送ります。停止中の人には送りません。
- 件名と本文には `{名前}`（送る相手の名前）を差し込めます。地震の差し込みは使えません。Re:無事 は本文に文を足しません。返信がほしいときは、本文で頼んでください。
- 送る前の確かめる画面で、送る相手、通数、1 時間の上限、件名と本文を確かめます。件名の頭には `[連絡 #番号]` が付きます。
- 返信を求める連絡では、返信の無い人に、地震の連絡と同じ回数・間隔で送り直します。結果の画面には、返信なしの人と、返信の本文が並びます。本文の有無で無事・要確認には分けません。
- 知らせるだけの連絡は、送り直しません。メールでは読んだかどうかは分からないので、結果の画面では、届かなかった人、送信待ちの人、送信済みの人を見ます。届かなかった人には電話などで伝え、「代理で記録」で残してください。それでも返信が来れば、本文が並びます。誰が読んだかを知りたいときは、返信を求める連絡で「読んだら何も書かずに返信してください」と頼んでください。
- よく送る文面は「テンプレート」に登録できます。返信を求めるか、知らせるだけかも覚えます。送るときに、その回だけ直せます。テンプレートを直したり消したりしても、送った連絡の文面は変わりません。
- 地震の連絡と同時に待っていれば、地震の連絡を先に送ります。ただし、1 時間の上限は地震の連絡と分け合うので、連絡を送った直後に地震が起きると、地震の連絡が遅れることがあります。
- 番号もスレッドも消すメールソフトから届いた返信は、送り主のアドレスで当てます。その人に、返信を待っている地震か訓練の連絡と、手動の連絡の両方があるときは、どちらにも当てず「照合できなかったメール」に回します。知らせるだけの連絡は、送ってから 7 日のあいだ、返信を待っている連絡と同じに数えます。
- 連絡の記録は、結果の画面の下の「この連絡の記録を消す」で消せます。
```

「## 返信と責任者の画面」の照合の文の「件名の番号（`[安否確認 #…]`）」は「件名の番号（`[安否確認 #…]`、`[連絡 #…]`）」にする。最後の行は Task 6 の文に合わせ、「本人からの安否の知らせや連絡への返信なら、地震か連絡の画面の「代理で記録」で記録してください。」にする。

`README.md` の「できること」の訓練の行の後に、次の行を足す：

```markdown
- 地震のとき以外にも、選んだ従業員にメールで連絡を送れます。返信を求めるか、知らせるだけかを選べます（[連絡](docs/usage.md#連絡)）
```

- [ ] **Step 5: 版を `0.5.0` にする**

`git grep -n '0\.4\.19' -- src .env.example compose.yaml README.md` が、何も出さないこと。

- [ ] **Step 6: 通ることを確かめる**

Run: `composer test && composer analyse && composer lint`
Expected: すべて通る（`DocumentLinksTest` が `#連絡` を見つける）

- [ ] **Step 7: コミットし、zip を作る**

```bash
git add src/HomeController.php templates/home.php templates/nav.php templates/more.php docs/usage.md README.md src/Version.php .env.example compose.yaml tests/Monitor/HomeTest.php tests/Http/NavTest.php tests/Http/CardsTest.php
git commit -m "feat: follow announcements on the home page, add 連絡 to the menu, document it, and set the version to 0.5.0"
bin/build-release.sh 0.5.0
```

Expected: `built …/build/re-buji-0.5.0.zip`

## リリースのときに

- リリースノートに、上げた後に管理画面の「DB の更新」を一度押すことを書く（設計書 9 章。押すまでは管理画面と cron が止まり、案内が出る）
- 設計書（`docs/superpowers/specs/2026-12-12-re-buji-manual-contact-design.md`）は、まだ Git に入っていない。この計画と同じ PR に入れる
