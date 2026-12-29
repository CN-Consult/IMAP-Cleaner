<main class="content-wrapper rules" style="display:none">
    <header class="rl-header">
        <div>
            <h1>Rules</h1>
            <div class="rq-sub" id="rl-count">Loading rules…</div>
        </div>
        <div class="rl-tools">
            <button type="button" class="btn rl-light" id="rl-import"><i class="fas fa-upload"></i>Import</button>
            <button type="button" class="btn rl-light" id="rl-export" title="Export all rules as JSON"><i class="fas fa-download"></i>Export</button>
            <button type="button" class="btn btn-primary" id="rl-add"><i class="fas fa-plus"></i>Add rule</button>
        </div>
    </header>
    <div class="account-filter">
        <label for="rl-account">Account</label>
        <select id="rl-account" class="custom-select" disabled></select>
        <small id="rl-worker"></small>
    </div>
    <div role="status" id="rl-message" hidden></div>
    <section class="rq-panel rl-tester">
        <form id="rl-test">
            <label for="rl-address"><i class="fas fa-flask"></i> Test a sender</label>
            <input id="rl-address" class="form-control" placeholder="sender@example.com" autocomplete="off" required>
            <button type="submit" class="btn btn-primary">Test</button>
        </form>
        <div class="rq-sub rl-priority">
            <strong>Priority</strong> Allow → Graylist → Block. Within each list, sender wins over exact domain, then the most specific wildcard.
        </div>
        <div id="rl-result" role="status" hidden></div>
    </section>
    <section class="rq-panel rl-library" aria-label="Rule list">
        <div class="rl-filters">
            <label class="rl-search">
                <i class="fas fa-search"></i>
                <input type="search" class="form-control" id="rl-search" placeholder="Search rules, names, comments or sources" aria-label="Search rules, names, comments or sources">
            </label>
            <select id="rl-list" class="custom-select" aria-label="Filter by list">
                <option value="">All lists</option><option value="white">Allow</option><option value="gray">Graylist</option><option value="black">Block</option>
            </select>
            <select id="rl-type" class="custom-select" aria-label="Filter by type">
                <option value="">All types</option><option value="sender">Sender</option><option value="domain">Exact domain</option><option value="wildcard">Wildcard</option>
            </select>
            <select id="rl-status" class="custom-select" aria-label="Filter by status">
                <option value="">All statuses</option><option value="active">Active</option><option value="paused">Paused</option><option value="conflict">Conflicts</option>
            </select>
            <button type="button" class="btn rl-light" id="rl-refresh" title="Refresh rules" aria-label="Refresh rules"><i class="fas fa-sync-alt"></i></button>
        </div>
        <table class="rl-table">
            <thead>
                <tr><th>Rule</th><th>List</th><th>Account</th><th>Source</th><th>Hits / Last hit</th><th>Actions</th></tr>
            </thead>
            <tbody id="rl-body"></tbody>
        </table>
        <div class="text-center p-4" id="rl-empty" hidden>No matching rules.</div>
        <footer class="rl-foot">
            <span id="rl-range"></span>
            <div>
                <button class="btn rl-light" id="rl-prev" aria-label="Previous page"><i class="fas fa-chevron-left"></i></button>
                <button class="btn rl-light" id="rl-next" aria-label="Next page"><i class="fas fa-chevron-right"></i></button>
            </div>
        </footer>
    </section>
    <dialog id="rl-dialog" aria-labelledby="rl-title">
        <form id="rl-form">
            <header><h2 id="rl-title"></h2><button class="btn" type="button" id="rl-close" aria-label="Close"><i class="fas fa-times"></i></button></header>
            <div id="rl-error" class="alert alert-warning" role="alert" hidden></div>
            <label for="rl-target">Account</label>
            <select id="rl-target" class="custom-select" required></select>
            <div class="rq-sub" id="rl-target-note"></div>
            <div id="rl-fields">
                <label for="rl-scope">Type</label>
                <select id="rl-scope" class="custom-select">
                    <option value="sender">Sender</option><option value="domain">Exact domain</option><option value="wildcard">Wildcard</option>
                </select>
                <label for="rl-value">Pattern</label>
                <input class="form-control" id="rl-value" autocomplete="off" maxlength="320">
                <div id="rl-hint" class="rq-sub"></div>
                <label for="rl-name">Display name <span class="rq-sub">(optional)</span></label>
                <input class="form-control" id="rl-name" autocomplete="off" maxlength="500">
            </div>
            <div id="rl-filebox">
                <label for="rl-file">Rule file</label>
                <input id="rl-file" type="file" accept=".json,.list,.domains,.vcf">
                <div class="rq-sub">Up to 2 MB. JSON keeps its own lists and statuses. Lists, domains and vCards use the selected list. Existing rules keep their settings.</div>
            </div>
            <div id="rl-listbox">
                <label for="rl-verdict">List</label>
                <select class="custom-select" id="rl-verdict">
                    <option value="" disabled selected>Choose a list</option>
                    <option value="white">Allow</option><option value="gray">Graylist</option><option value="black">Block</option>
                </select>
            </div>
            <div id="rl-commentbox">
                <label for="rl-comment">Comment <span class="rq-sub">(optional)</span></label>
                <textarea id="rl-comment" class="form-control" rows="2" maxlength="1000" placeholder="Why do you keep this rule?"></textarea>
            </div>
            <div id="rl-info"></div>
            <section id="rl-history" aria-live="polite" hidden></section>
            <footer>
                <button type="button" class="btn rl-light" id="rl-cancel">Cancel</button>
                <button type="submit" class="btn btn-primary" id="rl-submit">Save rule</button>
            </footer>
        </form>
    </dialog>
</main>
