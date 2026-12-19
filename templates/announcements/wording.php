<?php
/** @var League\Plates\Template\Template $this */
/** @var array{subject: string, body: string, replies: string} $values */
?>
    <div class="card">
    <label>件名 <input name="subject" value="<?= $this->e($values['subject']) ?>" maxlength="100" required></label>
    <label>本文 <textarea name="body" rows="10" maxlength="4000" required><?= $this->e($values['body']) ?></textarea></label>
    </div>
    <fieldset>
        <legend>返信</legend>
        <label><input type="radio" name="replies" value="wanted"<?= $values['replies'] === 'notice' ? '' : ' checked' ?>> 返信を求める（返信の無い人に再送します）</label>
        <label><input type="radio" name="replies" value="notice"<?= $values['replies'] === 'notice' ? ' checked' : '' ?>> 知らせるだけ（返信を求めず、再送しません）</label>
    </fieldset>
