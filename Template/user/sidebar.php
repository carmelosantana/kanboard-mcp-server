<?php declare(strict_types=1); ?>
<?php if ($this->user->isCurrentUser($user['id'])): ?>
    <li <?= $this->app->checkMenuSelection('TokenController', '', 'McpServer') ?>>
        <?= $this->url->link(t('MCP tokens'), 'TokenController', 'index', ['plugin' => 'McpServer']) ?>
    </li>
    <li <?= $this->app->checkMenuSelection('MachineController', '', 'McpServer') ?>>
        <?= $this->url->link(t('Machines'), 'MachineController', 'index', ['plugin' => 'McpServer']) ?>
    </li>
<?php endif ?>
