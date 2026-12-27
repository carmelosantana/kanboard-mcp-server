<?php declare(strict_types=1);
use Kanboard\Plugin\McpServer\Auth\TokenStore;

$invalid = fn (string $field): string => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="' . $prefix . '-' . $field . '-error"' : '';
?>
<div class="mcp-field">
    <label for="<?= $prefix ?>-name"><?= t('Name') ?></label>
    <input type="text" id="<?= $prefix ?>-name" name="name" value="<?= $this->text->e($values['name'] ?? '') ?>" maxlength="<?= TokenStore::NAME_MAX ?>"
           placeholder="<?= $this->text->e(t('Studio laptop')) ?>" autocomplete="off"<?= $invalid('name') ?>>
    <?php if (isset($errors['name'])): ?>
        <p class="mcp-error" data-error="name" id="<?= $prefix ?>-name-error"><?= $this->text->e($errors['name']) ?></p>
    <?php endif ?>
</div>
<fieldset class="mcp-field"<?= $invalid('agents') ?>>
    <legend><?= t('Agents that work on it') ?></legend>
    <div class="mcp-ticks">
        <?php foreach ($agents as $id => $username): ?>
            <label class="mcp-tick"><input type="checkbox" name="agents[]" value="<?= $id ?>"<?= in_array($id, $values['agents'] ?? [], true) ? ' checked' : '' ?>>
                <?= $this->text->e($username) ?></label>
        <?php endforeach ?>
    </div>
    <?php if (isset($errors['agents'])): ?>
        <p class="mcp-error" data-error="agents" id="<?= $prefix ?>-agents-error"><?= $this->text->e($errors['agents']) ?></p>
    <?php endif ?>
</fieldset>
