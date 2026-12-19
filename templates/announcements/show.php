<?php
/** @var League\Plates\Template\Template $this */
/** @var string $title */
/** @var array{id: int, name: string, email: string} $admin */
/** @var ReBuji\Quakes\Earthquake $announcement */
/** @var string $heading */
/** @var array{noReply: list<ReBuji\Quakes\Board\BoardRow>, needsCheck: list<ReBuji\Quakes\Board\BoardRow>, checked: list<ReBuji\Quakes\Board\BoardRow>, safe: list<ReBuji\Quakes\Board\BoardRow>, total: int}|null $board of one that asks for replies */
/** @var array{failed: list<ReBuji\Quakes\Board\BoardRow>, conveyed: list<ReBuji\Quakes\Board\BoardRow>, pending: list<ReBuji\Quakes\Board\BoardRow>, sent: list<ReBuji\Quakes\Board\BoardRow>, replied: list<ReBuji\Quakes\Board\BoardRow>, total: int}|null $notice of one that only informs */
/** @var int $unmatchedMails */
$this->layout('layout', ['title' => $title]);
?>
<?php $this->start('nav') ?><?= $this->insert('nav', ['admin' => $admin, 'current' => 'more', 'page' => 'announcements']) ?><?php $this->stop() ?>
<?= $this->insert('announcements/summary', ['quake' => $announcement, 'heading' => $heading, 'board' => $board, 'notice' => $notice, 'link' => false]) ?>
<?php if ($board !== null): ?>
<?php $answered = array_merge($board['needsCheck'], $board['checked'], $board['safe']); ?>
<?php if ($unmatchedMails > 0 && $board['noReply'] !== []): ?>
<p class="alert alert-act">この連絡を送った後に、照合できなかったメールが <?= $unmatchedMails ?> 通届いています。返信なしの人からのメールかもしれません。<a href="<?= $this->e($this->url('/mail/unmatched')) ?>">一覧</a></p>
<?php endif ?>
<section class="card">
<h2>返信なし（<?= count($board['noReply']) ?> 人）</h2>
<?= $this->insert('quakes/people', ['rows' => $board['noReply'], 'limit' => 20, 'detail' => 'reason', 'check' => false, 'from' => '']) ?>
</section>

<section class="card">
<h2>返信あり（<?= count($answered) ?> 人）</h2>
<?= $this->insert('quakes/people', ['rows' => $answered, 'limit' => null, 'detail' => 'answered', 'check' => false, 'from' => '']) ?>
</section>
<?php elseif ($notice !== null): ?>
<section class="card">
<h2>届かなかった（<?= count($notice['failed']) ?> 人）</h2>
<?= $this->insert('quakes/people', ['rows' => $notice['failed'], 'limit' => null, 'detail' => 'reason', 'check' => false, 'from' => '']) ?>
<?php if ($notice['conveyed'] !== []): ?>
<details><summary>電話などで伝えた（<?= count($notice['conveyed']) ?> 人）</summary>
<?= $this->insert('quakes/people', ['rows' => $notice['conveyed'], 'limit' => null, 'detail' => 'reason', 'check' => false, 'from' => '']) ?>
</details>
<?php endif ?>
</section>

<section class="card">
<h2>送信待ち（<?= count($notice['pending']) ?> 人）</h2>
<?= $this->insert('quakes/people', ['rows' => $notice['pending'], 'limit' => null, 'detail' => 'reason', 'check' => false, 'from' => '']) ?>
</section>

<section class="card">
<h2>送信済み（<?= count($notice['sent']) ?> 人）</h2>
<?php if ($notice['sent'] !== []): ?>
<details><summary>一覧を開く</summary>
<?= $this->insert('quakes/people', ['rows' => $notice['sent'], 'limit' => null, 'detail' => 'reason', 'check' => false, 'from' => '']) ?>
</details>
<?php endif ?>
</section>

<section class="card">
<h2>返信（<?= count($notice['replied']) ?> 人）</h2>
<?= $this->insert('quakes/people', ['rows' => $notice['replied'], 'limit' => null, 'detail' => 'answered', 'check' => false, 'from' => '']) ?>
</section>
<?php endif ?>

<section class="card">
<h2>送った文面</h2>
<details><summary>件名と本文を開く</summary>
<p>件名：<?= $this->e($announcement->title) ?></p>
<p><?= nl2br($this->e($announcement->body ?? '')) ?></p>
</details>
</section>

<section class="card">
<h2>記録の削除</h2>
<p class="muted">古い連絡の記録は、個人の情報を残しすぎないように消せます（連絡、送ったメール、返信）。</p>
<form method="post" action="<?= $this->e($this->url('/announcements/' . $announcement->id . '/delete')) ?>" data-confirm="この連絡と返信の記録をすべて消します。元に戻せません。消しますか？" onsubmit="return confirm(this.dataset.confirm)">
    <?= $this->csrf() ?>
    <button type="submit" class="btn-danger">この連絡の記録を消す</button>
</form>
</section>
