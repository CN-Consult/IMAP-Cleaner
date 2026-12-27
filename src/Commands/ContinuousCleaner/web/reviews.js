$(function () {
    if (document.body.dataset.empty === '1') return;
    const byId = id => document.getElementById('rq-' + id);
    const all = selector => document.querySelectorAll('.reviews ' + selector);
    const api = 'backend/reviews/';
    const csrf = document.querySelector('[name="csrf-token"]').content;
    let queue, groups, current, scope, verdict, busy = false, generation = 0;
    let manualChoice = false;
    const pageSize = 100;
    const filter = byId('filter');
    const sort = byId('sort');
    sort.value = localStorage.getItem('reviewSort') || 'queue';
    let domainFilter = '', filterTimer;
    let groupKeys = [], offset = 0;
    let groupBy = localStorage.getItem('reviewGroup') === 'domain' ? 'domain' : 'sender';
    const groupKey = row => row[groupBy] || '#' + row.id;
    const label = row => row[groupBy] || 'Unknown sender #' + row.id;
    const plural = n => n + (n === 1 ? ' message' : ' messages');
    const pageOpen = () => $('#reviewNav').hasClass('active');

    async function request(url, data, account = queue?.account) {
        if (account) url += (url.includes('?') ? '&' : '?') + 'account=' + account;
        const response = await fetch(url, data ? {
            method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
            body: JSON.stringify(data)
        } : {});
        if (response.status === 401) location.reload();
        if (!response.ok) throw new Error(String(response.status));
        return response.json();
    }

    function feedback(text, error = false) {
        const box = byId('feedback');
        box.hidden = !text;
        box.textContent = text;
        box.className = error ? 'alert alert-warning' : 'alert alert-success';
    }

    function inFilter(row) {
        return !domainFilter || row.domain === domainFilter || row.domain?.endsWith('.' + domainFilter);
    }

    function renderGroups(preferredId) {
        clearTimeout(filterTimer);
        domainFilter = filter.value.trim().toLowerCase().replace(/^(@|\*\.)/, '').replace(/\.$/, '');
        byId('clear').disabled = !filter.value;
        groups = new Map();
        let visible = 0, selected;
        for (const row of queue.items) {
            if (!inFilter(row)) continue;
            visible++;
            if (row.id === preferredId) selected = row;
            const key = groupKey(row);
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(row);
        }
        all('[data-group]').forEach(button => button.setAttribute('aria-pressed', button.dataset.group === groupBy));
        groupKeys = Array.from(groups.keys());
        if (sort.value === 'most' || sort.value === 'fewest') {
            const direction = sort.value === 'most' ? -1 : 1;
            groupKeys.sort((a, b) => direction * (groups.get(a).length - groups.get(b).length));
        }
        byId('found').hidden = !domainFilter;
        byId('found').textContent = visible ? plural(visible) + ' · including subdomains' : 'No matching messages';
        byId('mobile').hidden = byId('message').hidden = !visible;
        const index = selected ? groupKeys.indexOf(groupKey(selected)) : 0;
        showPage(Math.floor(index / pageSize) * pageSize);
        if (visible) {
            void select(selected || groups.get(groupKeys[0])[0]);
        } else {
            ++generation;
            manualChoice = false;
            current = scope = verdict = null;
        }
    }

    function showPage(start) {
        offset = start;
        byId('browse').hidden = groups.size <= pageSize;
        byId('range').textContent = (start + 1) + '–' + Math.min(groups.size, start + pageSize) + ' of ' + groups.size;
        byId('back').disabled = start === 0;
        byId('forward').disabled = start + pageSize >= groups.size;
        byId('mobile').replaceChildren();
        const fragment = document.createDocumentFragment();
        for (const key of groupKeys.slice(start, start + pageSize)) {
            const rows = groups.get(key);
            const first = rows[0];
            const button = document.createElement('button');
            button.dataset.key = key;
            button.onclick = () => select(first);
            const title = document.createElement('strong');
            title.textContent = label(first);
            const sub = document.createElement('span');
            sub.textContent = queue.dry ? (groupBy === 'domain' ? first.sender : first.domain) || 'Missing or invalid address'
                : (first.deferred_at ? 'Later · ' : '') + (first.subject || '(No subject)');
            const badge = document.createElement('b');
            badge.textContent = rows.length;
            button.append(title, sub, badge);
            fragment.append(button);
            byId('mobile').add(new Option(label(first) + ' (' + rows.length + ')', key));
        }
        byId('groups').replaceChildren(fragment);
    }

    function updateImpact() {
        const wildcard = scope.key.startsWith('*.');
        all('[data-verdict]').forEach(button => {
            button.disabled = wildcard && button.dataset.verdict !== 'black';
            button.setAttribute('aria-pressed', button.dataset.verdict === verdict);
        });
        const verb = {white: 'Allow', gray: 'Graylist', black: 'Block'}[verdict];
        byId('impact').textContent = verb
            ? verb + ' ' + plural(scope.count) + ' now and future matches.'
            : 'Choose how to handle ' + plural(scope.count) + ' and future matches.';
        if (queue.dry) byId('impact').textContent = (verb ? verb + ' · ' : '') +
            plural(scope.count) + ' in this simulation. No messages will move.';
        if (scope.outside) byId('impact').textContent += ' Includes ' + plural(scope.outside) + ' outside the domain filter.';
        if (scope.broad) byId('impact').textContent += ' Warning: this public suffix includes unrelated organizations.';
        byId('save').disabled = !verdict || busy || !queue.writable;
    }

    function populateScopes(wildcards, broad = []) {
        const options = [
            ['sender', 'Sender', current.sender, row => row.sender === current.sender],
            ['domain', 'Exact domain', current.domain, row => row.domain === current.domain],
            ...wildcards.map(pattern => [pattern, 'Wildcard', pattern, row => row.domain?.endsWith(pattern.slice(1))])
        ];
        byId('scopes').replaceChildren();
        let senderRadio, best;
        for (const [key, title, value, matches] of options) {
            const matched = queue.items.filter(matches);
            const count = matched.length;
            const outside = domainFilter ? count - matched.filter(inFilter).length : 0;
            const wrapper = document.createElement('label');
            const radio = document.createElement('input');
            radio.type = 'radio';
            radio.name = 'scope';
            radio.onchange = () => {
                if (scope?.key.startsWith('*.')) verdict = null;
                scope = {key, count, matches, outside, broad: broad.includes(key)};
                if (key.startsWith('*.')) verdict = 'black';
                updateImpact();
            };
            const text = document.createElement('span');
            text.textContent = broad.includes(key) ? '⚠ Broad' : title;
            if (broad.includes(key)) {
                text.className = 'text-danger';
                wrapper.title = 'Public suffix · covers unrelated organizations';
            }
            const address = document.createElement('strong');
            address.textContent = value;
            const total = document.createElement('b');
            total.textContent = count;
            total.title = plural(count);
            wrapper.append(radio, text, address, total);
            byId('scopes').append(wrapper);
            if (key === 'sender') senderRadio = radio;
            if (key.startsWith('*.') && (!best || count > best.count ||
                (count === best.count && key.length > best.key.length))) {
                best = {radio, key, count};
            }
        }
        const preferred = best?.radio ?? senderRadio;
        preferred.checked = true;
        preferred.onchange();
        byId('scopes').onchange = () => { manualChoice = true; };
    }

    async function select(row) {
        const version = ++generation;
        current = row;
        manualChoice = false;
        verdict = scope = null;
        byId('rules').hidden = true;
        byId('save').disabled = true;
        const key = groupKey(row);
        byId('mobile').value = key;
        all('#rq-groups button').forEach(button => {
            const active = button.dataset.key === key;
            button.setAttribute('aria-current', active);
            if (active) {
                const list = byId('groups');
                if (button.offsetTop < list.scrollTop || button.offsetTop + button.offsetHeight > list.scrollTop + list.clientHeight) {
                    list.scrollTop = button.offsetTop;
                }
            }
        });
        const rows = groups.get(key);
        const index = rows.indexOf(row);
        byId('position').textContent = (index + 1) + ' / ' + rows.length;
        byId('prev').disabled = index === 0;
        byId('next').disabled = index === rows.length - 1;
        byId('prev').onclick = () => select(rows[index - 1]);
        byId('next').onclick = () => select(rows[index + 1]);
        document.querySelector('.rq-avatar').textContent = (row.display_name || row.sender || '?')[0].toUpperCase();
        byId('sender').textContent = [row.display_name, row.sender].filter(Boolean).join(' · ') || 'Unknown sender';
        byId('date').textContent = queue.dry ? '' : new Date(row.received_at).toLocaleString() + (row.deferred_at ? ' · Deferred' : '');
        byId('subject').textContent = queue.dry ? 'Inbox preview' : row.subject || '(No subject)';
        byId('text').textContent = 'Loading preview…';
        all('[data-choice]').forEach(button => button.disabled = queue.dry || !queue.writable);
        try {
            const detail = await request(api + '?id=' + row.id + (queue.dry ? '&revision=' + queue.revision : ''));
            if (version !== generation) return;
            if (queue.dry) {
                byId('subject').textContent = detail.subject || '(No subject)';
                byId('date').textContent = detail.received_at ? new Date(detail.received_at).toLocaleString() : '';
                if (detail.display_name) byId('sender').textContent = detail.display_name + ' · ' + row.sender;
            }
            byId('text').textContent = detail.preview || 'No text preview available.';
            if (row.sender && queue.writable) {
                populateScopes(detail.wildcards, detail.broad);
                byId('rules').hidden = false;
            }
        } catch {
            if (version === generation) {
                byId('text').textContent = 'Preview unavailable. Refresh the queue.';
                all('[data-choice]').forEach(button => button.disabled = true);
            }
        }
    }

    async function refresh() {
        if (pageOpen()) return load(undefined, true);
        try {
            const selected = $('#dashboardNavLink').hasClass('active') ? dashboardAccount() : undefined;
            const result = await request(api + '?count=1', null, selected);
            if (!pageOpen()) $('.rq-count').text(result.open);
        } catch {
            $('.rq-count').text('');
        }
    }

    async function load(preferred = current?.id, silent = false, account = queue?.account) {
        if (busy) return;
        busy = true;
        try {
            const known = silent && queue?.dry && queue.account === account ? '?known=' + queue.revision : '';
            const result = await request(api + known, null, account);
            if (result.unchanged) return;
            if (result.dry) {
                result.items = [];
                for (const [sender, ids] of result.groups) {
                    const domain = sender?.slice(sender.lastIndexOf('@') + 1);
                    for (const id of ids) result.items.push({id, sender, domain});
                }
                result.items.sort((a, b) => b.id - a.id);
                delete result.groups;
            }
            $('.rq-count').text(result.items.length);
            if (!pageOpen()) return;
            if (silent && queue && result.revision === queue.revision && result.writable === queue.writable) return;
            if (silent && queue && manualChoice && result.dry === queue.dry) {
                feedback('The queue has changed. Refresh before applying your rule.', true);
                byId('save').disabled = true;
                return;
            }
            showAccount(byId('account'), byId('worker'), result);
            byId('stats').textContent = result.dry ? result.items.length.toLocaleString() + ' simulated · ' + result.quarantined + ' in quarantine'
                : result.items.length + ' open · ' + result.queued + ' queued for the worker'
                + (result.writable ? '' : ' · Read only');
            byId('dry').hidden = !result.dry;
            byId('dry').textContent = 'Dry run · Unmatched mail is still in the inbox. Saving a rule updates the simulation and applies to future active scans.';
            byId('once').hidden = byId('release').hidden = !!result.dry;
            byId('save').textContent = result.dry ? 'Save rule' : 'Apply rule';
            const waiting = result.dry && !result.ready;
            byId('empty-title').textContent = result.locked ? 'Accounts locked' : waiting ? 'Waiting for a completed scan' : result.dry ? 'No unmatched messages' : 'All caught up';
            byId('empty-message').textContent = result.locked ? 'Check the encryption password and restart the manager.'
                : waiting ? 'This page updates automatically. Check the dashboard for scan progress or errors.'
                : 'New messages will appear here after the next scan.';
            if (queue?.dry !== result.dry || queue?.account !== result.account) {
                preferred = null;
                filter.value = '';
                feedback('');
            }
            queue = result;
            byId('grid').hidden = !queue.items.length;
            byId('empty').hidden = !!queue.items.length;
            renderGroups(preferred);
        } catch {
            if (queue) showAccount(byId('account'), byId('worker'), queue);
            feedback('Cannot load reviews. Refresh to try again.', true);
        } finally {
            busy = false;
        }
    }

    function nextUnmatched() {
        const start = groupKeys.indexOf(groupKey(current));
        for (let step = 0; step < groupKeys.length; ++step) {
            const key = groupKeys[(start + step) % groupKeys.length];
            const next = groups.get(key).find(row => !scope.matches(row));
            if (next) return next;
        }
    }

    async function decide(choice) {
        if (busy || !current || !queue.writable) return;
        busy = true;
        byId('grid').inert = true;
        const next = queue.dry ? nextUnmatched() : queue.items.find(row => row.id !== current.id && groupKey(row) === groupKey(current));
        const count = choice.endsWith(':once') || choice === 'later' ? 1 : scope.count;
        try {
            const saved = await request(api, {id: current.id, choice, revision: queue.revision});
            feedback(queue.dry ? 'Rule saved. ' + plural(saved.matched) + ' matched in the simulation. No mail moved.'
                : choice === 'later' ? 'Deferred. This message stays in the queue.'
                : 'Saved. ' + plural(count) + ' queued for the worker.');
        } catch (error) {
            feedback(error.message === '409' ? 'Queue changed. Your decision was not applied. Check the updated messages.'
                : 'Could not confirm the decision. Check the queue before retrying.', true);
        } finally {
            busy = false;
            if (pageOpen()) window.scrollTo({top: 0, behavior: 'instant'});
            await load(choice === 'later' ? null : next?.id ?? null);
            byId('grid').inert = false;
        }
    }

    all('[data-choice]').forEach(button => button.onclick = () => decide(button.dataset.choice));
    all('[data-verdict]').forEach(button => button.onclick = () => {
        manualChoice = true;
        verdict = button.dataset.verdict;
        updateImpact();
    });
    byId('save').onclick = () => decide(verdict + ':' + scope.key);
    function browse(start) {
        showPage(start);
        select(groups.get(groupKeys[start])[0]);
    }
    byId('back').onclick = () => browse(offset - pageSize);
    byId('forward').onclick = () => browse(offset + pageSize);
    byId('mobile').onchange = e => select(groups.get(e.target.value)[0]);
    filter.oninput = () => {
        clearTimeout(filterTimer);
        byId('clear').disabled = !filter.value;
        byId('message').hidden = true;
        filterTimer = setTimeout(() => renderGroups(), 200);
    };
    byId('clear').onclick = () => {
        filter.value = '';
        renderGroups();
        filter.focus();
    };
    sort.onchange = () => {
        localStorage.setItem('reviewSort', sort.value);
        renderGroups();
    };
    all('[data-group]').forEach(button => button.onclick = () => {
        groupBy = button.dataset.group;
        localStorage.setItem('reviewGroup', groupBy);
        renderGroups(sort.value === 'queue' ? current?.id : null);
    });
    byId('account').onchange = async () => {
        const target = Number(byId('account').value);
        if (busy) {
            byId('account').value = queue.account;
            return;
        }
        byId('account').disabled = true;
        byId('grid').inert = true;
        feedback('');
        await load(null, false, target);
        byId('grid').inert = false;
        showAccount(byId('account'), byId('worker'), queue);
    };
    byId('refresh').onclick = () => { feedback(''); load(); };
    $('#reviewNav').on('click', (event, target) => {
        if (window.innerWidth < 992) $('body').removeClass('sidebar-open').addClass('sidebar-closed sidebar-collapse');
        target ??= dashboardTarget;
        if (target) load(null, false, target);
        else load();
    });
    $('.rq-link').on('click', function () {
        $('#reviewNav').trigger('click', [this.closest('.dashboard') ? dashboardAccount() : undefined]);
    });
    if (location.hash === '#reviews') $('#reviewNav').trigger('click');
    else refresh();
    window.setInterval(() => { if (!document.hidden) refresh(); }, 15000);
});
