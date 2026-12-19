<?php
/** @var League\Plates\Template\Template $this */
/** @var string $title */
/** @var array{id: int, name: string, email: string} $admin */
/** @var ReBuji\Quakes\Notification $contact */
/** @var string $record */
/** @var ReBuji\Quakes\Earthquake|null $quake */
/** @var list<string> $errors */
/** @var array{answer: string, note: string} $values */
/** @var string $from 'home' or '' */
$this->layout('layout', ['title' => $title]);
// An announcement records a reply, or for one that only informs, that it was passed on (manual-contact design 6).
$announcement = $quake?->isAnnouncement() === true;
$nav = match (true) {
    $from === 'home' => ['current' => 'home'],
    $announcement => ['current' => 'more', 'page' => 'announcements'],
    default => ['current' => 'earthquakes'],
};
?>
<?php $this->start('nav') ?><?= $this->insert('nav', ['admin' => $admin] + $nav) ?><?php $this->stop() ?>
<?php if ($errors !== []): ?>
<div class="alert alert-stop">
<ul>
<?php foreach ($errors as $error): ?>
    <li><?= $this->e($error) ?></li>
<?php endforeach ?>
</ul>
</div>
<?php endif ?>
<section class="card">
<p><?= $this->e($contact->employeeName) ?> さん（<?= $this->e($quake?->title ?? '') ?>）</p>
<p><?= $this->e($record) ?></p>
<?php if (!$announcement): ?>
<p class="muted">電話などで確かめた状態を、本人の代わりに記録します。記録したのが誰かも残ります。記録すると、まだ送っていない連絡と再送は止まります。</p>
<?php elseif ($quake?->repliesWanted === true): ?>
<p class="muted">電話などで返事を聞いたときに、本人の代わりに「返信あり」として記録します。記録したのが誰かも残ります。記録すると、まだ送っていない連絡と再送は止まります。</p>
<?php else: ?>
<p class="muted">電話などで知らせを伝えたときに記録します。記録したのが誰かも残ります。まだ送っていない連絡は送りません。</p>
<?php endif ?>
<form method="post" action="<?= $this->e($this->url('/contacts/' . $contact->id . '/proxy')) ?>">
    <?= $this->csrf() ?>
<?php if ($from === 'home'): ?>
    <input type="hidden" name="from" value="home">
<?php endif ?>
<?php if ($announcement): ?>
    <input type="hidden" name="answer" value="safe">
    <label>メモ <textarea name="note" rows="4" maxlength="2000"><?= $this->e($values['note']) ?></textarea></label>
    <button type="submit"><?= $quake?->repliesWanted === true ? '返信ありとして記録する' : '伝えたことを記録する' ?></button>
<?php else: ?>
    <label><input type="radio" name="answer" value="safe"<?= $values['answer'] === 'safe' ? ' checked' : '' ?>> 無事</label>
    <label><input type="radio" name="answer" value="needs_check"<?= $values['answer'] === 'needs_check' ? ' checked' : '' ?>> 要確認</label>
    <label>メモ（けが、出社できないなどの事情） <textarea name="note" rows="4" maxlength="2000"><?= $this->e($values['note']) ?></textarea></label>
    <button type="submit">記録する</button>
<?php endif ?>
</form>
</section>
<?php if ($from === 'home'): ?>
<p class="back"><a href="<?= $this->e($this->url('/')) ?>">ホームに戻る</a></p>
<?php elseif ($announcement): ?>
<p class="back"><a href="<?= $this->e($this->url('/announcements/' . $contact->earthquakeId)) ?>">連絡の画面に戻る</a></p>
<?php else: ?>
<p class="back"><a href="<?= $this->e($this->url('/earthquakes/' . $contact->earthquakeId)) ?>">地震の画面に戻る</a></p>
<?php endif ?>
