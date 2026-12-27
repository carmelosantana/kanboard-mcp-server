<?php declare(strict_types=1);
$assets = $this->text->e($this->url->dir()) . 'plugins/McpServer/Assets/';
$newForm = ($form['for'] ?? '') === 'new' ? $form : ['values' => [], 'errors' => []];
$shared = ['agents' => $agents, 'expiryDays' => $expiryDays, 'nonce' => $nonce];
?>
<link rel="stylesheet" href="<?= $assets ?>machines.css">
<div class="page-header"><h2><?= t('Machines') ?></h2></div>
<p class="mcp-lead"><?= t('One key per computer. The agents you tick share it there, and each still works under its own name.') ?></p>

<?php if ($setup !== null): ?>
    <?= $this->render('McpServer:machines/setup', ['setup' => $setup, 'assets' => $assets]) ?>
<?php endif ?>

<?php if (!$available): ?>
    <div class="alert" data-slot="callout" data-tone="warning" role="status">
        <strong><?= t('Machines need Agents 0.13.0 or later.') ?></strong>
        <span><?= t('Ask an administrator to update the Agents plugin. MCP tokens keep working.') ?></span>
    </div>
<?php elseif ($agents === [] && $machines === []): ?>
    <div data-slot="empty">
        <h3><?= t('You have no agents to connect yet') ?></h3>
        <p><?= t('Create one in My Agents. For an agent an administrator set up, ask them to let you manage its tokens.') ?></p>
        <div data-slot="empty-action"><?= $this->url->link(t('Open My Agents'), 'AgentController', 'index', ['plugin' => 'Agents'], false, 'btn btn-blue') ?></div>
    </div>
<?php endif ?>

<ul class="mcp-machines" id="mcp-machines"<?= $machines === [] ? ' hidden' : '' ?>>
    <?php foreach ($machines as $machine): ?>
        <?= $this->render('McpServer:machines/machine', $shared + [
            'machine' => $machine,
            'available' => $available,
            'form' => ($form['id'] ?? null) === $machine['id'] ? $form : null,
        ]) ?>
    <?php endforeach ?>
</ul>

<?php if ($available && $agents !== []): ?>
    <?php $first = $machines === [] ?>
    <?php if ($first): ?>
        <h3><?= t('Connect your first machine') ?></h3>
    <?php else: ?>
        <details class="mcp-new"<?= $newForm['errors'] !== [] ? ' open' : '' ?>><summary class="btn btn-blue"><?= t('Connect a machine') ?></summary>
    <?php endif ?>
    <form method="post" class="mcp-form" action="<?= $this->url->href('MachineController', 'create', ['plugin' => 'McpServer']) ?>">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="nonce" value="<?= $this->text->e($nonce) ?>">
        <?= $this->render('McpServer:machines/fields', ['prefix' => 'new', 'agents' => $agents] + $newForm) ?>
        <?= $this->render('McpServer:machines/access', ['prefix' => 'new', 'expiryDays' => $expiryDays] + $newForm) ?>
        <div class="form-actions"><button type="submit" class="btn btn-blue" data-busy="<?= $this->text->e(t('Creating…')) ?>"><?= t('Create setup code') ?></button></div>
    </form>
    <?php if (!$first): ?></details><?php endif ?>
<?php endif ?>
<script defer src="<?= $assets ?>machines.js"></script>
