<?php
/** @var League\Plates\Template\Template $this */
/** @var string $title */
/** @var array{id: int, name: string, email: string} $admin */
/** @var ?int $id */
/** @var array{name: string, subject: string, body: string, replies: string} $values */
/** @var list<string> $errors */
$this->layout('layout', ['title' => $title]);
$action = $id === null ? '/announcements/templates' : '/announcements/templates/' . $id;
?>
<?php $this->start('nav') ?><?= $this->insert('nav', ['admin' => $admin, 'current' => 'more', 'page' => 'announcements']) ?><?php $this->stop() ?>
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
<p>名前は一覧で選ぶときの呼び名です。件名と本文では、{名前} が送る相手の名前になります。</p>
</section>
<form method="post" action="<?= $this->e($this->url($action)) ?>">
    <?= $this->csrf() ?>
    <label>名前 <input name="name" value="<?= $this->e($values['name']) ?>" maxlength="50" required></label>
    <label>件名 <input name="subject" value="<?= $this->e($values['subject']) ?>" maxlength="100" required></label>
    <label>本文 <textarea name="body" rows="10" maxlength="4000" required><?= $this->e($values['body']) ?></textarea></label>
    <fieldset>
        <legend>返信</legend>
        <label><input type="radio" name="replies" value="wanted"<?= $values['replies'] === 'notice' ? '' : ' checked' ?>> 返信を求める（返信の無い人に再送します）</label>
        <label><input type="radio" name="replies" value="notice"<?= $values['replies'] === 'notice' ? ' checked' : '' ?>> 知らせるだけ（返信を求めず、再送しません）</label>
    </fieldset>
    <button type="submit" class="btn-primary"><?= $id === null ? '登録する' : '直す' ?></button>
    <a href="<?= $this->e($this->url('/announcements/templates')) ?>">一覧へ戻る</a>
</form>
<?php if ($id !== null): ?>
<form method="post" action="<?= $this->e($this->url('/announcements/templates/' . $id . '/delete')) ?>" data-confirm="このテンプレートを消しますか？送った連絡の文面は残ります。" onsubmit="return confirm(this.dataset.confirm)">
    <?= $this->csrf() ?>
    <button type="submit" class="btn-danger">消す</button>
</form>
<?php endif ?>
