<?php declare(strict_types=1);
$scopes = ['write' => t('Read-write'), 'read' => t('Read-only')];
$expiry = $values['expiry'] ?? '90';
$scope = $values['scope'] ?? 'write';
?>
<div class="mcp-pair">
    <div class="mcp-field">
        <label for="<?= $prefix ?>-scope"><?= t('Access') ?></label>
        <select id="<?= $prefix ?>-scope" name="scope">
            <?php foreach ($scopes as $value => $label): ?>
                <option value="<?= $value ?>"<?= $value === $scope ? ' selected' : '' ?>><?= $label ?></option>
            <?php endforeach ?>
        </select>
    </div>
    <div class="mcp-field">
        <label for="<?= $prefix ?>-expiry"><?= t('Runs out after') ?></label>
        <select id="<?= $prefix ?>-expiry" name="expiry">
            <?php foreach ($expiryDays as $days): ?>
                <option value="<?= $days ?>"<?= $days === $expiry ? ' selected' : '' ?>><?= t('%d days', $days) ?></option>
            <?php endforeach ?>
        </select>
    </div>
</div>
