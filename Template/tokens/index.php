<?php

declare(strict_types=1);

use Kanboard\Plugin\McpServer\Auth\TokenStore;

$scopes = ['read' => t('Read-only'), 'write' => t('Read-write')];
$expiries = [];
foreach ($expiryDays as $days) {
    $expiries[$days] = $days === '' ? t('Never') : t('%d days', $days);
}
?>
<div class="page-header">
    <h2><?= t('MCP tokens') ?></h2>
</div>

<p class="alert"><?= t('Kanboard API tokens stop working with McpServer 0.5.0. Create an MCP token to keep your clients connected.') ?></p>

<h3><?= t('Create an MCP token') ?></h3>
<?php if ($error !== null): ?>
    <p class="alert alert-error" role="alert"><?= $this->text->e($error) ?></p>
<?php endif ?>
<form method="post" action="<?= $this->url->href('TokenController', 'create', ['plugin' => 'McpServer']) ?>">
    <?= $this->form->csrf() ?>
    <input type="hidden" name="nonce" value="<?= $this->text->e($nonce) ?>">

    <?= $this->form->label(t('Name'), 'name') ?>
    <?= $this->form->text('name', $form, [], ['required', 'maxlength="' . TokenStore::NAME_MAX . '"']) ?>

    <?= $this->form->label(t('Scope'), 'scope') ?>
    <?= $this->form->select('scope', $scopes, $form) ?>

    <?= $this->form->label(t('Expiry'), 'expiry') ?>
    <?= $this->form->select('expiry', $expiries, $form) ?>

    <div class="form-actions">
        <button type="submit" class="btn btn-blue"><?= t('Create token') ?></button>
    </div>
</form>

<h3><?= t('Your tokens') ?></h3>
<?php if ($tokens === []): ?>
    <p><?= t('You have no MCP tokens.') ?></p>
<?php else: ?>
    <div class="table-wrap">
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
                        <td><?= $token['expires_at'] === null ? t('Never') : $this->text->e($this->dt->datetime((int) $token['expires_at'])) ?></td>
                        <td><?= $token['last_used_at'] === null ? t('Never') : $this->text->e($this->dt->datetime((int) $token['last_used_at'])) ?></td>
                        <td>
                            <form method="post" action="<?= $this->url->href('TokenController', 'revoke', ['plugin' => 'McpServer']) ?>">
                                <?= $this->form->csrf() ?>
                                <input type="hidden" name="token_id" value="<?= $this->text->e($token['id']) ?>">
                                <button type="submit" class="btn"><?= t('Revoke') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    </div>
<?php endif ?>
