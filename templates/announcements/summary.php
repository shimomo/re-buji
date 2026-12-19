<?php
/** @var League\Plates\Template\Template $this */
/** @var ReBuji\Quakes\Earthquake $quake the announcement */
/** @var string $heading */
/** @var array{noReply: list<ReBuji\Quakes\Board\BoardRow>, needsCheck: list<ReBuji\Quakes\Board\BoardRow>, checked: list<ReBuji\Quakes\Board\BoardRow>, safe: list<ReBuji\Quakes\Board\BoardRow>, total: int}|null $board of one that asks for replies */
/** @var array{failed: list<ReBuji\Quakes\Board\BoardRow>, conveyed: list<ReBuji\Quakes\Board\BoardRow>, pending: list<ReBuji\Quakes\Board\BoardRow>, sent: list<ReBuji\Quakes\Board\BoardRow>, replied: list<ReBuji\Quakes\Board\BoardRow>, total: int}|null $notice of one that only informs */
/** @var bool $link */
?>
<div class="card">
    <div class="card-head"><?php if ($link): ?><a href="<?= $this->e($this->url('/announcements/' . $quake->id)) ?>"><?= $this->e($heading) ?></a><?php else: ?><span><?= $this->e($heading) ?></span><?php endif ?></div>
<?php if ($board !== null): ?>
    <p class="muted">返信を求める　対象 <?= $board['total'] ?> 人</p>
<?php elseif ($notice !== null): ?>
    <p class="muted">知らせるだけ（再送しない）　対象 <?= $notice['total'] ?> 人</p>
<?php endif ?>
</div>
<div class="tiles">
<?php if ($board !== null): ?>
    <div class="tile tile-none"><span class="tile-n"><?= count($board['noReply']) ?></span><span class="tile-label">返信なし</span></div>
    <div class="tile tile-ok"><span class="tile-n"><?= count($board['needsCheck']) + count($board['checked']) + count($board['safe']) ?></span><span class="tile-label">返信あり</span></div>
    <div class="tile tile-all"><span class="tile-n"><?= $board['total'] ?></span><span class="tile-label">対象</span></div>
<?php elseif ($notice !== null): ?>
    <div class="tile tile-none"><span class="tile-n"><?= count($notice['failed']) ?></span><span class="tile-label">届かなかった</span><?php if ($notice['conveyed'] !== []): ?><span class="tile-sub">ほかに伝えた <?= count($notice['conveyed']) ?> 人</span><?php endif ?></div>
    <div class="tile tile-check"><span class="tile-n"><?= count($notice['pending']) ?></span><span class="tile-label">送信待ち</span></div>
    <div class="tile tile-ok"><span class="tile-n"><?= count($notice['sent']) ?></span><span class="tile-label">送信済み</span></div>
    <div class="tile tile-all"><span class="tile-n"><?= count($notice['replied']) ?></span><span class="tile-label">返信</span></div>
<?php endif ?>
</div>
