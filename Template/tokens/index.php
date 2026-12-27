<?php

declare(strict_types=1);

use Kanboard\Plugin\McpServer\Auth\TokenStore;

$scopes = ['read' => t('Read-only'), 'write' => t('Read-write')];
$expiries = [];
foreach ($expiryDays as $days) {
    $expiries[$days] = $days === '' ? t('Never') : t('%d days', $days);
}
?>
<link rel="stylesheet" href="<?= $this->text->e($this->url->dir()) ?>plugins/McpServer/Assets/setup.css">
<div class="mcp-setup">
<div class="page-header">
    <h2><?= t('MCP tokens') ?></h2>
</div>

<p><?= t('Create a separate token for each client. You can disconnect one client later without affecting the others.') ?></p>
<p><?= t('For a computer with several agents, one key is enough:') ?> <?= $this->url->link(t('Machines'), 'MachineController', 'index', ['plugin' => 'McpServer']) ?></p>

<h3><?= t('1. Choose access') ?></h3>
<?php if ($error !== null): ?>
    <p class="alert alert-error" role="alert"><?= $this->text->e($error) ?></p>
<?php endif ?>
<form method="post" action="<?= $this->url->href('TokenController', 'create', ['plugin' => 'McpServer']) ?>">
    <?= $this->form->csrf() ?>
    <input type="hidden" name="nonce" value="<?= $this->text->e($nonce) ?>">

    <?php if ($agents !== []): ?>
        <?= $this->form->label(t('Account'), 'agent_id') ?>
        <?= $this->form->select('agent_id', ['' => t('My account')] + $agents, $form) ?>
        <p class="mcp-note"><?= t('An agent token uses that agent’s project permissions. Manage it in My Agents → MCP tokens. Administrators can also use Settings → MCP Server.') ?></p>
    <?php endif ?>
    <?= $this->form->label(t('Name'), 'name') ?>
    <?= $this->form->text('name', $form, [], ['required', 'placeholder="T3 Code (laptop)"', 'maxlength="' . TokenStore::NAME_MAX . '"']) ?>

    <?= $this->form->label(t('Scope'), 'scope') ?>
    <?= $this->form->select('scope', $scopes, $form) ?>

    <p class="mcp-note"><?= t('Read-only lets you browse your boards. Choose read-write to edit tasks, use the inbox or call tools from other plugins. Your Kanboard permissions still apply.') ?></p>

    <?= $this->form->label(t('Expiry'), 'expiry') ?>
    <?= $this->form->select('expiry', $expiries, $form) ?>

    <div class="form-actions">
        <button type="submit" class="btn btn-blue"><?= t('Create token') ?></button>
    </div>
</form>

</div>
<h3><?= t('Your tokens') ?></h3>
<p class="mcp-note"><?= t('Only named MCP tokens work here. Create one per device.') ?></p>
<?php if ($tokens === []): ?>
    <p><?= t('No tokens yet. After connecting, check Last used here to confirm your client signed in.') ?></p>
<?php else: ?>
    <div class="table-wrap mcp-tokens">
        <table>
            <thead>
                <tr>
                    <th scope="col"><?= t('Name') ?></th>
                    <th scope="col"><?= t('Token prefix') ?></th>
                    <th scope="col"><?= t('Scope') ?></th>
                    <th scope="col"><?= t('Created') ?></th>
                    <th scope="col"><?= t('Expires') ?></th>
                    <th scope="col"><?= t('Last used') ?></th>
                    <th scope="col"><?= t('Actions') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($tokens as $token): ?>
                    <tr>
                        <td><?= $this->text->e($token['name']) ?></td>
                        <td><code><?= $this->text->e(TokenStore::PREFIX . $token['id'] . '_…') ?></code></td>
                        <td><?= $this->text->e($scopes[$token['scope'] === 'write' ? 'write' : 'read']) ?></td>
                        <td><?= $this->text->e($this->dt->datetime((int) $token['created_at'])) ?></td>
                        <td><?= $token['expires_at'] === null ? t('Never') : $this->text->e($this->dt->datetime((int) $token['expires_at'])) ?>
                            <?php if ($token['expires_at'] !== null && (int) $token['expires_at'] <= time()): ?>
                                <strong><?= t('Expired') ?></strong>
                            <?php endif ?></td>
                        <td><?= $token['last_used_at'] === null ? t('Never') : $this->text->e($this->dt->datetime((int) $token['last_used_at'])) ?></td>
                        <td>
                            <form method="post" action="<?= $this->url->href('TokenController', 'revoke', ['plugin' => 'McpServer']) ?>">
                                <?= $this->form->csrf() ?>
                                <input type="hidden" name="token_id" value="<?= $this->text->e($token['id']) ?>">
                                <button type="submit" class="btn btn-red"><?= t('Revoke') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    </div>
<?php endif ?>
