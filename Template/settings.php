<?php

declare(strict_types=1);

use Kanboard\Plugin\McpServer\Ops\Limits;

$fields = [Limits::MODE => [t('Limits mode'), '', 'sm']] + $limitFields;
$modes = ['observe' => t('Observe'), 'enforce' => t('Enforce')];
if (isset($errors[Limits::MODE])) {
    $modes = ['' => t('Select a mode')] + $modes;
}
?>
<link rel="stylesheet" href="<?= $this->text->e($this->url->dir()) ?>plugins/McpServer/Assets/machines.css">
<div class="page-header"><h2><?= t('MCP Server') ?></h2></div>

<p><?= t('Check that the server responds, then create a token. You can keep the default limits.') ?></p>
<p>
    <?= $this->url->link(t('Check server health'), 'McpController', 'health', ['plugin' => 'McpServer']) ?>
    · <?= $this->url->link(t('Connect a client'), 'TokenController', 'index', ['plugin' => 'McpServer']) ?>
</p>
<div data-slot="settings-page" data-layout="split">
    <form method="post" action="<?= $this->url->href('SettingsController', 'save', ['plugin' => 'McpServer']) ?>" data-settings-form>
        <?= $this->form->csrf() ?>
        <section id="mcpserver-limits" data-slot="settings-section">
            <header><h3><?= t('Limits') ?></h3></header>
            <div data-part="body">
                <?php foreach ($fields as $key => [$label, $unit, $width]) : ?>
                    <?php
                    $isMode = $key === Limits::MODE;
                    $error = $errors[$key] ?? '';
                    $descriptionId = $key . '-desc';
                    $errorId = $key . '-error';
                    $describedBy = $descriptionId . ($error === '' ? '' : ' ' . $errorId);
                    $attributes = ['required="required"', 'aria-describedby="' . $describedBy . '"'];
                    if ($error !== '') {
                        $attributes[] = 'aria-invalid="true"';
                    }
                    ?>
                    <div data-slot="setting" data-width="<?= $width ?>">
                        <?= $this->form->label($label, $key) ?>
                        <p class="form-help" data-part="desc" id="<?= $descriptionId ?>">
                            <?php if ($isMode) : ?>
                                <?= t('Observe records events that would be refused. Enforce refuses requests that exceed a limit. Failed authentication limits always refuse, in either mode.') ?>
                            <?php else : ?>
                                <?= t('Default value is %d.', Limits::DEFAULTS[$key]) ?>
                                <?= t('Enter 1 to 2147483647.') ?>
                            <?php endif ?>
                        </p>
                        <div data-part="control">
                            <?php if ($isMode) : ?>
                                <?= $this->form->select($key, $modes, $values, [], $attributes) ?>
                            <?php else : ?>
                                <span data-part="with-unit">
                                    <?= $this->form->input('number', $key, $values, [], [...$attributes, 'min="1"', 'max="2147483647"']) ?>
                                    <?= $this->text->e($unit) ?>
                                </span>
                            <?php endif ?>
                            <p data-part="error" id="<?= $errorId ?>"<?= $error === '' ? ' hidden' : '' ?>><?= $this->text->e($error) ?></p>
                        </div>
                    </div>
                <?php endforeach ?>
            </div>
        </section>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?php
                echo match (count($errors)) {
                    0 => t('All changes saved'),
                    1 => t('1 field needs fixing'),
                    default => t('%d fields need fixing', count($errors)),
                };
            ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>

    <?php if ($refused !== []) : ?>
        <section id="mcpserver-refused" data-slot="settings-section" data-own-actions>
            <header><h3><?= t('Plugin tools that did not load') ?></h3></header>
            <div data-part="body">
                <p><?= t('Clients cannot see these tools. Update the plugin or MCP Server, or send the reason to the plugin author.') ?></p>
                <div class="table-wrap"><table>
                    <thead>
                        <tr>
                            <th scope="col"><?= t('Plugin') ?></th>
                            <th scope="col"><?= t('Tool') ?></th>
                            <th scope="col"><?= t('Reason') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($refused as $refusal) : ?>
                            <tr>
                                <td><?= $this->text->e($refusal['plugin']) ?></td>
                                <td><?= $refusal['tool'] === null ? t('All of its tools') : $this->text->e($refusal['tool']) ?></td>
                                <td><?= $this->text->e($refusal['reason']) ?></td>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table></div>
            </div>
        </section>
    <?php endif ?>

    <?php if ($metrics['outcome'] !== []) : ?>
        <section id="mcpserver-metrics" data-slot="settings-section" data-own-actions>
            <header><h3><?= t('Metrics') ?></h3></header>
            <div data-part="body">
                <?php foreach ([
                    'user' => t('Requests by user ID'),
                    'ip' => t('Requests by IP'),
                    'tool' => t('Requests by tool'),
                    'outcome' => t('Requests by outcome'),
                    'latency_ms' => t('Latency in milliseconds'),
                    'would_refuse' => t('Requests that would have been refused'),
                ] as $key => $label) : ?>
                    <div>
                        <h4><?= $this->text->e($label) ?></h4>
                        <?php if ($metrics[$key] === []) : ?>
                            <p><?= t('No events recorded.') ?></p>
                        <?php else : ?>
                            <dl data-slot="fact-list">
                                <?php foreach ($metrics[$key] as $name => $value) : ?>
                                    <dt><?= $this->text->e((string) $name) ?></dt>
                                    <dd><?= $this->text->e($value === null ? '—' : (string) $value) ?></dd>
                                    <dd></dd>
                                <?php endforeach ?>
                            </dl>
                        <?php endif ?>
                    </div>
                <?php endforeach ?>
            </div>
        </section>
    <?php endif ?>

    <section id="mcpserver-audit" data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Recent audit events') ?></h3></header>
        <div data-part="body">
            <div class="table-wrap"><table>
                <thead>
                    <tr>
                        <th scope="col"><?= t('Time (UTC)') ?></th>
                        <th scope="col"><?= t('User ID') ?></th>
                        <th scope="col"><?= t('Tool') ?></th>
                        <th scope="col"><?= t('Outcome') ?></th>
                        <th scope="col"><?= t('Latency (ms)') ?></th>
                        <th scope="col"><?= t('IP address') ?></th>
                        <th scope="col"><?= t('Would refuse') ?></th>
                        <th scope="col"><?= t('Machine') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$audit): ?>
                        <tr><td colspan="8"><?= t('No requests yet. Call whoami from your client to verify the connection.') ?></td></tr>
                    <?php endif ?>
                    <?php foreach ($audit as $event) : ?>
                        <tr>
                            <td><?= $this->text->e(gmdate('Y-m-d H:i:s', (int) $event['created_at'])) ?></td>
                            <?php foreach (['user_id', 'tool', 'outcome', 'ms', 'ip', 'would_refuse'] as $column) : ?>
                                <td><?= $this->text->e((string) $event[$column]) ?></td>
                            <?php endforeach ?>
                            <td><?= $event['machine_key_id'] === null ? '' : $this->text->e(($machineNames[$event['machine_key_id']] ?? '') . ' (#' . $event['machine_key_id'] . ')') ?></td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table></div>
        </div>
    </section>

    <section id="mcpserver-machines" data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Machines') ?></h3></header>
        <div data-part="body">
            <?php if ($machines === []) : ?>
                <p><?= t('No machine is connected. People connect their own under Profile → Machines.') ?></p>
            <?php else : ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th scope="col"><?= t('Owner') ?></th>
                                <th scope="col"><?= t('Name') ?></th>
                                <th scope="col"><?= t('Agents') ?></th>
                                <th scope="col"><?= t('Scope') ?></th>
                                <th scope="col"><?= t('Last used') ?></th>
                                <th scope="col"><?= t('Expires') ?></th>
                                <th scope="col"><?= t('Connected from') ?></th>
                                <th scope="col"><?= t('Actions') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($machines as $machine) : ?>
                                <tr>
                                    <td><?= $this->text->e($machine['owner']) ?></td>
                                    <td><?= $this->text->e($machine['name'] . ' (#' . $machine['id'] . ')') ?></td>
                                    <td><?= $this->text->e(implode(', ', $machine['agents'])) ?></td>
                                    <td><?= $machine['scope'] === 'write' ? t('Read-write') : t('Read-only') ?></td>
                                    <td><?= $machine['last_used_at'] === null ? t('Never') : $this->text->e($this->dt->datetime($machine['last_used_at'])) ?></td>
                                    <td><?= $this->text->e($this->dt->datetime($machine['expires_at'])) ?></td>
                                    <td><?= $machine['connected_at'] === null ? t('Not yet') : $this->text->e($machine['connected_ip'] ?? '?') ?></td>
                                    <td>
                                        <form method="post" action="<?= $this->url->href('MachineController', 'revoke', ['plugin' => 'McpServer']) ?>">
                                            <?= $this->form->csrf() ?>
                                            <input type="hidden" name="machine_id" value="<?= $machine['id'] ?>">
                                            <input type="hidden" name="back" value="settings">
                                            <button type="submit" class="btn"><?= t('Revoke') ?></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach ?>
                        </tbody>
                    </table>
                </div>
            <?php endif ?>
        </div>
    </section>

    <section id="mcpserver-tokens" data-slot="settings-section" data-own-actions>
        <header><h3><?= t('MCP tokens') ?></h3></header>
        <div data-part="body">
            <p class="alert"><?= t('Only named MCP tokens work here. Create an MCP token on your profile page.') ?></p>
            <?php $shown = count($tokens) ?>
            <?php if ($tokenTotal > $shown) : ?>
                <p><?= t('Showing the newest %d of %d MCP tokens.', $shown, $tokenTotal) ?></p>
            <?php endif ?>
            <?php if ($tokens === []) : ?>
                <p><?= t('No MCP tokens have been issued.') ?></p>
            <?php else : ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th scope="col"><?= t('Owner') ?></th>
                                <th scope="col"><?= t('Name') ?></th>
                                <th scope="col"><?= t('Scope') ?></th>
                                <th scope="col"><?= t('Created') ?></th>
                                <th scope="col"><?= t('Last used') ?></th>
                                <th scope="col"><?= t('Expires') ?></th>
                                <th scope="col"><?= t('Actions') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tokens as $token) : ?>
                                <tr>
                                    <td><?= $this->text->e($token['username']) ?></td>
                                    <td><?= $this->text->e($token['name']) ?></td>
                                    <td><?= $token['scope'] === 'write' ? t('Read-write') : t('Read-only') ?></td>
                                    <td><?= $this->text->e($this->dt->datetime((int) $token['created_at'])) ?></td>
                                    <td><?= $token['last_used_at'] === null ? t('Never') : $this->text->e($this->dt->datetime((int) $token['last_used_at'])) ?></td>
                                    <td><?= $token['expires_at'] === null ? t('Never') : $this->text->e($this->dt->datetime((int) $token['expires_at'])) ?></td>
                                    <td>
                                        <form method="post" action="<?= $this->url->href('TokenController', 'revoke', ['plugin' => 'McpServer']) ?>">
                                            <?= $this->form->csrf() ?>
                                            <input type="hidden" name="token_id" value="<?= $this->text->e($token['id']) ?>">
                                            <input type="hidden" name="back" value="settings">
                                            <button type="submit" class="btn"><?= t('Revoke') ?></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach ?>
                        </tbody>
                    </table>
                </div>
            <?php endif ?>
        </div>
    </section>
</div>
