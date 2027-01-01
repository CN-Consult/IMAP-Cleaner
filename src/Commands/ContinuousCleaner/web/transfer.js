$(function () {
    if (document.body.dataset.empty === '1') return;
    const el = key => document.getElementById('tx-' + key);
    const csrf = document.querySelector('[name="csrf-token"]').content;
    const endpoint = 'backend/transfer/';
    const labels = {white:'Allow', gray:'Graylist', black:'Block'};
    let accounts, rules = false, token, busy = false;

    function message(text = '', type = 'danger') {
        el('message').className = 'alert alert-' + type;
        el('message').textContent = text;
        el('message').hidden = !text;
    }

    async function read(url, body) {
        const headers = {'X-CSRF-Token':csrf};
        if (typeof body === 'string') headers['Content-Type'] = 'application/json';
        const response = await fetch(url, {method:body ? 'POST' : 'GET', headers, body});
        if (response.status === 401) location.reload();
        if (response.status === 413) throw new Error('Choose a smaller batch.');
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'Cannot read the files.');
        return data;
    }

    function reset(clearFiles = false) {
        token = null;
        message();
        el('results').hidden = true;
        el('empty').hidden = false;
        el('correct').checked = false;
        if (clearFiles) el('files').value = '';
        const files = el('files').files;
        const json = rules && files[0]?.name.toLowerCase().endsWith('.json');
        el('list').hidden = !rules || json;
        el('verdict').required = rules && !json;
        el('name').textContent = files.length > 1 ? files.length + ' files selected' : files[0]?.name || 'Choose files or drop here';
        el('preview').disabled = !files.length;
    }

    function mode(useRules) {
        rules = useRules;
        el('stats').setAttribute('aria-pressed', String(!rules));
        el('rules').setAttribute('aria-pressed', String(rules));
        el('files').multiple = !rules;
        el('files').accept = rules ? '.domains,.globs,.list,.vcf,.json' : '.json';
        el('verdict').value = '';
        el('help').textContent = rules ? 'Choose a .domains, .globs, .list, .vcf or exported rules JSON file.'
            : 'Choose one or more YYYY-MM.json files from the account’s statsDB folder.';
        el('limit').textContent = rules ? 'One file · 2 MB' : 'Up to 240 files · 8 MB total';
        el('policy').textContent = rules ? 'Existing settings are kept. New active rules apply on the next scan.'
            : 'Existing months are skipped. Daily counts take priority over saved monthly totals.';
        reset(true);
    }

    function row(cells, heading = false, skip = false) {
        const tr = document.createElement('tr');
        if (skip) tr.className = 'skipped';
        for (const value of cells) {
            const cell = document.createElement(heading ? 'th' : 'td');
            cell.textContent = value;
            tr.append(cell);
        }
        return tr;
    }

    function render(data) {
        const skipped = data.rows.length - data.added;
        const unit = rules ? 'rule' : 'source file';
        let summary = data.added + ' new ' + unit + (data.added === 1 ? '' : 's') + ' · ' + skipped + ' skipped';
        const warnings = [];
        const broad = data.rows.filter(item => item.broad && !item.skip).length;
        if (broad) warnings.push('Public suffix wildcards (' + broad + ') can match unrelated organizations. Check the marked patterns before importing.');
        const suspect = data.rows.filter(item => item.suspect && !item.skip);
        if (!rules) {
            if (data.range.length) {
                const days = data.rows.reduce((n, item) => n + (item.skip ? 0 : item.count), 0);
                summary += '\n' + data.range.join(' – ') + ' · ' + days.toLocaleString() + ' daily records · '
                    + data.totals.mails_processed.toLocaleString() + ' processed';
                const t = data.totals;
                summary += '\n' + [t.mails_whitelisted, t.mails_graylisted, t.mails_blacklisted, t.mails_unknown]
                    .map((n, i) => n.toLocaleString() + [' allowed', ' graylisted', ' blocked', ' unknown'][i]).join(' · ');
            }
            if (suspect.length) warnings.push('Years below 0100 detected (' + suspect.length + '). Check the target dates.');
            if (data.overlap) warnings.push('Dates also counted by the worker (' + data.overlap + '). Counts will be added. Check for overlapping mail.');
            const mismatch = data.rows.filter(item => item.mismatch && !item.skip).length;
            if (mismatch) warnings.push('Monthly totals differ (' + mismatch + '). Daily counts will be used.');
            if (skipped) warnings.push('Previously imported or empty months are skipped.');
        }
        el('summary').textContent = summary;
        el('warning').hidden = !warnings.length;
        el('anomalies').textContent = warnings.join(' ');
        el('fix').hidden = !suspect.length;
        el('head').replaceChildren(row(rules ? ['Pattern','Type','List','Action'] : ['Source','Target','Days','Processed','Action'], true));
        el('body').replaceChildren(...data.rows.map(item => {
            const fields = rules ? [(item.scope === 'wildcard' ? '*.' : '') + item.value, item.broad ? '⚠ Public suffix' : item.scope, labels[item.verdict]]
                : [item.month, item.skip ? '—' : item.target, item.monthly ? 'Monthly' : item.count, item.totals.mails_processed.toLocaleString()];
            return row([...fields, item.skip ? 'Skip' : 'Add'], false, item.skip);
        }));
        el('body').closest('.tx-scroll').scrollTop = 0;
        el('target').textContent = accounts.writable ? 'To ' + el('account').selectedOptions[0].text : 'Dry mode · Preview only';
        el('empty').hidden = true;
        el('results').hidden = false;
        el('confirm').hidden = !accounts.writable || !data.added;
        token = data.token;
    }

    async function submit(confirm) {
        if (busy || (confirm && !token)) return;
        busy = true;
        message();
        const account = el('account').value;
        const files = Array.from(el('files').files);
        for (const key of ['inputs','correct','confirm','account']) el(key).disabled = true;
        try {
            let body;
            if (rules) {
                body = new FormData();
                body.append('file', files[0]);
                body.append('verdict', el('verdict').value);
                if (confirm) body.append('token', token);
            } else {
                if (files.length > 240 || files.reduce((n, f) => n + f.size, 0) > 8388608) throw new Error('Choose a smaller batch.');
                body = JSON.stringify({files:await Promise.all(files.map(async file => ({name:file.name, text:await file.text()}))),
                    correct:el('correct').checked, token:confirm ? token : undefined});
            }
            const result = await read(endpoint + '?account=' + account, body);
            if (confirm) {
                reset(true);
                message('Imported ' + result.added + (rules ? ' rule' : ' file') + (result.added === 1 ? '' : 's') + ' into ' + el('account').selectedOptions[0].text + '.', 'success');
            } else {
                render(result);
                if (window.innerWidth <= 1000) document.querySelector('.tx-preview').scrollIntoView();
            }
        } catch (error) {
            reset();
            message(error.message);
        } finally {
            busy = false;
            for (const key of ['inputs','correct','confirm']) el(key).disabled = false;
            el('account').disabled = accounts.accounts.length === 1;
        }
    }

    function select(account) {
        showAccount(el('account'), el('worker'), {...accounts, account});
        el('export').href = endpoint + '?export=1&account=' + account;
        reset(true);
    }
    el('account').onchange = () => select(Number(el('account').value));
    el('stats').onclick = () => mode(false);
    el('rules').onclick = () => mode(true);
    el('files').onchange = el('verdict').onchange = () => reset();
    el('form').onsubmit = event => { event.preventDefault(); submit(false); };
    el('correct').onchange = () => submit(false);
    el('confirm').onclick = () => submit(true);
    $('#transferNav').on('click', async () => {
        if (window.innerWidth < 992) $('body').removeClass('sidebar-open').addClass('sidebar-closed sidebar-collapse');
        if (busy) return;
        const target = dashboardTarget || Number(el('account').value);
        busy = true;
        el('inputs').disabled = el('account').disabled = el('confirm').disabled = true;
        try {
            accounts = await read(endpoint);
            select(accounts.accounts.some(item => item.id === target) ? target : accounts.account);
            el('inputs').disabled = el('confirm').disabled = false;
        } catch (error) {
            message(error.message);
        } finally {
            busy = false;
        }
    });
    function openTransfer() {
        if (location.hash === '#transfer' && !$('#transferNav').hasClass('active')) $('#transferNav').trigger('click');
    }
    window.addEventListener('hashchange', openTransfer);
    openTransfer();
});
