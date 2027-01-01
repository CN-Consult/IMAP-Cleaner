$(function () {
    const el = key => document.getElementById('mc-' + key);
    const csrf = document.querySelector('[name="csrf-token"]').content;
    const endpoint = new URL('mcp/', location.href).href;
    const form = el('form');
    let busy = false;
    let editing = null;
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
    const lists = {white:'Whitelist', gray:'Graylist', black:'Blacklist'};
    function permissions(id, name) {
        const group = text('div', '', 'mc-grant');
        const rights = text('div', '', 'mc-rights');
        const check = (parent, title, value) => {
            const label = text('label', title);
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.value = value;
            label.prepend(input);
            parent.append(label);
            return input;
        };
        const account = check(group, name, id);
        account.className = 'mc-account';
        rights.hidden = true;
        account.onchange = () => { rights.hidden = !account.checked; };
        check(rights, 'Spam once', 'spam_once');
        check(rights, 'Refer to manual triage', 'manual');
        for (const [verdict, title] of Object.entries(lists)) {
            const row = text('div', '', 'mc-scopes');
            row.append(text('strong', title));
            check(row, 'Sender', verdict + ':sender');
            check(row, 'Domain', verdict + ':domain');
            const wildcard = check(row, 'Wildcard', verdict + ':wildcard');
            const domainGlob = check(row, 'Domain glob', verdict + ':domain_glob');
            const addressGlob = check(row, 'Address glob', verdict + ':address_glob');
            const broad = check(row, 'Broad', verdict + ':broad');
            broad.disabled = true;
            wildcard.onchange = domainGlob.onchange = addressGlob.onchange = () => {
                broad.disabled = !(wildcard.checked || domainGlob.checked || addressGlob.checked);
                if (broad.disabled) broad.checked = false;
            };
            rights.append(row);
        }
        group.append(rights);
        return group;
    }
    let before = 0;
    async function runs(older = false) {
        const rows = await api(null, '?before=' + (older ? before : 0));
        const container = el('runs');
        if (!older) container.replaceChildren();
        if (!older && !rows.length) container.append(text('p', 'No reservations yet.', 'text-muted'));
        for (const run of rows) {
            before = run.id;
            const panel = text('details', '', 'mc-run');
            const count = new Set(run.decisions.filter(d => d.pattern).map(d => d.pattern)).size;
            const active = new Set(run.decisions.map(d => d.rule_id).filter(Boolean)).size;
            const manual = run.decisions.filter(d => !d.pattern && !d.spam_once).length;
            const once = run.decisions.filter(d => d.spam_once).length;
            const summary = text('summary', '#' + run.id + ' · ' + run.account + ' · ' + run.mode + ' · ' + run.client + ' · ' + run.created_at + ' UTC');
            summary.append(text('span', run.reserved + ' reserved · ' + count + ' rules · ' + run.matched + ' matches · ' + manual + ' manual · ' + once + ' spam once' + (run.disabled_at ? ' · Disabled' : ''), 'rq-sub d-block'));
            panel.append(summary);
            for (const d of run.decisions) {
                const entry = text('div', '', 'mc-entry');
                entry.append(text('strong', '#' + d.message.split(':').pop() + ' · ' + (d.pattern ? lists[d.verdict] + ' · ' + d.pattern : d.spam_once ? 'Spam once' : 'Manual review')), text('div', d.reason, 'text-muted'));
                panel.append(entry);
            }
            if (!run.disabled_at && (active || Date.parse(run.expires_at.replace(' ', 'T') + 'Z') > Date.now())) {
                const stop = text('button', 'Disable run (' + active + ' rules)', 'btn btn-sm btn-outline-danger my-2');
                stop.onclick = () => {
                    if (confirm('Disable unchanged rules and release reservations for run #' + run.id + '? Mail moves will not be undone.')) update({action:'disable_run',id:run.id});
                };
                panel.append(stop);
            }
            container.append(panel);
        }
        el('more').hidden = rows.length < 20;
    }
    el('refresh').onclick = () => runs().catch(e => error(e.message));
    el('more').onclick = () => runs(true).catch(e => error(e.message));
    async function api(data, suffix = '') {
        const response = await fetch('backend/mcp/' + suffix, data ? {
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
            el('options').append(permissions(id, name));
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
            const edit = text('button', 'Edit', 'btn btn-sm btn-outline-primary mr-2');
            edit.disabled = !accounts.size || !el('secret').hidden;
            edit.onclick = () => openForm(key);
            const actions = text('div', '', 'text-nowrap');
            actions.append(edit, revoke);
            head.append(text('strong', key.name), actions);
            const last = key.last_used ? 'Last used ' + new Date(key.last_used.replace(' ', 'T') + 'Z').toLocaleString() : 'Never used';
            item.append(head, text('div', key.accounts.map(id => accounts.get(id) + ' — ' + (key.permissions[id].join(', ') || 'Read only')).join(' · ') || 'No accounts', 'rq-sub'),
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
            await runs();
        } catch (e) {
            if (data?.action === 'toggle') el('enabled').checked = !data.enabled;
            error(e.message);
        } finally {
            busy = panel.inert = false;
        }
    }
    el('enabled').onchange = () => update({action:'toggle',enabled:el('enabled').checked});
    function openForm(key = null) {
        editing = key;
        error();
        form.reset();
        el('title').textContent = key ? 'Edit key · Secret stays unchanged' : 'New API key';
        el('save').textContent = key ? 'Save changes' : 'Generate key';
        el('name').value = key?.name ?? '';
        for (const account of form.querySelectorAll('.mc-account')) {
            const selected = key?.permissions[account.value];
            account.checked = !!selected;
            account.onchange();
            for (const box of account.closest('.mc-grant').querySelectorAll('.mc-rights input')) {
                box.checked = selected?.includes(box.value) ?? false;
                if (box.onchange) box.onchange();
            }
        }
        form.hidden = false;
        el('name').focus();
    }
    el('add').onclick = () => openForm();
    el('cancel').onclick = () => { form.hidden = true; error(); };
    form.onsubmit = event => {
        event.preventDefault();
        const grants = {};
        for (const input of el('options').querySelectorAll('.mc-account:checked')) {
            grants[input.value] = Array.from(input.closest('.mc-grant').querySelectorAll('.mc-rights input:checked'), box => box.value);
        }
        const accounts = Object.keys(grants).map(Number);
        if (!accounts.length) return error('Select at least one account.');
        const data = {action:'create',name:el('name').value.trim(),accounts,permissions:grants};
        if (editing) {
            const additions = [];
            for (const input of form.querySelectorAll('.mc-account:checked')) {
                const previous = editing.permissions[input.value];
                const added = grants[input.value].filter(value => !previous?.includes(value));
                if (!previous) added.unshift('Read');
                if (added.length) additions.push(input.parentElement.textContent + ' — ' + added.join(', '));
            }
            if (additions.length && !confirm('Give all clients using “' + editing.name + '” this additional access?\n\n' + additions.join('\n'))) return;
            Object.assign(data, {action:'edit', id:editing.id, revision:editing.revision});
        }
        update(data);
    };
    el('done').onclick = () => {
        forget();
        update();
    };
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
