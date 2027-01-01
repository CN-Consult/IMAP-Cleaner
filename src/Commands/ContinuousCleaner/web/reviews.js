$(function () {
    if (document.body.dataset.empty === '1') return;
    const byId = id => document.getElementById('rq-' + id);
    const all = selector => document.querySelectorAll('.reviews ' + selector);
    const api = 'backend/reviews/';
    const csrf = document.querySelector('[name="csrf-token"]').content;
    let queue, groups, current, scope, verdict, busy = false, generation = 0;
    let polling = false, loadVersion = 0, preview;
    const pageSize = 100;
    const filter = byId('filter');
    const sort = byId('sort');
    const stateFilter = byId('state-filter');
    const editor = byId('editor');
    const states = new Map(Array.from(stateFilter.options, option => [option.value, option.text]));
    const triage = row => queue.triage?.[row.id] ?? {state: 'needs-triage', version: 0, reason: ''};
    sort.value = localStorage.getItem('reviewSort') || 'queue';
    let domainFilter = '', filterTimer;
    let groupKeys = [], offset = 0;
    let groupBy = localStorage.getItem('reviewGroup') === 'domain' ? 'domain' : 'sender';
    const groupKey = row => row[groupBy] || '#' + row.id;
    const senderIssues = {missing: 'Missing sender address', invalid: 'Invalid sender address', ambiguous: 'Ambiguous sender address'};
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
        if (!response.ok) {
            const body = await response.json().catch(() => null);
            throw Object.assign(new Error(body?.error || 'Review request failed (HTTP ' + response.status + ').'), {status: response.status});
        }
        return response.json();
    }

    function feedback(text, error = false) {
        const box = byId('feedback');
        box.hidden = !text;
        box.textContent = text;
        box.className = error ? 'alert alert-warning' : 'alert alert-success';
    }

    function inFilter(row) {
        return (!stateFilter.value || triage(row).state === stateFilter.value)
            && (!domainFilter || row.domain === domainFilter || row.domain?.endsWith('.' + domainFilter));
    }

    function renderGroups(preferredId, restore, retry = true) {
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
        byId('found').hidden = !domainFilter && !stateFilter.value;
        byId('found').textContent = visible ? plural(visible) + (domainFilter ? ' · including subdomains' : '') : 'No matching messages';
        byId('mobile').hidden = byId('message').hidden = !visible;
        const index = selected ? groupKeys.indexOf(groupKey(selected)) : 0;
        showPage(Math.floor(index / pageSize) * pageSize);
        if (visible) {
            void select(selected || groups.get(groupKeys[0])[0], selected ? restore : null, retry);
        } else {
            ++generation;
            editor.hidden = true;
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
            sub.textContent = queue.dry ? (groupBy === 'domain' ? first.sender : first.domain) || 'No usable sender address'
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
        if (scope.outside) byId('impact').textContent += ' Includes ' + plural(scope.outside) + ' outside the current filters.';
        if (scope.broad) byId('impact').textContent += ' Warning: this public suffix includes unrelated organizations.';
        byId('save').disabled = !verdict || busy || !queue.writable;
    }

    function populateScopes(wildcards, broad = [], restore) {
        const options = [
            ['sender', 'Sender', current.sender, row => row.sender === current.sender],
            ['domain', 'Exact domain', current.domain, row => row.domain === current.domain],
            ...wildcards.map(pattern => [pattern, 'Wildcard', pattern, row => row.domain?.endsWith(pattern.slice(1))])
        ];
        byId('scopes').replaceChildren();
        let senderRadio, best, previous;
        for (const [key, title, value, matches] of options) {
            const matched = queue.items.filter(matches);
            const count = matched.length;
            const outside = domainFilter || stateFilter.value ? count - matched.filter(inFilter).length : 0;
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
            if (key === restore?.key) previous = radio;
            if (key.startsWith('*.') && (!best || count > best.count ||
                (count === best.count && key.length > best.key.length))) {
                best = {radio, key, count};
            }
        }
        const preferred = previous ?? best?.radio ?? senderRadio;
        preferred.checked = true;
        preferred.onchange();
        if (previous) {
            verdict = restore.verdict;
            updateImpact();
        }
    }

    function showTriage(row) {
        const entry = triage(row);
        editor.hidden = true;
        byId('rules').inert = byId('once').inert = false;
        byId('edit').hidden = !queue.writable;
        byId('edit').setAttribute('aria-expanded', 'false');
        byId('state').dataset.state = entry.state;
        byId('state').textContent = states.get(entry.state);
        byId('edited').textContent = entry.actor ? entry.actor + ' · ' + new Date(entry.updated_at).toLocaleString() : '';
        byId('note').textContent = entry.reason;
    }

    byId('edit').onclick = () => {
        if (!editor.hidden) return showTriage(current);
        const entry = triage(current);
        byId('state-input').value = entry.state;
        byId('reason').value = entry.reason;
        editor.hidden = false;
        byId('rules').inert = byId('once').inert = true;
        byId('edit').setAttribute('aria-expanded', 'true');
        byId('state-input').focus();
    };
    byId('cancel').onclick = () => showTriage(current);
    editor.onsubmit = async event => {
        event.preventDefault();
        if (busy || !current || !queue.writable || editor.hidden) return;
        ++loadVersion;
        busy = true;
        byId('grid').inert = true;
        const state = byId('state-input').value;
        const leave = stateFilter.value && stateFilter.value !== state;
        const preferred = leave ? nextVisible(row => row.id !== current.id)?.id ?? null : current.id;
        try {
            await request(api, {
                action: 'triage', id: current.id, context: queue.context, version: triage(current).version,
                state, reason: byId('reason').value
            });
            feedback('Status saved for this message. No mail moved.');
            showTriage(current);
            busy = false;
            await load(preferred, false, queue.account, leave ? null : selection(true));
        } catch (error) {
            feedback(error.message, true);
        } finally {
            busy = false;
            byId('grid').inert = false;
            if (scope) updateImpact();
        }
    };

    async function select(row, restore, retry = true) {
        const version = ++generation;
        current = row;
        showTriage(row);
        preview = null;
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
        all('[data-choice]').forEach(button => button.disabled = true);
        try {
            const params = new URLSearchParams({id: row.id});
            if (queue.dry) params.set('revision', queue.revision);
            if (queue.context) params.set('context', queue.context);
            const detail = restore?.preview ?? await request(api + '?' + params);
            if (version !== generation) return;
            preview = detail;
            all('[data-choice]').forEach(button => button.disabled = !queue.writable);
            if (!row.sender) {
                const issue = senderIssues[detail.sender_issue] || 'No usable sender address';
                byId('sender').textContent = issue;
                const sub = byId('groups').querySelector('[aria-current="true"] span');
                if (queue.dry && sub) sub.textContent = issue;
            }
            if (queue.dry) {
                byId('subject').textContent = detail.subject || '(No subject)';
                byId('date').textContent = detail.received_at ? new Date(detail.received_at).toLocaleString() : '';
                if (detail.display_name) byId('sender').textContent = detail.display_name + ' · ' + row.sender;
            }
            byId('text').textContent = detail.preview || 'No text preview available.';
            if (row.sender && queue.writable) {
                populateScopes(detail.wildcards, detail.broad, restore);
                byId('rules').hidden = false;
            }
        } catch (error) {
            if (version !== generation) return;
            byId('text').textContent = error.message;
            all('[data-choice]').forEach(button => button.disabled = true);
            if (retry && error.status === 409 && !busy) {
                await load(row.id, false, queue.account, restore, false);
                if (current?.id !== row.id) feedback(error.message, true);
            }
        }
    }

    async function refresh() {
        if (pageOpen()) return load(undefined, true);
        // The dashboard refreshes both the card and the badge from one snapshot.
        const dashboardOpen = () => $('#dashboardNavLink').hasClass('active');
        if (dashboardOpen()) return;
        const selected = reviewAccount;
        try {
            const result = await request(api + '?count=1', null, selected);
            if (!pageOpen() && !dashboardOpen() && selected === reviewAccount) showManualCount(result.manual, result.account);
        } catch {
            if (!pageOpen() && !dashboardOpen() && selected === reviewAccount) showManualCount(null, selected);
        }
    }

    function selection(keepPreview = false) {
        return scope && {
            key: scope.key, verdict, sender: current.sender, context: queue.context,
            preview: keepPreview ? preview : null
        };
    }

    async function load(preferred = current?.id, silent = false, account = queue?.account, restore, retry = true, initialState) {
        if (busy || (silent && (polling || !editor.hidden))) return;
        const version = ++loadVersion;
        if (silent) polling = true;
        else busy = true;
        try {
            const known = silent && queue?.dry && queue.account === account ? '?known=' + queue.revision + '&triage=' + queue.triageVersion : '';
            const result = await request(api + known, null, account);
            if (version !== loadVersion || result.unchanged || (silent && !editor.hidden)) return;
            if (result.dry) {
                result.items = [];
                for (const [sender, ids] of result.groups) {
                    const domain = sender?.slice(sender.lastIndexOf('@') + 1);
                    for (const id of ids) result.items.push({id, sender, domain});
                }
                result.items.sort((a, b) => b.id - a.id);
                delete result.groups;
            }
            if (!pageOpen()) return;
            if (silent && queue && result.revision === queue.revision && result.triageVersion === queue.triageVersion && result.context === queue.context && result.writable === queue.writable) return;
            if (silent) {
                preferred = current?.id;
                restore = selection(true);
                if (restore && result.context === queue.context) {
                    const before = new Set(queue.items.filter(scope.matches).map(row => row.id));
                    const after = result.items.filter(scope.matches);
                    if (before.size !== after.length || after.some(row => !before.has(row.id))) {
                        feedback('Matches changed. Check the updated selection before saving.', true);
                    }
                }
            }
            if (restore && (restore.context !== result.context || !result.items.some(row => row.id === preferred && row.sender === restore.sender))) {
                restore = null;
                feedback('The selected message is no longer available. Check the new selection.', true);
            }
            showAccount(byId('account'), byId('worker'), result);
            byId('stats').textContent = result.dry ? result.items.length.toLocaleString() + ' simulated · ' + result.quarantined + ' in quarantine'
                : result.items.length + ' open · ' + result.queued + ' queued for the worker'
                + (result.writable ? '' : ' · Read only');
            byId('dry').hidden = !result.dry;
            byId('dry').textContent = 'Dry run · Unmatched mail is still in the inbox. Saving a rule updates the simulation and applies to future active scans.';
            byId('later').hidden = !!result.dry;
            byId('allow-label').textContent = result.dry ? 'Allow once' : 'Release once';
            byId('allow-once').title = result.dry ? 'Keep this message unread in the inbox' : 'Return to inbox and mark as read';
            byId('release').textContent = result.dry
                ? 'Only this message. When activated, the worker applies your choice if the message is still unread and in scope.'
                : 'One-time release marks this message as read.';
            byId('save').textContent = result.dry ? 'Save rule' : 'Apply rule';
            const waiting = result.dry && !result.ready;
            byId('empty-title').textContent = result.locked ? 'Accounts locked' : waiting ? 'Waiting for a completed scan' : result.dry ? 'No unmatched messages' : 'All caught up';
            byId('empty-message').textContent = result.locked ? 'Check the encryption password and restart the manager.'
                : waiting ? 'This page updates automatically. Check the dashboard for scan progress or errors.'
                : 'New messages will appear here after the next scan.';
            if (queue?.dry !== result.dry || queue?.account !== result.account) {
                preferred = null;
                stateFilter.value = '';
                filter.value = '';
                feedback('');
            }
            if (initialState !== undefined) {
                stateFilter.value = initialState;
                filter.value = '';
            }
            queue = result;
            const counts = new Map(Array.from(states.keys(), key => [key, 0]));
            for (const row of queue.items) {
                const state = triage(row).state;
                counts.set(state, counts.get(state) + 1);
            }
            showManualCount(counts.get('needs-manual-triage'), queue.account);
            counts.set('', queue.items.length);
            for (const option of stateFilter.options) {
                option.text = states.get(option.value) + ' (' + counts.get(option.value).toLocaleString() + ')';
            }
            byId('grid').hidden = !queue.items.length;
            byId('empty').hidden = !!queue.items.length;
            renderGroups(preferred, restore, retry);
        } catch (error) {
            if (version !== loadVersion) return;
            if (queue) showAccount(byId('account'), byId('worker'), queue);
            feedback('Cannot load reviews. ' + error.message, true);
        } finally {
            if (silent) polling = false;
            else busy = false;
        }
    }

    function nextVisible(matches) {
        const start = groupKeys.indexOf(groupKey(current));
        for (let step = 0; step < groupKeys.length; ++step) {
            const key = groupKeys[(start + step) % groupKeys.length];
            const next = groups.get(key).find(matches);
            if (next) return next;
        }
    }

    // Use the entire queue, including IDs hidden by the domain filter or pagination.
    async function decisionPayload(choice) {
        const payload = {id: current.id, choice, revision: queue.revision};
        // Older clients and insecure HTTP retain the stricter whole-queue check.
        if (queue.context && window.crypto?.subtle) {
            const ids = choice.endsWith(':once') || choice === 'later'
                ? [current.id] : queue.items.filter(scope.matches).map(row => row.id);
            const bytes = new TextEncoder().encode(ids.sort((a, b) => a - b).join(','));
            const digest = await crypto.subtle.digest('SHA-256', bytes);
            payload.impact = Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
            payload.context = queue.context;
        }
        return payload;
    }

    async function decide(choice) {
        if (busy || !current || !queue.writable || !editor.hidden) return;
        busy = true;
        ++loadVersion;
        byId('grid').inert = true;
        const once = choice.endsWith(':once');
        const next = queue.dry ? nextVisible(row => once ? row.id !== current.id : !scope.matches(row))
            : groups.get(groupKey(current)).find(row => row.id !== current.id);
        const count = once || choice === 'later' ? 1 : scope.count;
        let preferred = current.id;
        let restore = selection();
        try {
            const saved = await request(api, await decisionPayload(choice));
            preferred = choice === 'later' ? null : next?.id ?? null;
            restore = null;
            feedback(queue.dry && once ? 'One-time decision saved. No mail moved.'
                : queue.dry ? 'Rule saved. ' + plural(saved.matched) + ' matched in the simulation. No mail moved.'
                : choice === 'later' ? 'Deferred. This message stays in the queue.'
                : 'Saved. ' + plural(count) + ' queued for the worker.');
        } catch (error) {
            feedback(error.status === 412 ? 'Not saved. ' + error.message
                : 'Could not confirm the decision. ' + error.message, true);
        } finally {
            busy = false;
            if (!restore && pageOpen()) window.scrollTo({top: 0, behavior: 'instant'});
            await load(preferred, false, queue.account, restore);
            byId('grid').inert = false;
        }
    }

    all('[data-choice]').forEach(button => button.onclick = () => decide(button.dataset.choice));
    all('[data-verdict]').forEach(button => button.onclick = () => {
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
    stateFilter.onchange = () => renderGroups();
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
    byId('refresh').onclick = () => { feedback(''); load(current?.id, false, queue?.account, selection()); };
    $('#reviewNav').on('click', (event, target, initialState) => {
        if (window.innerWidth < 992) $('body').removeClass('sidebar-open').addClass('sidebar-closed sidebar-collapse');
        target ??= dashboardTarget ?? reviewAccount;
        if (initialState !== undefined) load(null, false, target, null, true, initialState);
        else if (target && target !== queue?.account) load(null, false, target);
        else load();
    });
    $('.rq-link').on('click', function () {
        const fromDashboard = !!this.closest('.dashboard');
        $('#reviewNav').trigger('click', [fromDashboard ? dashboardAccount() : undefined,
            fromDashboard ? this.dataset.state || '' : undefined]);
    });
    if (location.hash === '#reviews') $('#reviewNav').trigger('click');
    else refresh();
    window.setInterval(() => { if (!document.hidden) refresh(); }, 15000);
});
