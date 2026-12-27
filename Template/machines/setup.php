<?php declare(strict_types=1); ?>
<section class="mcp-setup-code" aria-labelledby="mcp-setup-title">
    <h3 id="mcp-setup-title" tabindex="-1"><?= t('Set up %s', $this->text->e($setup['name'])) ?></h3>
    <ol>
        <li>
            <p><?= t('On that computer, run this command.') ?>
                <a href="<?= $this->text->e($this->url->dir()) ?>plugins/McpServer/client/kb-key.mjs" download><?= t('Download kb-key.mjs') ?></a>
                <?= t('first if it is not there. It needs Node 20 or later.') ?></p>
            <div class="mcp-copy">
                <code id="mcp-command"><?= $this->text->e($setup['command']) ?></code>
                <button type="button" class="btn" data-copy="mcp-command" data-copied="<?= $this->text->e(t('Copied')) ?>" aria-label="<?= $this->text->e(t('Copy the command')) ?>" hidden><?= t('Copy') ?></button>
            </div>
        </li>
        <li>
            <p><?= t('Type this code when it asks. It works once, until %s.', $this->text->e($this->dt->time($setup['setup_expires_at']))) ?></p>
            <div class="mcp-copy">
                <code class="mcp-code" id="mcp-code"><?= $this->text->e($setup['code']) ?></code>
                <button type="button" class="btn" data-copy="mcp-code" data-copied="<?= $this->text->e(t('Copied')) ?>" aria-label="<?= $this->text->e(t('Copy the setup code')) ?>" hidden><?= t('Copy') ?></button>
            </div>
        </li>
        <li>
            <p id="mcp-progress" role="status" data-url="<?= $this->url->href('MachineController', 'progress', ['plugin' => 'McpServer', 'id' => $setup['id']]) ?>"
               data-list="<?= $this->url->href('MachineController', 'index', ['plugin' => 'McpServer']) ?>"
               data-waiting="<?= $this->text->e(t('Waiting for the machine…')) ?>"><?= t('Open Machines again to see whether it connected.') ?></p>
        </li>
    </ol>
</section>
