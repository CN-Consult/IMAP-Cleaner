<main class="content-wrapper settings" style="display:none">
    <div class="ops-heading">
        <div><h1>Accounts</h1><p class="rq-sub mb-0">Manage IMAP connections, folders and scan intervals.</p></div>
        <button id="ac-add" class="btn btn-primary" disabled><i class="fas fa-plus mr-1"></i> Add account</button>
    </div>
    <div id="ac-message" role="status" hidden></div>
    <section class="rq-panel ac-empty" id="ac-empty" hidden>
        <i class="fas fa-envelope-open-text"></i>
        <h2>Connect your first mailbox</h2>
        <p>New accounts start paused. Import your rules and statistics, then try a dry run before activating the worker.</p>
        <button id="ac-first" class="btn btn-primary">Add account</button>
    </section>
    <div id="ac-list"></div>
    <p class="rq-sub mt-3" id="ac-note" hidden><i class="fas fa-lock mr-1"></i> IMAP passwords are encrypted in SQLite. Pause a worker before editing or removing its account.</p>
    <dialog id="ac-dialog">
        <form id="ac-form" autocomplete="off">
            <header><h2 id="ac-title">Add account</h2><button class="btn rl-light" type="button" id="ac-close" aria-label="Close">×</button></header>
            <fieldset id="ac-fields">
                <div class="ac-grid">
                    <label>Account name<input class="form-control" name="name" required maxlength="100" placeholder="Personal"></label>
                    <label>Email address<input class="form-control" name="email" required type="email" placeholder="you@example.com"></label>
                    <label>IMAP server<input class="form-control" name="server" required placeholder="imap.example.com"></label>
                    <label>Port (TLS)<input class="form-control" name="port" required type="number" min="1" max="65535" value="993"></label>
                    <label>IMAP password<input class="form-control" name="password" type="password" autocomplete="new-password"></label>
                    <label>Scan interval (seconds)<input class="form-control" name="interval_seconds" type="number" min="10" max="86400" value="20" required></label>
                </div>
                <div class="ac-test"><button type="button" class="btn rl-light" id="ac-test"><i class="fas fa-plug mr-1"></i> Test &amp; load folders</button><small id="ac-result" role="status"></small></div>
                <h3>Scan scope</h3>
                <div class="ac-grid">
                    <label>Unread mail to check<select class="custom-select" name="scope">
                        <option value="all">All unread mail</option>
                        <option value="days">Last N days</option>
                        <option value="since">From a specific date</option>
                        <option value="new">New arrivals only</option>
                    </select></label>
                    <label hidden>Days including today<input class="form-control" type="number" name="scan_days" min="1" max="36500" value="30" required disabled></label>
                    <label hidden>Received on or after<input class="form-control" type="date" name="scan_date" min="1000-01-01" max="9999-12-31" required disabled></label>
                </div>
                <label id="ac-reset" class="mt-2 mb-0" hidden><input type="checkbox" name="reset_start"> Restart from the next connection and skip all existing mail</label>
                <p id="ac-scope-note" class="rq-sub mt-2"></p>
                <h3>Mailbox folders</h3>
                <div class="ac-grid">
                    <?php foreach (['mailbox' => 'Inbox', 'review' => 'Review / quarantine', 'spam' => 'Spam', 'gray' => 'Graylist'] as $key => $label) : ?>
                    <label><?= $label ?><select class="custom-select" name="<?= $key ?>" required><option value="">Load folders first</option></select></label>
                    <?php endforeach; ?>
                </div>
                <div class="rq-sub mt-3">Saving leaves this account paused. Only an explicit activation allows automatic moves.</div>
                <div class="alert alert-danger mt-2" role="alert" id="ac-error" hidden></div>
                <footer><button type="button" class="btn rl-light" id="ac-cancel">Cancel</button><button class="btn btn-primary">Save account</button></footer>
            </fieldset>
        </form>
    </dialog>
</main>
