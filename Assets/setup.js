(() => {
    const url = document.getElementById('mcp-url');
    const token = document.getElementById('mcp-token');
    const status = document.getElementById('mcp-status');
    if (!url || !token) return;
    const endpoint = new URL(url.value, location.href);
    if (endpoint.origin !== location.origin || !window.isSecureContext) {
        status.textContent = 'Open Kanboard over HTTPS before connecting a remote client.';
        return;
    }
    url.value = endpoint.href;
    document.getElementById('mcp-install').textContent += " '" + endpoint.href.replaceAll("'", "'\\''") + "'";
    for (const button of document.querySelectorAll('[data-mcp-copy]')) {
        button.hidden = false;
        button.addEventListener('click', async () => {
            const field = button.dataset.mcpCopy === 'url' ? url : token;
            const prefix = button.dataset.mcpCopy === 'bearer' ? token.dataset.username + ':' : '';
            try {
                await navigator.clipboard.writeText(prefix + field.value);
                status.textContent = 'Copied. Paste it into your client.';
            } catch {
                field.select();
                status.textContent = prefix
                    ? 'Copy the selected token and add your username and a colon before it.'
                    : 'Copy the selected text using your keyboard.';
            }
        });
    }
})();
