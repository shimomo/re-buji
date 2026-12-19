<?php
/** @var League\Plates\Template\Template $this */
/** @var string $title */
/** @var array{id: int, name: string, email: string} $admin */
/** @var list<ReBuji\Announcements\AnnouncementTemplate> $templates */
$this->layout('layout', ['title' => $title]);
?>
<?php $this->start('nav') ?><?= $this->insert('nav', ['admin' => $admin, 'current' => 'more', 'page' => 'announcements']) ?><?php $this->stop() ?>
<section class="card">
<p><a href="<?= $this->e($this->url('/announcements/templates/new')) ?>">テンプレートを作る</a> ／ <a href="<?= $this->e($this->url('/announcements')) ?>">連絡の一覧へ戻る</a></p>
<?php if ($templates === []): ?>
<p class="muted">テンプレートはまだありません。</p>
<?php else: ?>
<table class="stack">
    <thead><tr><th>名前</th><th>件名</th><th>返信</th></tr></thead>
    <tbody>
<?php foreach ($templates as $template): ?>
        <tr>
            <td data-label="名前"><a href="<?= $this->e($this->url('/announcements/templates/' . $template->id)) ?>"><?= $this->e($template->name) ?></a></td>
            <td data-label="件名"><?= $this->e($template->subject) ?></td>
            <td data-label="返信"><?= $template->repliesWanted ? '返信を求める' : '知らせるだけ' ?></td>
        </tr>
<?php endforeach ?>
    </tbody>
</table>
<?php endif ?>
</section>
