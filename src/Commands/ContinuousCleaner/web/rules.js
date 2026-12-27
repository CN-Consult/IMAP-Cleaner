$(function () {
    if (document.body.dataset.empty === '1') return;
    const field = name => document.getElementById('rl-' + name);
    const lists = {white: 'Allow', gray: 'Graylist', black: 'Block'};
    const types = {sender: 'Sender', domain: 'Exact domain', wildcard: 'Wildcard'};
    const icons = {white: 'check', gray: 'filter', black: 'ban'};
    const pattern = row => (row.scope === 'wildcard' ? '*.' : '') + row.value;
    const source = value => ({cli:'CLI', web:'Web'}[value] || value.replace(':', ': '));
    const csrf = document.querySelector('[name="csrf-token"]').content;
    const dialog = field('dialog');
    const pageSize = 25;
    let page = 0, snapshot, rowsById, editing, action, revision, requestId = 0;
    const element = (tag, text, cls = '') => {
        const node = document.createElement(tag);
        node.className = cls;
        if (text !== null) node.textContent = text;
        return node;
    };
    function button(label, icon, handle, cls = '') {
        const btn = element('button', null, cls);
        btn.type = 'button';
        btn.title = label;
        btn.setAttribute('aria-label', label);
        btn.onclick = handle;
        btn.append(icon ? element('i', null, 'fas fa-' + icon) : label);
        return btn;
    }
    function feedback(text, warning = false) {
        field('message').className = warning ? 'alert alert-warning' : 'alert alert-success';
        field('message').hidden = !text;
        field('message').textContent = text;
    }
    async function api(data, account = snapshot?.account) {
        const options = {headers: {}};
        if (data) {
            options.method = 'POST';
            options.headers['X-CSRF-Token'] = csrf;
            if (data instanceof FormData) options.body = data;
            else {
                options.headers['Content-Type'] = 'application/json';
                options.body = JSON.stringify(data);
            }
        }
        const response = await fetch('backend/rules/' + (account ? '?account=' + account : ''), options);
        if (response.status === 401) location.reload();
        const result = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(result.error || 'Request failed. Refresh and try again.');
        return result;
    }

    function render() {
        if (!snapshot) return;
        const query = field('search').value.toLowerCase().trim();
        const status = field('status').value;
        const filtered = snapshot.items.filter(row =>
            (!field('list').value || field('list').value === row.verdict) &&
            (!field('type').value || field('type').value === row.scope) &&
            (!status || (status === 'conflict' ? row.conflicts.length : status === (row.enabled ? 'active' : 'paused'))) &&
            [pattern(row), row.display_name, ...row.sources].join(' ').toLowerCase().includes(query)
        );
        page = Math.max(0, Math.min(page, Math.ceil(filtered.length / pageSize) - 1));
        const start = page * pageSize;
        const fragment = document.createDocumentFragment();
        for (const row of filtered.slice(start, start + pageSize)) {
            const tr = element('tr', null, row.enabled ? '' : 'rl-paused');
            const rule = element('td', null);
            rule.append(element('strong', pattern(row)), element('small',
                [types[row.scope], row.display_name !== row.value && row.display_name, !row.enabled && 'Paused'].filter(Boolean).join(' · ')));
            if (row.broad) rule.append(element('small', '⚠ Public suffix · includes unrelated domains', 'rl-conflict'));
            if (row.conflicts.length) {
                rule.append(button('⚠ ' + row.conflicts.length + (row.conflicts.length === 1 ? ' conflict' : ' conflicts'),
                    null, () => openDialog('conflict', row), 'rl-link rl-conflict'));
            }
            const list = element('td', null);
            const pill = element('span', null, 'rl-pill rl-' + row.verdict);
            pill.append(element('i', null, 'fas fa-' + icons[row.verdict]), lists[row.verdict]);
            list.append(pill);
            const origin = element('td', row.sources.map(source).join(' · '), 'rl-source');
            const hits = element('td', null, 'rl-hits');
            const last = row.last_hit ? new Date(row.last_hit.replace(' ', 'T') + 'Z').toLocaleString() : 'No hits yet';
            hits.append(element('strong', row.hits), element('small', last));
            const tools = element('td', null, 'rl-actions');
            if (snapshot.writable) {
                tools.append(
                    button('Edit ' + pattern(row), 'pen', () => openDialog('edit', row), 'btn'),
                    button((row.enabled ? 'Pause ' : 'Enable ') + pattern(row), row.enabled ? 'pause' : 'play',
                        () => openDialog('toggle', row), 'btn'),
                    button('Delete ' + pattern(row), 'trash-alt', () => openDialog('delete', row), 'btn rl-delete')
                );
            }
            const account = snapshot.accounts.find(item => item.id === row.account_id);
            const owner = element('td', account.name, 'rl-account');
            owner.append(element('small', account.email));
            owner.title = account.server + ':' + account.port;
            tr.append(rule, list, owner, origin, hits, tools);
            fragment.append(tr);
        }
        field('body').replaceChildren(fragment);
        field('empty').hidden = filtered.length !== 0;
        field('range').textContent = filtered.length
            ? (start + 1) + '–' + Math.min(filtered.length, start + pageSize) + ' of ' + filtered.length : '0 rules';
        field('prev').disabled = page === 0;
        field('next').disabled = start + pageSize >= filtered.length;
    }

    async function load(background = false, account = snapshot?.account) {
        const id = ++requestId;
        try {
            const data = await api(null, account);
            if (id !== requestId || (background && dialog.open)) return;
            const changed = snapshot?.revision !== data.revision;
            if (background && JSON.stringify(data.accounts) === JSON.stringify(snapshot?.accounts) && !changed && data.writable === snapshot.writable &&
                data.items.every((row, i) => row.hits === snapshot.items[i].hits)) return;
            snapshot = data;
            showAccount(field('account'), field('worker'), data);
            rowsById = new Map(data.items.map(row => [row.id, row]));
            const active = data.items.filter(row => row.enabled).length;
            const conflicts = data.items.filter(row => row.conflicts.length).length;
            field('count').textContent = active + ' active · ' + (data.items.length - active) + ' paused · '
                + conflicts + ' with conflicts' + (data.writable ? '' : ' · Read only');
            field('add').disabled = field('import').disabled = !data.writable;
            field('export').disabled = !data.items.length;
            if (changed || !background) field('result').hidden = true;
            render();
        } catch (error) {
            if (id !== requestId) return;
            if (snapshot) showAccount(field('account'), field('worker'), snapshot);
            feedback(error.message, true);
        }
    }

    function describe(row) {
        return lists[row.verdict] + ' · ' + types[row.scope] + ' · ' + pattern(row);
    }

    function matchLine(row, prefix) {
        const line = element('div', null, 'rl-match');
        line.append(element('span', prefix + describe(row)));
        if (snapshot.writable) {
            line.append(button('Edit', null, () => openDialog('edit', row), 'rl-link'));
        }
        return line;
    }

    field('test').onsubmit = async event => {
        event.preventDefault();
        const sender = field('address').value.trim();
        const result = field('result');
        const account = snapshot?.account;
        if (!account) return;
        try {
            const test = await api({action: 'test', sender});
            if (account !== snapshot?.account) return;
            if (test.revision !== snapshot?.revision) await load();
            if (test.revision !== snapshot?.revision) throw new Error('Rules changed. Test again.');
            if (sender !== field('address').value.trim()) return;
            result.replaceChildren(element('strong', test.matches.length ?
                'Effective rule for ' + sender : 'No active rule matches. This sender goes to review.'));
            test.matches.forEach((id, i) => result.append(matchLine(rowsById.get(id), i === 0 ? 'Winner · ' : 'Lower priority · ')));
        } catch (error) {
            result.textContent = error.message;
        }
        result.hidden = false;
    };
    field('address').oninput = () => field('result').hidden = true;

    function updateType() {
        const type = field('scope').value;
        field('value').placeholder = {sender:'sender@example.com', domain:'example.com', wildcard:'*.example.com'}[type];
        field('hint').textContent = {
            sender:'Only this address.',
            domain:'Matches this domain without its subdomains.',
            wildcard:'Matches subdomains only. A public suffix such as *.co.uk can include unrelated organizations.'
        }[type];
    }

    function updateImport() {
        const json = action === 'import' && field('file').files[0]?.name.toLowerCase().endsWith('.json');
        field('listbox').hidden = json || !['create','edit','import'].includes(action);
        field('verdict').required = !field('listbox').hidden;
    }

    function openDialog(mode, row = null) {
        if (!snapshot) return;
        action = mode;
        editing = row;
        revision = snapshot.revision;
        const changing = mode === 'edit' || mode === 'create';
        const toggle = row?.enabled ? 'Pause' : 'Enable';
        const titles = {create:'Add rule', edit:'Edit rule', delete:'Delete rule?', toggle:toggle + ' rule?', import:'Import rules', conflict:'Conflicting rules'};
        if (dialog.open) dialog.close();
        field('form').reset();
        showAccount(field('target'), field('target-note'), snapshot, !!row);
        field('title').textContent = titles[mode];
        field('fields').hidden = !changing;
        field('value').required = changing;
        field('filebox').hidden = mode !== 'import';
        field('file').required = mode === 'import';
        field('error').hidden = true;
        field('submit').hidden = mode === 'conflict';
        field('submit').className = mode === 'delete' ? 'btn btn-danger' : 'btn btn-primary';
        field('submit').textContent = {delete:'Delete', toggle, import:'Import'}[mode] || 'Save rule';
        field('cancel').textContent = mode === 'conflict' ? 'Close' : 'Cancel';
        field('verdict').value = row?.verdict || '';
        field('scope').value = row?.scope || 'sender';
        field('value').value = row ? pattern(row) : '';
        field('name').value = row?.display_name || '';
        const info = field('info');
        info.replaceChildren();
        if (mode === 'conflict') {
            info.append(element('strong', describe(row)), element('p', 'These rules overlap. Allow wins over Graylist, then Block. Test a sender to see the exact order.', 'rq-sub'));
            for (const id of row.conflicts) info.append(matchLine(rowsById.get(id), ''));
        } else if (mode === 'toggle' || mode === 'delete') {
            info.append(element('strong', describe(row)), element('p', mode === 'delete'
                ? 'This removes the rule and its hit history. Previously moved mail stays in place.'
                : 'The worker will use the updated list on the next scan.', 'mt-2'));
        } else if (mode === 'edit') {
            info.append(element('div', 'Changing the pattern, type or list resets the hit count. ' +
                (row.enabled ? '' : 'This rule will stay paused.'), 'rq-sub'));
        }
        updateImport();
        updateType();
        dialog.showModal();
    }

    field('form').onsubmit = async event => {
        event.preventDefault();
        if (action === 'conflict' || field('submit').disabled) return;
        const target = Number(field('target').value);
        field('target').disabled = true;
        const verdict = field('verdict').value;
        let data = {action, revision, id: editing?.id, verdict, scope:field('scope').value,
            value:field('value').value, display_name:field('name').value};
        if (action === 'import') {
            data = new FormData();
            data.append('file', field('file').files[0]);
            data.append('revision', revision);
            data.append('verdict', verdict);
        }
        field('submit').disabled = true;
        field('error').hidden = true;
        try {
            if (target !== snapshot.account) {
                const destination = await api(null, target);
                if (data instanceof FormData) data.set('revision', destination.revision);
                else data.revision = destination.revision;
            }
            if (['create','edit'].includes(action) && data.scope === 'wildcard') {
                const check = await api({...data, action:'inspect'}, target);
                if (check.broad && !confirm('*.' + check.value + ' covers every subdomain of this public suffix, including unrelated organizations. Save this rule?')) return;
            }
            const result = await api(data, target);
            dialog.close();
            const notes = {create:'Rule added.', edit:'Rule saved.', toggle:editing?.enabled ? 'Rule paused.' : 'Rule enabled.',
                delete:'Rule deleted.', import:result.changed + (result.changed === 1 ? ' new rule' : ' new rules') + ' imported. Existing settings kept.'};
            feedback(notes[action] + ' Changes apply when this account is next scanned.');
            if (['create','import'].includes(action)) {
                for (const key of ['search','type','status','list']) field(key).value = '';
                page = 0;
            }
            if (target !== snapshot.account) field('address').value = '';
            await load(false, target);
            if (field('address').value.trim()) field('test').requestSubmit();
        } catch (error) {
            field('error').textContent = error.message;
            field('error').hidden = false;
        } finally {
            field('submit').disabled = false;
            field('target').disabled = !!editing || snapshot.accounts.length === 1;
        }
    };

    field('export').onclick = () => {
        if (!snapshot) return;
        const items = snapshot.items.map(({verdict,scope,value,display_name,enabled}) => ({verdict,scope,value,display_name,enabled}));
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([JSON.stringify(items, null, 2)], {type:'application/json'}));
        link.download = 'imap-cleaner-rules.json';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 5000);
    };
    field('account').onchange = async () => {
        const target = Number(field('account').value);
        field('account').disabled = true;
        feedback('');
        page = 0;
        field('address').value = '';
        field('result').hidden = true;
        document.querySelector('.rl-library').inert = true;
        field('test').inert = true;
        field('add').disabled = field('import').disabled = field('export').disabled = true;
        await load(false, target);
        document.querySelector('.rl-library').inert = false;
        field('test').inert = false;
        field('add').disabled = field('import').disabled = !snapshot.writable;
        field('export').disabled = !snapshot.items.length;
    };
    field('target').onchange = () => {
        showAccount(field('target'), field('target-note'), {...snapshot, account: Number(field('target').value)});
    };
    field('scope').onchange = updateType;
    field('file').onchange = updateImport;
    field('cancel').onclick = field('close').onclick = () => dialog.close();
    field('add').onclick = () => openDialog('create');
    field('import').onclick = () => openDialog('import');
    field('refresh').onclick = () => { feedback(''); load(); };
    field('prev').onclick = () => { page--; render(); };
    field('next').onclick = () => { page++; render(); };
    for (const key of ['search','type','list','status']) field(key).oninput = () => { page = 0; render(); };
    $('#rulesNav').on('click', () => {
        if (window.innerWidth < 992) $('body').removeClass('sidebar-open').addClass('sidebar-closed sidebar-collapse');
        feedback('');
        if (dashboardTarget && snapshot && dashboardTarget !== snapshot.account) {
            field('account').value = dashboardTarget;
            field('account').onchange();
        } else {
            load(false, dashboardTarget);
        }
    });
    window.setInterval(() => {
        if (!document.hidden && !dialog.open && !field('test').inert && $('#rulesNav').hasClass('active')) load(true);
    }, 20000);
    if (location.hash === '#rules') $('#rulesNav').trigger('click');
});
