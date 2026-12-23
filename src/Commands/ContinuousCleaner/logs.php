<main class="content-wrapper logs" style="display:none">
    <div class="ops-heading">
        <div><h1>Logs</h1><div id="log-retention" class="rq-sub"></div></div>
        <div class="log-buttons">
            <button class="btn rl-light" id="log-toggle" aria-expanded="false" aria-controls="log-filters"><i class="fas fa-filter"></i> Filters</button>
            <button class="btn rl-light" id="log-refresh" aria-label="Refresh logs"><i class="fas fa-sync-alt"></i></button>
        </div>
    </div>
    <div class="account-filter">
        <label for="log-account">Account</label>
        <select id="log-account" class="custom-select" disabled></select>
        <small id="log-worker"></small>
    </div>
    <div id="log-warning" class="alert alert-warning" role="alert" hidden></div>
    <section class="rq-panel">
        <form id="log-filters">
            <label>Search<input class="form-control" id="log-q" type="search" placeholder="Sender, rule, folder, UID or reason" maxlength="250"></label>
            <label>Event type<select class="custom-select" id="log-kind">
                <option value="">All events</option><option value="classification">Classification</option>
                <option value="review">Review</option><option value="action">Move</option>
                <option value="worker">Worker</option><option value="error">Error</option>
            </select></label>
            <label>Decision<select class="custom-select" id="log-verdict">
                <option value="">All decisions</option><option value="white">Allow</option>
                <option value="gray">Graylist</option><option value="black">Block</option>
                <option value="unknown">Quarantine</option>
            </select></label>
            <label>From (UTC)<input type="date" id="log-from" class="form-control"></label>
            <label>To (UTC)<input type="date" id="log-to" class="form-control"></label>
            <div class="log-buttons">
                <button type="submit" class="btn btn-primary">Search</button>
                <button type="reset" class="btn rl-light">Reset</button>
            </div>
        </form>
        <div id="log-results" tabindex="0" role="region" aria-label="Log entries" aria-live="polite"></div>
        <footer class="rl-foot">
            <span id="log-range"></span>
            <div>
                <button class="btn rl-light" id="log-prev" aria-label="Previous page"><i class="fas fa-chevron-left"></i></button>
                <button class="btn rl-light" id="log-next" aria-label="Next page"><i class="fas fa-chevron-right"></i></button>
            </div>
        </footer>
    </section>
</main>
