$(function () {
    const el = key => document.getElementById('mc-' + key);
    const csrf = document.querySelector('[name="csrf-token"]').content;
    const endpoint = new URL('mcp/', location.href).href;
    const form = el('form');
    let busy = false;
    const text = (tag, value, cls = '') => {
        const node = document.createElement(tag);
        node.textContent = value;
        node.className = cls;
        return node;
    };
    function error(message = '') {
        el('error').hidden = !message;
        el('error').textContent = message;
    }
    function forget() {
        el('token').value = '';
        el('secret').hidden = true;
        el('add').disabled = !el('options').childElementCount;
    }
    async function api(data) {
        const response = await fetch('backend/mcp/', data ? {
            method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}, body:JSON.stringify(data)
        } : {});
        if (response.status === 401) location.reload();
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'MCP settings unavailable.');
        return result;
    }
    function render(data) {
        el('enabled').disabled = false;
        el('enabled').checked = data.enabled;
        el('status').textContent = data.enabled ? 'Enabled' : 'Disabled';
        el('status').className = 'badge badge-' + (data.enabled ? 'success' : 'secondary');
        const accounts = new Map(data.accounts.map(a => [a.id, a.name + ' · ' + a.email]));
        el('options').replaceChildren();
        for (const [id, name] of accounts) {
            const label = text('label', name);
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.value = id;
            label.prepend(input);
            el('options').append(label);
        }
        el('add').disabled = !accounts.size || !el('secret').hidden;
        el('list').replaceChildren();
        if (!data.keys.length) el('list').append(text('p', 'No API keys yet.', 'rq-sub mt-3'));
        for (const key of data.keys) {
            const item = document.createElement('div');
            const head = text('div', '', 'mc-bar');
            const revoke = text('button', 'Revoke', 'btn btn-sm btn-outline-danger');
            revoke.onclick = () => {
                if (confirm('Permanently revoke “' + key.name + '”?')) update({action:'revoke', id:key.id});
            };
            head.append(text('strong', key.name), revoke);
            const last = key.last_used ? 'Last used ' + new Date(key.last_used.replace(' ', 'T') + 'Z').toLocaleString() : 'Never used';
            item.append(head, text('div', key.accounts.map(id => accounts.get(id)).join(', ') || 'No accounts', 'rq-sub'),
                text('small', last, 'text-muted'));
            el('list').append(item);
        }
    }
    async function update(data) {
        if (busy) return;
        busy = true;
        error();
        const panel = document.querySelector('.mcp');
        panel.inert = true;
        try {
            if (data) {
                const result = await api(data);
                forget();
                form.hidden = true;
                if (result.secret && $('#mcpNav').hasClass('active')) {
                    el('token').value = result.secret;
                    el('secret').hidden = false;
                }
            }
            render(await api());
        } catch (e) {
            if (data?.action === 'toggle') el('enabled').checked = !data.enabled;
            error(e.message);
        } finally {
            busy = panel.inert = false;
        }
    }
    el('enabled').onchange = () => update({action:'toggle',enabled:el('enabled').checked});
    el('add').onclick = () => {
        form.reset();
        form.hidden = false;
        el('name').focus();
    };
    el('cancel').onclick = () => { form.hidden = true; error(); };
    form.onsubmit = event => {
        event.preventDefault();
        const accounts = Array.from(el('options').querySelectorAll('input:checked'), input => Number(input.value));
        if (!accounts.length) return error('Select at least one account.');
        update({action:'create',name:el('name').value.trim(),accounts});
    };
    el('done').onclick = forget;
    el('endpoint').textContent = endpoint;
    function config() {
        const codex = el('client').value === 'Codex';
        el('path').textContent = codex ? 'Add to ~/.codex/config.toml.' : 'Merge into .mcp.json in a trusted project.';
        el('code').textContent = codex
            ? '[mcp_servers.imap_cleaner]\nurl = ' + JSON.stringify(endpoint) + '\nbearer_token_env_var = "IMAP_CLEANER_MCP_KEY"'
            : JSON.stringify({mcpServers:{imap_cleaner:{type:'http',url:endpoint,headers:{Authorization:'Bearer ${IMAP_CLEANER_MCP_KEY}'}}}}, null, 2);
    }
    el('client').onchange = config;
    config();
    for (const [id, target] of [['url','endpoint'],['copy','token'],['config','code']]) {
        const button = el(id), label = button.textContent;
        button.onclick = async () => {
            try {
                await navigator.clipboard.writeText(el(target).value || el(target).textContent);
                button.textContent = 'Copied';
                setTimeout(() => button.textContent = label, 1500);
            } catch {
                error('Clipboard unavailable. Select and copy the text manually.');
            }
        };
    }
    $('[data-nav-item], [data-chart]').on('click', forget);
    window.addEventListener('pagehide', forget);
    $('#mcpNav').on('click', () => {
        if (window.innerWidth < 992) $('body').removeClass('sidebar-open').addClass('sidebar-closed sidebar-collapse');
        form.hidden = true;
        update();
    });
    if (location.hash === '#mcp' && document.body.dataset.empty !== '1') $('#mcpNav').trigger('click');
});
