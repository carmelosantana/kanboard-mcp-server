<?php declare(strict_types=1);
$username = $user['username'];
$endpoint = $this->url->to('McpController', 'full', ['plugin' => 'McpServer']);
?>
<link rel="stylesheet" href="<?= $this->text->e($this->url->dir()) ?>plugins/McpServer/Assets/setup.css">
<div class="mcp-setup">
<div class="page-header"><h2><?= t('MCP token created') ?></h2></div>
<p><strong><?= $this->text->e($name) ?></strong> · <?= $scope === 'read' ? t('Read-only') : t('Read-write') ?>
    · <?= $expiresAt === null ? t('No expiry') : t('Expires %s', $this->text->e($this->dt->datetime($expiresAt))) ?></p>
<h3><?= t('2. Connect your client') ?></h3>
<p class="alert"><?= t('Save the token now. Once you leave this page you can only revoke it and create a new one.') ?></p>
<label for="mcp-url"><?= t('Server URL for Streamable HTTP') ?></label>
<div class="mcp-copy">
<input type="text" id="mcp-url" readonly value="<?= $this->text->e($endpoint) ?>">
<button type="button" class="btn" data-mcp-copy="url" hidden><?= t('Copy URL') ?></button>
</div>
<label for="mcp-token"><?= t('MCP token') ?></label>
<div class="mcp-copy">
<input type="password" id="mcp-token" readonly autocomplete="off" spellcheck="false"
       value="<?= $this->text->e($token) ?>" data-username="<?= $this->text->e($username) ?>">
<button type="button" class="btn" data-mcp-copy="token" hidden><?= t('Copy token') ?></button>
</div>
<p><?= t('In the bearer token field, include your username and a colon before the token.') ?>
    <code><?= $this->text->e($username) ?>:&lt;token&gt;</code></p>
<button type="button" class="btn btn-blue" data-mcp-copy="bearer" hidden><?= t('Copy username and token') ?></button>
<p id="mcp-status" role="status"></p>
<details>
    <summary><?= t('Other connection options') ?></summary>
    <p><?= t('For a custom HTTP header, use') ?> <code>Authorization: Bearer <?= $this->text->e($username) ?>:&lt;token&gt;</code></p>
    <p><?= t('For a client that only supports stdio, run the installer from a local McpServer copy. Paste just the token when prompted.') ?></p>
    <code id="mcp-install"><?= $this->text->e('bash scripts/install-token.sh ' . escapeshellarg($username)) ?></code>
</details>
<h3><?= t('3. Verify your connection') ?></h3>
<p><?= t('Save the server in your client and ask it to call whoami. Check that it returns your username, %s. Last used will update on your tokens page.', $this->text->e($username)) ?></p>
<p><?= $this->url->link(t('Back to MCP tokens'), 'TokenController', 'index', ['plugin' => 'McpServer']) ?></p>
</div>
<script defer src="<?= $this->text->e($this->url->dir()) ?>plugins/McpServer/Assets/setup.js"></script>
