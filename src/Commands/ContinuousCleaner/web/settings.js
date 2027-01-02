$(function () {
    const el = key => document.getElementById('ac-' + key);
    const dialog = el('dialog'), form = el('form');
    const field = key => form.elements.namedItem(key);
    const address = ['email', 'server', 'port'];
    const folders = {mailbox:'INBOX', review:'Review', spam:'Spam', gray:'Graylist'};
    const csrf = document.querySelector('[name="csrf-token"]').content;
    let editing, busy = false, sequence = 0;
    async function api(data) {
        const response = await fetch('backend/accounts/', data ? {
            method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}, body:JSON.stringify(data)
        } : {});
        if (response.status === 401) location.reload();
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'Account request failed.');
        return result;
    }
    function text(tag, value, cls) {
        const item = document.createElement(tag);
        item.textContent = value;
        item.className = cls || '';
        return item;
    }
    function message(value, type = 'danger') {
        el('message').className = 'alert alert-' + type;
        el('message').textContent = value;
        el('message').hidden = !value;
    }
    function button(label, type, fn) {
        const btn = text('button', label, 'btn ' + type);
        btn.onclick = fn;
        return btn;
    }
    function render(data) {
        el('add').disabled = !data.writable;
        el('empty').hidden = !data.writable || !!data.items.length;
        el('note').hidden = !data.writable || !data.items.length;
        if (!data.managed) message('INI configuration is active. Start the continuous cleaner without -c to manage accounts here.', 'info');
        else if (data.locked) message('Accounts locked. Check IMAP_CLEANER_ENCRYPTION_PASSWORD and restart the manager.', 'warning');
        else if (!data.writable) message('Global dry mode is read-only.', 'info');
        const items = data.items.map(row => {
            const worker = data.workers.find(w => w.account.id === row.id);
            const paused = row.mode === 'paused';
            const card = text('article', '', 'rq-panel ac-item');
            const details = text('div', '', 'ac-details');
            const title = text('h2', row.name);
            const labels = {paused:'Paused', dry:'Dry run', active:'Active'};
            const colors = {paused:'rl-gray', dry:'rl-unknown', active:'rl-white'};
            title.append(text('span', data.locked ? 'Locked' : labels[row.mode], 'ops-pill ' + (data.locked ? 'rl-black' : colors[row.mode])));
            const state = worker?.status || 'starting';
            details.append(title, text('div', row.email), text('div', row.server + ':' + row.port +
                ' · Every ' + row.interval_seconds + 's · ' + scopeLabel(row) + ' · ' + state, 'rq-sub'));
            if (worker?.simulation) {
                const result = worker.simulation;
                details.append(text('div', 'Simulation only · ' + result.white + ' allowed · ' + result.black +
                    ' spam · ' + result.gray + ' graylist · ' + result.unknown + ' would enter review', 'rq-sub'));
            }
            if (worker?.error) details.append(text('div', worker.error.reason, 'text-danger'));
            const actions = text('div', '', 'ac-actions');
            if (data.writable) {
                if (paused && state === 'paused') {
                    actions.append(button('Edit', 'rl-light', () => open(row)),
                        button('Remove', 'btn-outline-danger', () => change(row, 'remove')),
                        button('Dry run', 'rl-light', () => change(row, 'mode', 'dry')));
                } else if (!paused) actions.append(button('Pause', 'rl-light', () => change(row, 'mode', 'paused')));
                if (row.mode !== 'active' && (!paused || state === 'paused')) {
                    actions.append(button('Activate', 'btn-primary', () => change(row, 'mode', 'active')));
                }
            }
            card.append(details, actions);
            return card;
        });
        el('list').replaceChildren(...items);
    }
    async function load() {
        if (busy || dialog.open) return;
        const id = ++sequence;
        try {
            const data = await api();
            if (id === sequence && !busy && !dialog.open) render(data);
        } catch (error) { message(error.message); }
    }
    async function change(row, action, mode) {
        if (busy) return;
        if (mode === 'active' && !confirm('Activate ' + row.email + '? ' + scopeLabel(row) + '. The worker may move mail and resume queued actions.')) return;
        if (action === 'remove' && !confirm('Remove ' + row.email + ' and its saved login? Rules, history and pending reviews will be retained.')) return;
        await save({id:row.id, revision:row.revision, action, mode});
    }
    async function save(input) {
        busy = true;
        ++sequence;
        el('fields').disabled = true;
        el('list').inert = true;
        message('');
        try {
            await api(input);
            if (dialog.open) dialog.close();
            if (input.action !== 'mode') {
                // Sidebar and charts use the manager's published account snapshot.
                for (let i = 0; i < 12; i++) {
                    await new Promise(resolve => setTimeout(resolve, 300));
                    const data = await api();
                    if (JSON.stringify(data.items.map(a => [a.id,a.name])) ===
                        JSON.stringify(data.workers.map(w => [w.account.id,w.account.accountName]))) break;
                }
                location.hash = 'accounts';
                location.reload();
                return;
            }
            render(await api());
        } catch (error) {
            if (dialog.open) showError(error.message);
            else message(error.message);
        } finally {
            busy = false;
            el('fields').disabled = false;
            el('list').inert = false;
        }
    }
    function showError(value) {
        el('error').hidden = !value;
        el('error').textContent = value;
    }
    function options(names) {
        for (const [key, fallback] of Object.entries(folders)) {
            const select = field(key);
            const preferred = select.value || editing?.[key] || fallback;
            select.replaceChildren(new Option(names.length ? 'Select folder' : 'Load folders first', ''));
            for (const name of names) select.add(new Option(name, name));
            select.value = names.find(name => name.toLowerCase() === preferred.toLowerCase()) || '';
        }
    }
    function scopeLabel(row) {
        return {all:'All unread mail', days:'Last ' + row.scan_days + ' days',
            since:'From ' + row.scan_date, new:'New arrivals only'}[row.scope];
    }
    function syncScope() {
        const scope = field('scope').value;
        for (const [mode, key] of [['days','scan_days'], ['since','scan_date']]) {
            field(key).disabled = field(key).parentElement.hidden = scope !== mode;
        }
        el('reset').hidden = scope !== 'new' || editing?.scope !== 'new';
        if (el('reset').hidden) field('reset_start').checked = false;
        el('scope-note').textContent = scope === 'new'
            ? 'Starts at the first successful mailbox connection in dry or active mode. Pausing keeps this starting point.'
            : scope === 'all' ? 'Includes older unread messages. Read mail stays untouched.'
            : 'Uses the IMAP delivery date. Read mail stays untouched.';
    }
    field('scope').onchange = syncScope;
    function open(row) {
        if (busy) return;
        editing = row;
        form.reset();
        showError('');
        el('title').textContent = row ? 'Edit account' : 'Add account';
        el('result').textContent = '';
        for (const key of ['name', ...address, 'interval_seconds']) {
            if (row) field(key).value = row[key];
            field(key).readOnly = !!row && address.includes(key);
        }
        field('scope').value = row?.scope || 'all';
        field('scan_days').value = row?.scan_days || 30;
        field('scan_date').value = row?.scan_date || '';
        syncScope();
        field('password').required = !row;
        field('password').placeholder = row ? 'Leave blank to keep password' : '';
        options(row ? Object.keys(folders).map(key => row[key]) : []);
        dialog.showModal();
    }
    function payload(action) {
        return {...Object.fromEntries(new FormData(form)), action, id:editing?.id, revision:editing?.revision};
    }
    el('test').onclick = async () => {
        for (const key of [...address,'password']) if (!field(key).reportValidity()) return;
        const input = payload('test');
        busy = true;
        showError('');
        el('fields').disabled = true;
        el('result').textContent = 'Connecting…';
        try {
            const data = await api(input);
            options(data.folders);
            const {move, uidplus, mode} = data.capabilities;
            const result = el('result');
            result.textContent = 'Connected · ' + data.folders.length + ' folders\n' +
                'MOVE ' + (move ? '✓' : '–') + ' · UIDPLUS ' + (uidplus ? '✓' : '–');
            const method = document.createElement('strong');
            method.textContent = {move:'Native UID MOVE', copy:'UID COPY + UID EXPUNGE',
                unsupported:'Moves unavailable. Requires MOVE or UIDPLUS.'}[mode];
            if (mode === 'unsupported') method.className = 'text-danger';
            result.append(method);
        } catch (error) {
            showError(error.message);
            el('result').textContent = '';
        } finally {
            busy = false;
            el('fields').disabled = false;
        }
    };
    for (const key of [...address, 'password']) field(key).oninput = () => {
        el('result').textContent = '';
        options([]);
    };
    form.onsubmit = event => { event.preventDefault(); if (!busy) save(payload('save')); };
    el('add').onclick = el('first').onclick = () => open(null);
    el('close').onclick = el('cancel').onclick = () => { if (!busy) dialog.close(); };
    dialog.oncancel = event => { if (busy) event.preventDefault(); };
    dialog.onclose = () => { form.reset(); editing = null; };
    $('#accountsNav').on('click', () => {
        if (window.innerWidth < 992) $('body').removeClass('sidebar-open').addClass('sidebar-closed sidebar-collapse');
        message('');
        load();
    });
    function route() {
        if ((document.body.dataset.empty === '1' || location.hash === '#accounts') && !$('#accountsNav').hasClass('active')) {
            $('#accountsNav').trigger('click');
        }
    }
    route();
    window.addEventListener('hashchange', route);
    window.setInterval(() => {
        if (!document.hidden && $('#accountsNav').hasClass('active') && !el('list').matches(':focus-within')) load();
    }, 3000);
});
