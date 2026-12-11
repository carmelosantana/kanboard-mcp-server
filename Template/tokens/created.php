<?php declare(strict_types=1); ?>
<div class="page-header">
    <h2><?= t('MCP token created') ?></h2>
</div>
<div data-slot="setting" data-width="full">
    <label for="mcp-token"><?= t('MCP token') ?></label>
    <p class="form-help" data-part="desc" id="mcp-token-copy-help"><?= t('Copy this token now and save it securely. It is shown only once.') ?></p>
    <div data-part="control">
        <input type="text" id="mcp-token" value="<?= $this->text->e($token) ?>" readonly size="72"
               autocomplete="off" spellcheck="false" aria-describedby="mcp-token-copy-help">
    </div>
</div>
<p><?= t('For the stdio shim, put the MCP endpoint URL and your Kanboard username in its JSON config. Install this token with %s.', 'scripts/install-token.sh') ?></p>
<p><?= $this->url->link(t('Back to MCP tokens'), 'TokenController', 'index', ['plugin' => 'McpServer']) ?></p>
