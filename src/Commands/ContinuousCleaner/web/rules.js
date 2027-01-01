$(function () {
    if (document.body.dataset.empty === '1') return;
    const field = name => document.getElementById('rl-' + name);
    const lists = {white: 'Allow', gray: 'Graylist', black: 'Block'};
    const types = {sender: 'Sender', domain: 'Exact domain', wildcard: 'Wildcard', domain_glob: 'Domain glob', address_glob: 'Address glob'};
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
    async function api(data, account = snapshot?.account, extra = '') {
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
        const response = await fetch('backend/rules/' + (account ? '?account=' + account : '') + extra, options);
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
            [pattern(row), row.display_name, row.comment, ...row.sources].join(' ').toLowerCase().includes(query)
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
            const origin = element('td', null, 'rl-source');
            for (const value of row.sources) {
                if (origin.childNodes.length) origin.append(' · ');
                const run = /^mcp:([0-9]+)$/.exec(value);
                if (run) {
                    const link = button(value, null, () => openDialog('run', row, run[1]), 'rl-link');
                    link.title = 'View triage run #' + run[1];
                    origin.append(link);
                } else {
                    origin.append(source(value));
                }
            }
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
            if (campaignMode) await loadCampaigns();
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

    let campaignMode = false, campaignData, campaignVersion = 0, previewVersion = 0;

    function resetPreview() {
        ++previewVersion;
        field('preview-result').hidden = true;
        field('preview').disabled = false;
    }

    async function previewRule() {
        const version = ++previewVersion;
        const panel = field('preview-result');
        const verdict = field('verdict').value;
        panel.hidden = false;
        if (!verdict) {
            panel.textContent = 'Choose a list to check conflicts.';
            return;
        }
        panel.textContent = 'Checking matches…';
        field('preview').disabled = true;
        try {
            const data = await api({action:'preview', scope:field('scope').value, value:field('value').value, verdict},
                Number(field('target').value));
            if (version !== previewVersion) return;
            panel.replaceChildren(element('strong', data.matches + ' open · ' + data.distinct_senders + ' senders · ' +
                data.distinct_domains + ' domains'), element('div', data.retained_matches + ' retained classifications'));
            const conflicts = data.conflicts;
            const rules = conflicts.rules.filter(rule => rule.id !== editing?.id);
            if (rules.length || conflicts.manual || conflicts.other_reservations) {
                panel.append(element('div', rules.length + ' rule conflicts · ' + conflicts.manual +
                    ' manual · ' + conflicts.other_reservations + ' reserved', 'rl-conflict'));
                for (const rule of rules.slice(0, 10)) panel.append(element('div', rule.type + ' · ' + lists[rule.verdict] + ' · ' + rule.pattern));
            }
            for (const sample of data.examples) {
                const details = element('details', null);
                details.append(element('summary', sample.sender), element('strong', sample.subject || '(No subject)'),
                    element('div', sample.preview || 'No text preview available.'));
                panel.append(details);
            }
        } catch (error) {
            if (version === previewVersion) panel.textContent = error.message;
        } finally {
            if (version === previewVersion) field('preview').disabled = false;
        }
    }

    function renderCampaigns() {
        if (!campaignData || campaignData.account !== snapshot.account) return;
        const source = field('source').value;
        const entries = campaignData[source];
        const panel = field('suggestions');
        panel.replaceChildren();
        field('explanation').textContent = {
            open:'Patterns across open reviews, including manual and reserved cases. Review examples before saving a rule.',
            cached:'Unread senders from the last scan, including messages already covered by rules. Counts may overlap other views.',
            retained:'Distinct messages in retained classification events. Earlier mail may no longer be available.',
            suggestions:'Potential overlaps only. A replacement can widen or narrow coverage. Existing rules stay unchanged.'
        }[source];
        if (!entries.length) panel.append(element('div', 'No repeated patterns found in this selection.', 'text-center p-4 rq-sub'));
        for (const item of entries) {
            const row = element('article', null, 'rl-campaign');
            const title = element('div', null);
            title.append(element('strong', item.pattern), element('small', types[item.scope] +
                (item.verdict ? ' · ' + lists[item.verdict] : ''), 'rq-sub d-block'));
            const examples = element('div', item.examples.slice(0, 3).join(' · '), 'rq-sub');
            const counts = element('div', item.rule_count ? item.rule_count + ' existing rules'
                : item.messages + ' messages · ' + item.distinct_domains + ' domains · ' + item.distinct_senders + ' senders');
            if (item.rule_ids) {
                const details = element('details', null);
                details.append(element('summary', 'Related rules'));
                for (const id of item.rule_ids) {
                    const rule = rowsById.get(id);
                    if (rule) details.append(element('div', describe(rule)));
                }
                examples.append(details);
            }
            const review = button('Review', null, () => {
                openDialog('create');
                field('scope').value = item.scope;
                field('value').value = item.pattern;
                field('verdict').value = item.verdict || 'black';
                updateType();
                previewRule();
            }, 'btn rl-light');
            review.disabled = !snapshot.writable;
            row.append(title, examples, counts, review);
            panel.append(row);
        }
    }

    async function loadCampaigns() {
        const version = ++campaignVersion;
        campaignData = null;
        field('suggestions').textContent = 'Looking for repeated patterns…';
        try {
            const data = await api({action:'campaigns'});
            if (version !== campaignVersion || data.account !== snapshot?.account) return;
            campaignData = data;
            renderCampaigns();
        } catch (error) {
            if (version === campaignVersion) field('suggestions').textContent = error.message;
        }
    }

    field('source').onchange = renderCampaigns;
    field('rescan').onclick = () => load();
    field('preview').onclick = previewRule;
    for (const name of ['scope','target','value','verdict']) field(name).addEventListener('input', resetPreview);

    function updateType() {
        const type = field('scope').value;
        field('value').placeholder = {sender:'sender@example.com', domain:'example.com', wildcard:'*.example.com', domain_glob:'*-gurus.de', address_glob:'news@*.digital'}[type];
        field('hint').textContent = {
            sender:'Only this address. For placeholders select Address glob.',
            domain_glob:'* matches zero or more characters, ? matches one. Neither crosses a dot. Keep the final label fixed.',
            address_glob:'Use * or ? within the local part or a domain label. Local parts are case-sensitive. news@*.digital excludes deeper subdomains.',
            domain:'Matches this domain without its subdomains.',
            wildcard:'Matches subdomains only. A public suffix such as *.co.uk can include unrelated organizations.'
        }[type];
    }

    function updateImport() {
        const json = action === 'import' && field('file').files[0]?.name.toLowerCase().endsWith('.json');
        field('listbox').hidden = json || !['create','edit','import'].includes(action);
        field('verdict').required = !field('listbox').hidden;
    }

    let historyRequest = 0;
    async function showHistory(row, run, request) {
        const panel = field('history');
        panel.hidden = false;
        panel.textContent = 'Loading decisions…';
        try {
            const decisions = await api(null, row.account_id, '&history=' + row.id + (run ? '&run=' + run : ''));
            if (request !== historyRequest) return;
            if (!decisions.length) {
                panel.textContent = 'No linked decisions available.';
                return;
            }
            const first = decisions[0];
            const title = run ? first.client + ' · ' + first.mode + (first.disabled_at ? ' · Disabled' : '') : 'Original MCP decisions';
            panel.replaceChildren(element('strong', title));
            const others = [];
            for (const decision of decisions) {
                const entry = element('article', null, 'rl-decision');
                if (run && decision.original_rule_id === row.id) entry.classList.add('rl-selected');
                const time = new Date(decision.created_at.replace(' ', 'T') + 'Z').toLocaleString();
                const context = run ? '' : decision.client + ' · Run #' + decision.run_id + ' · ';
                const rule = decision.pattern ? lists[decision.verdict] + ' · ' + decision.pattern : decision.spam_once ? 'Spam once' : 'Manual review';
                entry.append(element('small', context + time + ' · Message #' + decision.message_id),
                    element('strong', rule), element('div', decision.reason));
                if (run && decision.original_rule_id !== row.id) others.push(entry);
                else panel.append(entry);
            }
            if (others.length) {
                if (others.length === decisions.length) {
                    panel.append(element('p', 'No decisions linked to this rule.', 'rq-sub'));
                }
                const more = element('details', null, 'rl-other-decisions');
                more.append(element('summary', 'Other decisions in this run (' + others.length + ')'), ...others);
                panel.append(more);
            }
        } catch (error) {
            if (request === historyRequest) panel.textContent = error.message;
        }
    }

    function openDialog(mode, row = null, run = null) {
        if (!snapshot) return;
        resetPreview();
        action = mode;
        editing = row;
        revision = snapshot.revision;
        const changing = mode === 'edit' || mode === 'create';
        const toggle = row?.enabled ? 'Pause' : 'Enable';
        const titles = {run:'Triage run #' + run, create:'Add rule', edit:'Edit rule', delete:'Delete rule?', toggle:toggle + ' rule?', import:'Import rules', conflict:'Conflicting rules'};
        if (dialog.open) dialog.close();
        field('form').reset();
        showAccount(field('target'), field('target-note'), snapshot, !!row);
        field('title').textContent = titles[mode];
        field('preview').hidden = field('fields').hidden = !changing;
        field('commentbox').hidden = !changing;
        field('comment').value = row?.comment || '';
        field('history').hidden = true;
        const request = ++historyRequest;
        if (run || (mode === 'edit' && row.sources.some(value => /^mcp:[0-9]+$/.test(value)))) {
            showHistory(row, run, request);
        }
        field('value').required = changing;
        field('filebox').hidden = mode !== 'import';
        field('file').required = mode === 'import';
        field('error').hidden = true;
        field('submit').hidden = mode === 'conflict' || mode === 'run';
        field('submit').className = mode === 'delete' ? 'btn btn-danger' : 'btn btn-primary';
        field('submit').textContent = {delete:'Delete', toggle, import:'Import'}[mode] || 'Save rule';
        field('cancel').textContent = field('submit').hidden ? 'Close' : 'Cancel';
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
        dialog.scrollTop = 0;
    }

    field('form').onsubmit = async event => {
        event.preventDefault();
        if (field('submit').hidden || field('submit').disabled) return;
        const target = Number(field('target').value);
        field('target').disabled = true;
        const verdict = field('verdict').value;
        let data = {action, revision, id: editing?.id, verdict, scope:field('scope').value,
            value:field('value').value, display_name:field('name').value, comment:field('comment').value};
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
            if (['create','edit'].includes(action) && ['wildcard','domain_glob','address_glob'].includes(data.scope)) {
                const check = await api({...data, action:'inspect'}, target);
                if (check.broad && !confirm('This broad pattern can include unrelated organizations. Save this rule?')) return;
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
            if (!campaignMode && field('address').value.trim()) field('test').requestSubmit();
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
        const items = snapshot.items.map(({verdict,scope,value,display_name,enabled,comment}) => ({verdict,scope,value,display_name,enabled,comment}));
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([JSON.stringify(items, null, 2)], {type:'application/json'}));
        link.download = 'imap-cleaner-rules.json';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 5000);
    };
    field('account').onchange = async () => {
        const target = Number(field('account').value);
        ++campaignVersion;
        campaignData = null;
        field('suggestions').replaceChildren();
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
    $('#rulesNav, #campaignsNav').on('click', function () {
        campaignMode = this.id === 'campaignsNav';
        field('heading').textContent = campaignMode ? 'Campaigns' : 'Rules';
        for (const id of ['library','tester','import','export','count']) field(id).hidden = campaignMode;
        field('campaigns').hidden = !campaignMode;
        field('suggestions').replaceChildren();
        campaignData = null;
        ++campaignVersion;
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
    if (location.hash === '#campaigns') $('#campaignsNav').trigger('click');
    if (location.hash === '#rules') $('#rulesNav').trigger('click');
});
