// Profile → Machines. Every form works without this file.
(() => {
    const setup = document.getElementById('mcp-setup-title');
    (document.querySelector('.mcp-form [aria-invalid=true]') ?? setup)?.focus();

    for (const button of document.querySelectorAll('[data-copy]')) {
        if (!navigator.clipboard) break;
        button.hidden = false;
        const label = button.textContent;
        button.addEventListener('click', async () => {
            const code = document.getElementById(button.dataset.copy);
            try {
                await navigator.clipboard.writeText(code.textContent);
                button.textContent = button.dataset.copied;
                setTimeout(() => { button.textContent = label; }, 2000);
            } catch {
                getSelection().selectAllChildren(code);
            }
        });
    }

    // One form at a time, with the first field ready to type in.
    document.addEventListener('toggle', (event) => {
        const details = event.target;
        if (!details.open || !details.closest('.mcp-actions, .mcp-new') || details.querySelector('[aria-invalid=true]')) return;
        details.querySelector('input:not([type=hidden]), select')?.focus();
    }, true);

    document.addEventListener('submit', (event) => {
        const button = event.target.closest('.mcp-form')?.querySelector('button[type=submit]');
        if (!button) return;
        if (button.disabled) return event.preventDefault();
        button.dataset.label = button.textContent;
        button.textContent = button.dataset.busy ?? button.textContent;
        button.disabled = true;
    });
    addEventListener('pageshow', () => {
        for (const button of document.querySelectorAll('.mcp-form button[data-label]')) {
            button.textContent = button.dataset.label;
            button.disabled = false;
        }
    });

    const progress = document.getElementById('mcp-progress');
    if (!progress) return;
    progress.textContent = progress.dataset.waiting;
    let state = 'waiting';
    const look = async () => {
        try {
            const reply = await fetch(progress.dataset.url, { headers: { Accept: 'application/json' } });
            const now = await reply.json();
            if (now.state !== state) {
                state = now.state;
                progress.dataset.state = state;
                progress.textContent = now.message;
                const page = new DOMParser().parseFromString(await (await fetch(progress.dataset.list)).text(), 'text/html');
                const fresh = page.getElementById('mcp-machines');
                if (fresh) document.getElementById('mcp-machines').replaceWith(fresh);
            }
        } catch { /* Offline for a moment: the next look tells. */ }
        if (state === 'waiting' || state === 'unfinished') setTimeout(look, 3000);
    };
    setTimeout(look, 3000);
})();
