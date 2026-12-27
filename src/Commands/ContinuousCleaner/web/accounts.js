// The selected account scopes every request, including tests and message previews.
function showAccount(select, note, data, locked = false) {
    const accounts = data.accounts;
    const selected = accounts.find(account => account.id === data.account);
    const options = accounts.map(account => {
        let label = account.name + ' · ' + account.email;
        if (accounts.some(other => other.id !== account.id && other.email === account.email)) {
            label += ' · ' + account.server + ':' + account.port;
        }
        return new Option(label, account.id);
    });
    select.replaceChildren(...options);
    select.value = selected.id;
    select.disabled = locked || accounts.length === 1;
    note.textContent = !selected.worker ? 'No worker assigned. Moves wait until this account runs.'
        : selected.mode === 'paused' ? 'Paused · Moves wait for activation.'
        : selected.mode === 'dry' ? 'Dry run · Rules are saved. Mail stays in place.' : 'Worker account';
    note.classList.toggle('account-waiting', !selected.worker);
    return selected;
}
