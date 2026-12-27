<?php declare(strict_types=1);
$id = $machine['id'];
$prefix = 'machine-' . $id;
$name = $this->text->e($machine['name']);
$left = $machine['expires_at'] - time();
$days = intdiv($left, 86400);
[$tone, $label] = match (true) {
    $machine['state'] === 'waiting' => ['info', t('Waiting for the machine')],
    $machine['state'] === 'lapsed' => ['warning', t('Setup code ran out')],
    $machine['state'] === 'unfinished' => ['warning', t('Not finished')],
    $machine['state'] === 'expired' => ['error', t('Ran out')],
    $left > \Kanboard\Plugin\McpServer\Auth\MachineKeyStore::NOTICE => ['success', t('Connected')],
    $days < 1 => ['warning', t('Runs out today')],
    $days === 1 => ['warning', t('Runs out in 1 day')],
    default => ['warning', t('Runs out in %d days', $days)],
};
$set = $machine['finished_at'] !== null;
$renewal = $machine['renewal'];
$open = fn (string $which): string => ($form['for'] ?? '') === $which ? ' open' : '';
$typed = fn (string $which): array => ($form['for'] ?? '') === $which ? $form : ['errors' => [], 'values' => []];
$action = fn (string $name): string => $this->url->href('MachineController', $name, ['plugin' => 'McpServer']);
$edit = $typed('edit') + [];
$edit['values'] += ['name' => $machine['name'], 'agents' => array_keys($machine['agents'])];
$renew = $typed('renew');
$renew['values'] += ['scope' => $machine['scope']];
?>
<li class="mcp-machine" id="<?= $prefix ?>">
    <div class="mcp-machine-head"><h3><?= $name ?></h3> <span data-slot="pill" data-tone="<?= $tone ?>"><?= $label ?></span></div>
    <p><?= $machine['agents'] === [] ? t('No agents. Edit this machine to tick one.') : $this->text->e(implode(', ', $machine['agents'])) ?></p>
    <dl>
        <div><dt><?= t('Access') ?></dt><dd><?= $machine['scope'] === 'write' ? t('Read-write') : t('Read-only') ?></dd></div>
        <div><dt><?= $left > 0 ? t('Runs out') : t('Ran out') ?></dt><dd><?= $this->text->e($this->dt->date($machine['expires_at'])) ?></dd></div>
        <?php if ($set): ?>
            <div><dt><?= t('Last used') ?></dt><dd><?= $machine['last_used_at'] === null ? t('Never') : $this->text->e($this->dt->datetime($machine['last_used_at'])) ?></dd></div>
        <?php endif ?>
        <?php if ($machine['connected_at'] !== null): ?>
            <div><dt><?= t('Connected') ?></dt><dd><?= $this->text->e(t('%s from %s', $this->dt->date($machine['connected_at']), $machine['connected_ip'] ?? '?')) ?></dd></div>
        <?php endif ?>
    </dl>
    <?php if ($machine['state'] === 'unfinished'): ?>
        <p class="mcp-note"><?= t('Run the connect command again on the machine to continue.') ?></p>
    <?php endif ?>
    <?php if ($machine['previous'] !== null): ?>
        <p class="mcp-note"><?= t('The key before this one works until %s.', $this->text->e($this->dt->datetime($machine['previous']['expires_at']))) ?></p>
    <?php endif ?>
    <?php if ($renewal !== null): ?>
        <form method="post" class="mcp-note" action="<?= $action('revoke') ?>">
            <?= $this->form->csrf() ?>
            <input type="hidden" name="machine_id" value="<?= $renewal['id'] ?>">
            <?= match ($renewal['state']) {
                'waiting' => t('Renewal: waiting for the machine to use its code.'),
                'unfinished' => t('Renewal not finished. It connected from %s. Run kb-key rotate there to continue.', $this->text->e($renewal['connected_ip'] ?? '?')),
                default => t('Renewal: its setup code ran out.'),
            } ?>
            <button type="submit" class="mcp-link"><?= t('Cancel renewal') ?></button>
        </form>
    <?php endif ?>
    <div class="mcp-actions">
        <?php if ($available && $agents !== []): ?>
            <details<?= $open('edit') ?>>
                <summary class="btn" data-close="<?= $this->text->e(t('Close')) ?>"><?= t('Edit') ?></summary>
                <form method="post" class="mcp-form" action="<?= $action('update') ?>">
                    <?= $this->form->csrf() ?>
                    <input type="hidden" name="machine_id" value="<?= $id ?>">
                    <?= $this->render('McpServer:machines/fields', ['prefix' => $prefix, 'agents' => $agents] + $edit) ?>
                    <div class="form-actions"><button type="submit" class="btn btn-blue" data-busy="<?= $this->text->e(t('Saving…')) ?>"><?= t('Save') ?></button></div>
                </form>
            </details>
            <details<?= $open('renew') ?>>
                <summary class="btn" data-close="<?= $this->text->e(t('Close')) ?>"><?= $set ? t('Renew') : t('New code') ?></summary>
                <form method="post" class="mcp-form" action="<?= $action('create') ?>">
                    <?= $this->form->csrf() ?>
                    <input type="hidden" name="nonce" value="<?= $this->text->e($nonce) ?>">
                    <input type="hidden" name="machine_id" value="<?= $id ?>">
                    <p><?= $set && $left > 0
                        ? t('The present key keeps working until the new one is in use, and up to one day longer.')
                        : t('This replaces the earlier code or key.') ?></p>
                    <?php foreach ($renew['errors'] as $error): ?><p class="mcp-error" role="alert"><?= $this->text->e($error) ?></p><?php endforeach ?>
                    <?= $this->render('McpServer:machines/access', ['prefix' => $prefix . '-renew', 'expiryDays' => $expiryDays] + $renew) ?>
                    <div class="form-actions"><button type="submit" class="btn btn-blue" data-busy="<?= $this->text->e(t('Creating…')) ?>"><?= t('Create setup code') ?></button></div>
                </form>
            </details>
        <?php endif ?>
        <details>
            <summary class="btn" data-close="<?= $this->text->e(t('Close')) ?>"><?= $set ? t('Revoke') : t('Remove') ?></summary>
            <form method="post" class="mcp-form" action="<?= $action('revoke') ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="machine_id" value="<?= $id ?>">
                <p><?= $set
                    ? t('Every agent on %s loses access at once. To use the machine again, connect it again.', $name)
                    : t('Its code or unfinished key stops working.') ?></p>
                <div class="form-actions"><button type="submit" class="btn btn-red"><?= $set ? t('Revoke %s', $name) : t('Remove %s', $name) ?></button></div>
            </form>
        </details>
    </div>
</li>
