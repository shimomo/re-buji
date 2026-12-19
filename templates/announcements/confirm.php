<?php
/** @var League\Plates\Template\Template $this */
/** @var string $title */
/** @var array{id: int, name: string, email: string} $admin */
/** @var array{subject: string, body: string, replies: string} $values */
/** @var ReBuji\Announcements\RecipientChoice $choice */
/** @var list<array{name: string, department: string}> $recipients */
/** @var string $subject the subject with the first name filled in */
/** @var string $body */
/** @var int $mails */
/** @var int $limit */
/** @var int $remaining */
/** @var string $nonce */
$this->layout('layout', ['title' => $title]);
?>
<?php $this->start('nav') ?><?= $this->insert('nav', ['admin' => $admin, 'current' => 'more', 'page' => 'announcements']) ?><?php $this->stop() ?>
<?php if ($values['replies'] === 'notice'): ?>
<p class="alert alert-act">知らせるだけの連絡です。返信の無い人に再送しません。読んだかどうかは分かりません。</p>
<?php else: ?>
<p class="alert alert-info">返信を求める連絡です。返信の無い人には、設定のとおりに再送します。</p>
<?php endif ?>
<section class="card">
<p>件名：<?= $this->e($subject) ?></p>
<p><?= nl2br($this->e($body)) ?></p>
</section>
<section class="card">
<p>送る相手：<?= count($recipients) ?> 人</p>
<ul>
<?php foreach ($recipients as $person): ?>
    <li><?= $this->e($person['name']) ?><?= $person['department'] === '' ? '' : '（' . $this->e($person['department']) . '）' ?></li>
<?php endforeach ?>
</ul>
</section>
<section class="card">
<p>送る通数：<?= $mails ?> 通（1 時間の上限 <?= $limit ?> 通、いま送れるのは <?= $remaining ?> 通）</p>
<?php if ($mails > $remaining): ?>
<p>上限を超える分は、時間をかけて順に送ります。</p>
<?php endif ?>
<p>送った直後に地震が起きると、上限のため、地震の連絡が遅れることがあります。</p>
</section>
<form method="post" action="<?= $this->e($this->url('/announcements')) ?>">
    <?= $this->csrf() ?>
    <input type="hidden" name="nonce" value="<?= $this->e($nonce) ?>">
    <input type="hidden" name="subject" value="<?= $this->e($values['subject']) ?>">
    <input type="hidden" name="body" value="<?= $this->e($values['body']) ?>">
    <input type="hidden" name="replies" value="<?= $this->e($values['replies']) ?>">
<?php if ($choice->everyone): ?>
    <input type="hidden" name="everyone" value="1">
<?php endif ?>
<?php foreach ($choice->departments as $value): ?>
    <input type="hidden" name="departments[]" value="<?= $this->e($value) ?>">
<?php endforeach ?>
<?php foreach ($choice->prefectures as $value): ?>
    <input type="hidden" name="prefectures[]" value="<?= $this->e($value) ?>">
<?php endforeach ?>
<?php foreach ($choice->cities as $value): ?>
    <input type="hidden" name="cities[]" value="<?= $this->e($value) ?>">
<?php endforeach ?>
<?php foreach ($choice->employeeIds as $value): ?>
    <input type="hidden" name="employees[]" value="<?= $value ?>">
<?php endforeach ?>
    <button type="submit" class="btn-primary">送る</button>
    <button type="submit" formaction="<?= $this->e($this->url('/announcements/new')) ?>">戻る</button>
</form>
