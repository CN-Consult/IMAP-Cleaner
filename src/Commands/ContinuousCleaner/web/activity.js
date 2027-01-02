$(function () {
    if (document.body.dataset.empty === '1') return;
    const el = id => document.getElementById(id);
    const endpoint = 'backend/activity/';
    const csrf = document.querySelector('[name="csrf-token"]').content;
    const kinds = {classification:'Classification', review:'Review', worker:'Worker', action:'Move', error:'Error'};
    const icons = {classification:'envelope', review:'inbox', worker:'cog', action:'arrow-right', error:'exclamation-triangle'};
    const verdicts = {white:'Allow', black:'Block', gray:'Graylist', unknown:'Quarantine'};
    const create = (tag, cls, value) => {
        const node = document.createElement(tag);
        node.className = cls;
        if (value !== undefined) node.textContent = value;
        return node;
    };
    async function read(url, data) {
        const response = await fetch(url, data ? {
            method:'POST', headers:{'Content-Type':'application/json', 'X-CSRF-Token':csrf}, body:JSON.stringify(data)
        } : {});
        if (response.status === 401) location.reload();
        const result = await response.json().catch(() => null);
        if (!result) throw new Error('Dashboard API returned no usable data (HTTP ' + response.status + '). Please retry.');
        if (!response.ok) throw new Error(result.error || 'Cannot load activity.');
        return result;
    }

    function rank(id, rows, empty) {
        const list = el(id);
        list.replaceChildren();
        if (!rows.length) list.append(create('p', 'ops-empty', empty));
        for (const row of rows) {
            const item = create('div', 'ops-rank');
            const title = create('div', 'ops-title');
            title.append(create('span', '', row.label));
            if (row.verdict) title.append(create('span', 'ops-pill rl-' + row.verdict, verdicts[row.verdict]));
            title.append(create('strong', '', row.hits.toLocaleString()));
            const track = create('div', 'ops-track');
            const fill = create('div', '');
            fill.style.width = (100 * row.hits / rows[0].hits) + '%';
            track.append(fill);
            item.append(title, track);
            list.append(item);
        }
    }

    function renderEntries(container, rows, compact) {
        const fragment = document.createDocumentFragment();
        if (!rows.length) fragment.append(create('p', 'ops-empty', compact ? 'No recent events.' : 'No events match these filters.'));
        for (const row of rows) {
            const item = create('article', 'event-entry' + (compact ? ' event-compact' : ''));
            const kind = create('div', 'event-kind kind-' + row.kind);
            kind.append(create('i', 'fas fa-' + icons[row.kind]), kinds[row.kind]);
            const what = create('div', 'event-what');
            if (row.verdict) what.append(create('span', 'ops-pill rl-' + row.verdict, verdicts[row.verdict]));
            what.append(create('span', '', row.reason));
            if (row.pattern) what.append(create('strong', '', row.pattern));
            if (row.target) what.append(create('span', 'event-target', '→ ' + row.target));
            item.append(kind);
            if (!compact) {
                const message = create('div', 'event-mail');
                if (row.uid) {
                    message.append(create('strong', '', row.sender || 'Unknown sender'));
                    const identity = create('small', 'rq-sub', row.folder + ' · UID ' + row.uid);
                    identity.title = 'UIDVALIDITY ' + row.uid_validity;
                    message.append(identity);
                }
                item.append(message);
            }
            const stamp = create('time', 'event-time', row.created_at + ' UTC');
            stamp.dateTime = row.created_at.replace(' ', 'T') + 'Z';
            item.append(what, stamp);
            fragment.append(item);
        }
        container.replaceChildren(fragment);
    }

    let summaryId = 0;
    async function updateSummary() {
        const id = ++summaryId;
        try {
            const selected = dashboardAccount();
            if (workerRows.length && !selected) throw new Error('This account has no saved statistics yet.');
            const result = await read(endpoint + '?days=' + el('ops-period').value + (selected ? '&account=' + selected : ''));
            if (id !== summaryId) return;
            el('ops-unavailable').hidden = true;
            for (const row of workerRows) {
                const total = result.totals[row.dataset.account];
                if (!total) continue;
                const reviews = row.querySelector('.worker-reviews');
                reviews.textContent = total.simulated ?? total.pending;
                reviews.title = total.simulated == null ? 'In quarantine' : 'Dry run · simulated reviews';
                row.querySelector('.worker-rate').textContent = total.scanned ? (100 * total.spam / total.scanned).toFixed(1) + '%' : '—';
                row.querySelector('.worker-rate').title = 'Last ' + result.days + ' days';
            }
            const triage = result.triage;
            const manual = triage['needs-manual-triage'];
            if ($('#dashboardNavLink').hasClass('active')) showManualCount(manual, result.account);
            const totals = Object.values(result.totals);
            const sum = key => totals.reduce((count, row) => count + row[key], 0).toLocaleString();
            el('total-reviews').textContent = sum('pending');
            el('total-accounts').textContent = totals.length + (totals.length === 1 ? ' monitored account' : ' monitored accounts');
            el('total-blocked').textContent = sum('spam');
            el('total-scanned').textContent = 'Out of ' + sum('scanned') + ' scanned';
            el('ops-rules').textContent = result.activeRules.toLocaleString();
            el('ops-wildcard-count').textContent = result.wildcardRules + (result.wildcardRules === 1 ? ' wildcard rule' : ' wildcard rules');
            const simulated = result.totals[result.account]?.simulated;
            el('ops-pending').textContent = manual.toLocaleString();
            el('manual-reviews').querySelector('.info-box-icon').className =
                'info-box-icon elevation-1 ' + (manual ? 'manual-open' : 'bg-success');
            el('ops-triage').textContent = (simulated ?? result.pending).toLocaleString() + ' total · ' +
                triage['needs-triage'].toLocaleString() + ' pending · ' + triage['in-triage'].toLocaleString() + ' in triage';
            el('ops-queued').textContent = simulated == null ? result.queued + ' pending moves' : 'Dry run · ' + result.pending + ' in quarantine';
            for (const option of el('ops-period').options) option.disabled = Number(option.value) > result.retention;
            if (el('ops-period').selectedOptions[0].disabled) {
                el('ops-period').value = '1';
                return updateSummary();
            }
            const rate = result.scanned ? 100 * result.spam / result.scanned : 0;
            el('ops-rate').textContent = result.scanned ? rate.toFixed(1) + '%' : '—';
            el('ops-ratio').textContent = result.spam.toLocaleString() + ' of ' + result.scanned.toLocaleString() + ' blocked';
            el('ops-meter').style.width = rate + '%';
            rank('ops-domains', result.domains, 'No sender domains in this period.');
            rank('ops-wildcards', result.wildcards, 'No wildcard hits recorded in this period.');
            renderEntries(el('ops-recent'), result.recent, true);
        } catch (error) {
            if (id !== summaryId) return;
            el('ops-unavailable').hidden = false;
            el('ops-unavailable').textContent = 'Activity could not be refreshed. ' + error.message;
        }
    }

    let searchId = 0, page = 0, filters = {}, account;
    async function search(targetPage, selected = account, preserveScroll = false) {
        const id = ++searchId;
        const selector = el('log-account');
        const warning = el('log-warning');
        warning.hidden = true;
        try {
            const data = await read(endpoint + (selected ? '?account=' + selected : ''), {...filters, page:targetPage});
            if (id !== searchId) return;
            account = data.account;
            showAccount(selector, el('log-worker'), data);
            page = data.page;
            el('log-retention').textContent = 'Times in UTC · Retention ' + data.retention + (data.retention === 1 ? ' day' : ' days');
            el('log-range').textContent = data.total
                ? (page * 25 + 1) + '–' + (page * 25 + data.items.length) + ' of ' + data.total : '0 events';
            el('log-prev').disabled = page === 0;
            el('log-next').disabled = (page + 1) * 25 >= data.total;
            const results = el('log-results');
            renderEntries(results, data.items, false);
            if (!preserveScroll) results.scrollTop = 0;
        } catch (error) {
            if (id !== searchId) return;
            if (account) selector.value = account;
            warning.textContent = error.message;
            warning.hidden = false;
        }
    }
    const toggle = el('log-toggle');
    function expandFilters(expanded) {
        toggle.setAttribute('aria-expanded', String(expanded));
        toggle.classList.toggle('active', expanded);
    }
    toggle.onclick = () => expandFilters(toggle.getAttribute('aria-expanded') !== 'true');
    function apply() {
        filters = Object.fromEntries(['q', 'kind', 'verdict', 'from', 'to'].map(key => [key, el('log-' + key).value]));
        const count = Object.values(filters).filter(Boolean).length;
        toggle.lastChild.textContent = count ? ' Filters (' + count + ')' : ' Filters';
        search(0, Number(el('log-account').value) || account);
    }
    el('log-filters').onsubmit = event => { event.preventDefault(); apply(); expandFilters(false); };
    el('log-filters').onreset = () => { expandFilters(false); setTimeout(apply, 0); };
    for (const key of ['account','kind','verdict','from','to']) el('log-' + key).onchange = apply;
    el('log-refresh').onclick = apply;
    el('log-prev').onclick = () => search(page - 1);
    el('log-next').onclick = () => search(page + 1);
    $(document).on('worker-selected', () => {
        for (const key of ['pending', 'queued', 'triage', 'rules', 'wildcard-count', 'rate', 'ratio', 'domains', 'wildcards', 'recent']) {
            el('ops-' + key).textContent = '—';
        }
        el('manual-reviews').querySelector('.info-box-icon').className = 'info-box-icon elevation-1 bg-secondary';
        el('ops-meter').style.width = '0%';
        updateSummary();
    });
    el('ops-period').onchange = updateSummary;
    $('#dashboardNavLink').on('click', updateSummary);
    $('#logsNav').on('click', (event, target) => {
        if (window.innerWidth < 992) $('body').removeClass('sidebar-open').addClass('sidebar-closed sidebar-collapse');
        target ??= dashboardTarget;
        if (target) search(0, target);
        else apply();
    });
    $('.open-logs').on('click', () => $('#logsNav').trigger('click', [dashboardAccount()]));
    function openLogLink() {
        if (location.hash === '#logs' && !el('logsNav').classList.contains('active')) {
            $('#logsNav').trigger('click');
        }
    }
    window.addEventListener('hashchange', openLogLink);
    openLogLink();
    if ($('#dashboardNavLink').hasClass('active')) updateSummary();
    window.setInterval(() => {
        if (document.hidden) return;
        if ($('#dashboardNavLink').hasClass('active')) updateSummary();
        if ($('#logsNav').hasClass('active') && page === 0 && !el('log-filters').matches(':focus-within')) search(0, account, true);
    }, 15000);
});
