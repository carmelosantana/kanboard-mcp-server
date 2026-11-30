<?php

use Kanboard\Plugin\McpServer\Ops\Limits;

if (!empty($mcpServerSidebar)) : ?>
    <li <?= $this->app->checkMenuSelection('SettingsController', 'show', 'McpServer') ?>>
        <?= $this->url->link(t('MCP Server'), 'SettingsController', 'show', ['plugin' => 'McpServer']) ?>
    </li>
    <?php return; ?>
<?php endif ?>
<?php $recommendations = (new Limits($this->form->db, $this->form->configModel))->recommendations() ?>

<div class="page-header"><h2><?= t('MCP Server') ?></h2></div>

<form method="post" action="<?= $this->url->href('SettingsController', 'save', ['plugin' => 'McpServer']) ?>">
    <?= $this->form->csrf() ?>
    <?= $this->form->label(t('Limits mode'), Limits::MODE) ?>
    <?= $this->form->select(Limits::MODE, ['observe' => t('Observe'), 'enforce' => t('Enforce')], $values) ?>
    <p class="form-help"><?= t('Failed authentication limits always refuse, in either mode.') ?></p>
    <?php foreach ([
        Limits::USER => t('Requests per user per minute'),
        Limits::UNAUTH_IP => t('Unauthenticated requests per IP per minute'),
        Limits::FAILED_IP => t('Failed authentication attempts per IP per 15 minutes'),
        Limits::FAILED_IP_USER => t('Failed authentication attempts per IP and username per 15 minutes'),
        Limits::MAX_BODY => t('Maximum request body size in bytes'),
        Limits::MAX_FILE => t('Maximum file download size in bytes'),
    ] as $key => $label) : ?>
        <?= $this->form->label($label, $key) ?>
        <?= $this->form->input('number', $key, $values, [], ['min="1"', 'max="2147483647"', 'required']) ?>
        <span><?= isset($recommendations[$key]) ? t('Recommended value %s', $recommendations[$key]) : t('No recommendation available') ?></span>
    <?php endforeach ?>
    <div class="form-actions"><button type="submit" class="btn btn-blue"><?= t('Save') ?></button></div>
</form>

<?php if ($recommendations !== []) : ?>
    <form method="post" action="<?= $this->url->href('SettingsController', 'save', ['plugin' => 'McpServer']) ?>">
        <?= $this->form->csrf() ?>
        <?php foreach ($recommendations + $values as $key => $value) : ?>
            <input type="hidden" name="<?= $this->text->e($key) ?>" value="<?= $this->text->e((string) $value) ?>">
        <?php endforeach ?>
        <div class="form-actions"><button type="submit" class="btn"><?= t('Apply recommendations') ?></button></div>
    </form>
<?php endif ?>

<h2><?= t('Metrics') ?></h2>
<?php foreach ([
    'user' => t('Requests by user ID'),
    'ip' => t('Requests by IP'),
    'tool' => t('Requests by tool'),
    'outcome' => t('Requests by outcome'),
    'latency_ms' => t('Latency in milliseconds'),
    'would_refuse' => t('Requests that would have been refused'),
] as $key => $label) : ?>
    <h3><?= $this->text->e($label) ?></h3>
    <?php if ($metrics[$key] === []) : ?>
        <p><?= t('No events recorded.') ?></p>
    <?php else : ?>
        <dl>
            <?php foreach ($metrics[$key] as $name => $value) : ?>
                <dt><?= $this->text->e((string) $name) ?></dt>
                <dd><?= $this->text->e($value === null ? '—' : (string) $value) ?></dd>
            <?php endforeach ?>
        </dl>
    <?php endif ?>
<?php endforeach ?>

<h2><?= t('Recent audit events') ?></h2>
<table>
    <tr>
        <th><?= t('Time (UTC)') ?></th>
        <th><?= t('User ID') ?></th>
        <th><?= t('Tool') ?></th>
        <th><?= t('Outcome') ?></th>
        <th><?= t('Latency (ms)') ?></th>
        <th><?= t('IP address') ?></th>
        <th><?= t('Would refuse') ?></th>
    </tr>
    <?php foreach ($audit as $event) : ?>
        <tr>
            <td><?= $this->text->e(gmdate('Y-m-d H:i:s', (int) $event['created_at'])) ?></td>
            <?php foreach (['user_id', 'tool', 'outcome', 'ms', 'ip', 'would_refuse'] as $column) : ?>
                <td><?= $this->text->e((string) $event[$column]) ?></td>
            <?php endforeach ?>
        </tr>
    <?php endforeach ?>
</table>
