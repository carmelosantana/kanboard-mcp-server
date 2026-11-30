<div class="page-header"><h2><?= t('Apply recommendations') ?></h2></div>
<?php if ($recommendations === []) : ?>
    <p><?= t('No recommendation available') ?></p>
<?php else : ?>
    <form method="post" action="<?= $this->url->href('SettingsController', 'applyRecommendations', ['plugin' => 'McpServer']) ?>">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="confirmed" value="1">
        <p><?= t('These are the current recommendations. They are recalculated when you apply them.') ?></p>
        <dl data-slot="fact-list">
            <?php foreach ($recommendations as $key => $value) : ?>
                <?php [$label, $unit] = $limitFields[$key] ?>
                <dt><?= $this->text->e($label) ?></dt>
                <dd><?= $this->text->e($value . ' ' . $unit) ?></dd>
                <dd></dd>
            <?php endforeach ?>
        </dl>
        <div class="form-actions">
            <button type="submit" class="btn btn-blue"><?= t('Apply recommendations') ?></button>
            <?= $this->url->link(t('Cancel'), 'SettingsController', 'show', ['plugin' => 'McpServer'], false, 'js-modal-close') ?>
        </div>
    </form>
<?php endif ?>
