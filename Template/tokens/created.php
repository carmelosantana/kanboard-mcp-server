<?php declare(strict_types=1); ?>
<div class="page-header">
    <h2><?= t('MCP token created') ?></h2>
</div>
<p id="mcp-token-copy-help"><?= t('Copy this token now and save it securely. It is shown only once.') ?></p>
<label for="mcp-token"><?= t('MCP token') ?></label>
<input type="text" id="mcp-token" value="<?= $this->text->e($token) ?>" readonly
       autocomplete="off" spellcheck="false" aria-describedby="mcp-token-copy-help">
<p><?= t('For the stdio shim, put the MCP endpoint URL and your Kanboard username in its JSON config. Install this token with %s.', 'scripts/install-token.sh') ?></p>
<p><?= $this->url->link(t('Back to MCP tokens'), 'TokenController', 'index', ['plugin' => 'McpServer']) ?></p>
