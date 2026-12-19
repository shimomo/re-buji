<?php
/** @var League\Plates\Template\Template $this */
/** @var string $title */
/** @var array{id: int, name: string, email: string} $admin */
/** @var list<array{id: int, sent: string, subject: string, repliesWanted: bool, total: int, replied: int, noReply: int, failed: int}> $rows */
$this->layout('layout', ['title' => $title]);
?>
<?php $this->start('nav') ?><?= $this->insert('nav', ['admin' => $admin, 'current' => 'more', 'page' => 'announcements']) ?><?php $this->stop() ?>
<section class="card">
<p class="links">
    <a href="<?= $this->e($this->url('/announcements/new')) ?>">新しい連絡を送る</a>
    <a href="<?= $this->e($this->url('/announcements/templates')) ?>">テンプレート</a>
</p>
</section>
<section class="card">
<?php if ($rows === []): ?>
<p>まだ連絡はありません。</p>
<?php else: ?>
<table class="stack">
    <thead><tr><th>送った時刻</th><th>件名</th><th>対象</th><th>返信あり</th><th>返信なし</th></tr></thead>
    <tbody>
<?php foreach ($rows as $row): ?>
        <tr>
            <td data-label="送った時刻"><?= $this->e($row['sent']) ?></td>
            <td data-label="件名"><a href="<?= $this->e($this->url('/announcements/' . $row['id'])) ?>"><?= $this->e($row['subject']) ?></a></td>
            <td data-label="対象"><?= $row['total'] ?></td><td data-label="返信あり"><?= $row['replied'] ?></td>
            <td data-label="返信なし"><?= $row['repliesWanted'] ? $row['noReply'] : '知らせるだけ・届かなかった ' . $row['failed'] ?></td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>
</section>
