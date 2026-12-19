<?php
/** @var League\Plates\Template\Template $this */
/** @var string $title */
/** @var array{id: int, name: string, email: string} $admin */
/** @var list<ReBuji\Announcements\AnnouncementTemplate> $templates */
/** @var array{subject: string, body: string, replies: string} $values */
/** @var ReBuji\Announcements\RecipientChoice $choice */
/** @var list<array{id: int, name: string, department: string}> $people */
/** @var list<string> $departments */
/** @var list<array{code: string, name: string, cities: list<array{code: string, name: string}>}> $regions */
/** @var list<string> $errors */
$this->layout('layout', ['title' => $title]);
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
<?php if ($people === []): ?>
<section class="card">
<p>送れる従業員がいません。<a href="<?= $this->e($this->url('/employees/new')) ?>">従業員を追加する</a></p>
</section>
<?php else: ?>
<?php if ($templates !== []): ?>
<section class="card">
<p>テンプレートから始める：
<?php foreach ($templates as $template): ?>
    <a href="<?= $this->e($this->url('/announcements/new?template=' . $template->id)) ?>"><?= $this->e($template->name) ?></a>
<?php endforeach ?>
</p>
</section>
<?php endif ?>
<form method="post" action="<?= $this->e($this->url('/announcements/confirm')) ?>">
    <?= $this->csrf() ?>
<?= $this->insert('announcements/wording', ['values' => $values]) ?>
    <fieldset>
        <legend>送る相手（選んだものすべてに送ります）</legend>
        <label><input type="checkbox" name="everyone" value="1"<?= $choice->everyone ? ' checked' : '' ?>> 全員（<?= count($people) ?> 人）</label>
    </fieldset>
<?php if ($departments !== []): ?>
    <fieldset>
        <legend>部署</legend>
<?php foreach ($departments as $department): ?>
        <label><input type="checkbox" name="departments[]" value="<?= $this->e($department) ?>"<?= in_array($department, $choice->departments, true) ? ' checked' : '' ?>> <?= $this->e($department) ?></label>
<?php endforeach ?>
    </fieldset>
<?php endif ?>
<?php if ($regions !== []): ?>
    <fieldset>
        <legend>地域</legend>
<?php foreach ($regions as $region): ?>
        <label><input type="checkbox" name="prefectures[]" value="<?= $this->e($region['code']) ?>"<?= in_array($region['code'], $choice->prefectures, true) ? ' checked' : '' ?>> <?= $this->e($region['name']) ?>の全体</label>
<?php foreach ($region['cities'] as $city): ?>
        <label><input type="checkbox" name="cities[]" value="<?= $this->e($city['code']) ?>"<?= in_array($city['code'], $choice->cities, true) ? ' checked' : '' ?>> <?= $this->e($city['name']) ?></label>
<?php endforeach ?>
<?php endforeach ?>
    </fieldset>
<?php endif ?>
    <fieldset>
        <legend>一人ずつ</legend>
<?php foreach ($people as $person): ?>
        <label><input type="checkbox" name="employees[]" value="<?= $person['id'] ?>"<?= in_array($person['id'], $choice->employeeIds, true) ? ' checked' : '' ?>> <?= $this->e($person['name']) ?><?= $person['department'] === '' ? '' : '（' . $this->e($person['department']) . '）' ?></label>
<?php endforeach ?>
    </fieldset>
    <button type="submit" class="btn-primary">確かめる</button>
</form>
<?php endif ?>
