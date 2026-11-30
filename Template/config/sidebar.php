<li <?= $this->app->checkMenuSelection('SettingsController', 'show', 'McpServer') ?>>
    <?= $this->url->link(t('MCP Server'), 'SettingsController', 'show', ['plugin' => 'McpServer']) ?>
</li>
